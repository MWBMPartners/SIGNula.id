#!/usr/bin/env python3
"""
The client library (clients/php) and its example app against a real SIGNula.

Needs, all on a throwaway machine:
  * a database holding every migration, reachable through the DB_* environment
    variables, and ENCRYPTION_KEY;
  * $RP_DIR/cert.pem and key.pem: one certificate naming id.test.example,
    rp.test.example and internal.test.example;
  * 93.184.216.34 on the loopback interface (a public-looking address, so the
    real address checks run), with  93.184.216.34 rp.test.example  and
    127.0.0.1 id.test.example internal.test.example  in /etc/hosts;
  * Python "requests";
  * Node with Playwright and its Chromium, for the real-browser test (NODE_PATH
    is found with "npm root -g"; SKIP_BROWSER=1 leaves that test out).
It also runs the PHP examples printed in the quickstart and server-side guides.
It starts the PHP servers itself (ports 8199 to 8201), with TLS in front of
them, and stops them. It adds users and apps to the database. Never run it on a
live copy.
"""
import base64, hashlib, html, http.client, json, os, re, secrets, shutil, ssl, subprocess, sys, tempfile, threading, time
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlparse
import requests

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
LIB = os.path.join(ROOT, 'clients', 'php', 'SignulaClient.php')
EXAMPLE = os.path.join(ROOT, 'clients', 'php', 'example')
RP_DIR = os.environ['RP_DIR']
CERT, KEY = os.path.join(RP_DIR, 'cert.pem'), os.path.join(RP_DIR, 'key.pem')
ID = 'https://id.test.example:8446'
APP = 'https://rp.test.example:8443'
APP_CB = 'app.example.signin:/callback'
PASSWORD = 'Correct-Horse-Battery-9!'
LOCAL_PASSWORD = 'local-app-password-1'
RUN = secrets.token_hex(3)
# A proxy from the environment would be used for these made-up names
for name in ('http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'):
    os.environ.pop(name, None)

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:600])

# ------------------------------------------------------------------- servers
work = tempfile.mkdtemp(prefix='signula_client_e2e_')
processes = []

ROUTER = r"""<?php
// Stands in for SIGNula's clean-URL rules
$root = %s;
$f = $root . rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (is_dir($f) && is_file($f . '/index.php')) { require $f . '/index.php'; return true; }
if (is_file($f . '.php')) { require $f . '.php'; return true; }
return false;
""" % json.dumps(WEB + '/public_html')

def start_php(port, docroot, router=None, env=None, ini=()):
    log = open(os.path.join(work, 'php-%d.log' % port), 'w')
    command = ['php', '-d', 'curl.cainfo=' + CERT, '-d', 'sendmail_path=/bin/true', '-d', 'display_errors=0',
               '-d', 'log_errors=1', *(x for i in ini for x in ('-d', i)), '-S', '127.0.0.1:%d' % port, '-t', docroot] + ([router] if router else [])
    processes.append(subprocess.Popen(command, stdout=log, stderr=log, start_new_session=True,
                                      env=dict(os.environ, PHP_CLI_SERVER_WORKERS='4', **(env or {}))))

class Proxy(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def forward(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        upstream = http.client.HTTPConnection('127.0.0.1', self.server.target, timeout=60)
        upstream.request(self.command, self.path, body=body, headers=dict(self.headers))
        reply = upstream.getresponse()
        data = reply.read()
        self.send_response_only(reply.status)
        for k, v in reply.getheaders():
            if k.lower() not in ('connection', 'content-length', 'transfer-encoding'):
                self.send_header(k, v)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)
    do_GET = do_POST = forward

redirect_hits = []
class Redirector(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def answer(self):
        self.rfile.read(int(self.headers.get('Content-Length', 0)))
        if self.path.startswith('/elsewhere'):
            redirect_hits.append(self.path); self.send_response(200)
        else:
            self.send_response(307); self.send_header('Location', '/elsewhere' + self.path)
        self.send_header('Content-Length', '0'); self.end_headers()
    do_GET = do_POST = answer

def serve(host, port, handler, target=None):
    server = ThreadingHTTPServer((host, port), handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(CERT, KEY)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.handle_error = lambda *a: None
    server.target = target
    threading.Thread(target=server.serve_forever, daemon=True).start()

# ------------------------------------------------------------------- helpers
def php(code, *args):
    boot = ("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='cli';"
            "require %s;" % json.dumps(WEB + '/_config/config.php'))
    r = subprocess.run(['php', '-d', 'display_errors=1', '-d', 'curl.cainfo=' + CERT, '-d', 'sendmail_path=/bin/true', '-r',
                        boot + 'try{' + code + '}catch(Throwable $e){echo "EXCEPTION ", $e; exit(1);}', '--', *map(str, args)],
                       capture_output=True, text=True)
    if r.returncode != 0: raise RuntimeError(r.stdout[-1500:] + r.stderr[-800:])
    return r.stdout.strip().split('\n')[-1]

def library(issuer, code, ca=CERT):
    """Run the library in its own PHP process; prints what happened"""
    setup = ("require %s; $c = new SignulaClient(['issuer'=>%s,'clientId'=>'x','redirectUri'=>'https://x.example/cb',"
             "'cookieSecret'=>str_repeat('k',32),'cacheDir'=>%s,'appClientId'=>'y','appRedirectUris'=>['a.b:/c']]);"
             % (json.dumps(LIB), json.dumps(issuer), json.dumps(tempfile.mkdtemp(dir=work))))
    r = subprocess.run(['php', '-d', 'curl.cainfo=' + ca, '-r', setup +
                        'try {' + code + " echo 'accepted'; } catch (SignulaException $e) { echo $e->errorCode; }"],
                       capture_output=True, text=True)
    return r.stdout + r.stderr

class Forms(HTMLParser):
    def __init__(self, html):
        super().__init__(); self.forms = []; self.cur = None
        self.feed(html)
    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form': self.cur = {}; self.forms.append(self.cur)
        elif self.cur is not None and tag == 'input' and a.get('name'):
            if a.get('type') not in ('checkbox', 'radio') or 'checked' in a:
                self.cur[a['name']] = a.get('value', '')

def browser():
    s = requests.Session(); s.verify = CERT; s.trust_env = False
    s.headers['User-Agent'] = 'e2e-browser'
    return s

def get(s, url, **kw):
    return s.get(url if '://' in url else APP + url, allow_redirects=False, **kw)

def post(s, path, data, origin=APP):
    return s.post(APP + path, data=data, headers={'Origin': origin} if origin else {}, allow_redirects=False)

def signula_login(email):
    php("Database::query('DELETE FROM tblRateLimits'); echo 'ok';")  # many sign-ins from one address
    s = browser()
    page = s.get(ID + '/login')
    form = next(f for f in Forms(page.text).forms if 'password' in f)
    time.sleep(3.5)  # the sign-in form refuses instant posts
    form.update(identifier=email, password=PASSWORD)
    s.post(ID + '/login', data=form, allow_redirects=False)
    assert 'You are signed in as' in get(s, ID + '/oauth/logout').text, 'SIGNula sign-in failed'
    return s

def at_signula(s, url):
    """Follow an authorize address: (where SIGNula sends the browser, page shown first or '')"""
    r = get(s, url)
    shown = ''
    if 'Location' not in r.headers:
        shown = r.text
        form = dict(re.findall(r'<input type="hidden" name="([a-z_]+)" value="([^"]*)">', r.text))
        r = s.post(ID + '/oauth/authorize-idp', data=dict(form, decision='approve'), allow_redirects=False)
    assert 'Location' in r.headers, (r.status_code, r.text[-800:])
    return r.headers['Location'], shown

def web_signin(s):
    r = get(s, '/signula-start.php')
    back, shown = at_signula(s, r.headers['Location'])
    return get(s, back), shown, back

def page_of(s):
    return get(s, '/index.php').text

def b64(data):
    return base64.urlsafe_b64encode(data).rstrip(b'=').decode()

def phone_authorize(s, nonce=None):
    """What the phone app does in the system browser: gives what it sends to its server"""
    verifier, state, nonce = secrets.token_urlsafe(48), secrets.token_urlsafe(24), nonce or secrets.token_urlsafe(24)
    url = ID + '/oauth/authorize-idp?' + urlencode(dict(
        response_type='code', client_id=PHONE, redirect_uri=APP_CB, scope='openid profile email',
        state=state, nonce=nonce, code_challenge=b64(hashlib.sha256(verifier.encode()).digest()),
        code_challenge_method='S256'))
    back, shown = at_signula(s, url)
    query = parse_qs(urlparse(back).query)
    assert back.startswith(APP_CB + '?') and query['state'] == [state], back
    return dict(code=query['code'][0], codeVerifier=verifier, nonce=nonce), shown

def api(path, body, token=None, **kw):
    s = browser()
    headers = {'Authorization': 'Bearer ' + token} if token else {}
    return s.post(APP + path, json=body, headers=headers, **kw) if not kw else s.post(APP + path, headers=headers, **kw)

def me(token):
    return browser().get(APP + '/app-me.php', headers={'Authorization': 'Bearer ' + token})

def deliver():
    # From the command line, delivery is left to the cron job
    subprocess.run(['php', '-d', 'curl.cainfo=' + CERT, WEB + '/public_html/cron/logout-delivery.php'], check=True, capture_output=True)

def claims(token):
    seg = token.split('.')[1]
    return json.loads(base64.urlsafe_b64decode(seg + '=' * (-len(seg) % 4)))

def confirm_page(s, back):
    """Follow SIGNula's reply when connecting: (the reply, the confirmation page)"""
    r = get(s, back)
    if r.headers.get('Location') != '/signula-confirm.php':
        return r, ''
    return r, get(s, '/signula-confirm.php').text

def confirm(s, page, decision='connect', origin=APP, ref=None):
    form = Forms(page).forms[0]
    return post(s, '/signula-confirm.php', dict(ref=ref or form['ref'], decision=decision), origin=origin)

def browser_with(other):
    """A second browser signed in to SIGNula the same way, with no app cookie"""
    s = browser()
    for c in other.cookies:
        if not c.name.startswith('__Host-'):
            s.cookies.set_cookie(c)
    return s

def store():
    with open(os.path.join(work, 'data', 'store.json')) as f:
        return json.load(f)

# --------------------------------------------------------------------- setup
def main():
    global PHONE
    router = os.path.join(work, 'router.php')
    open(router, 'w').write(ROUTER)
    ALICE, BOB, ADMIN, CAROL = (f'{n}{RUN}@example.test' for n in ('alice', 'bob', 'admin', 'carol'))

    setup = json.loads(php("""
    foreach (['oidc.enabled'=>'1','oidc.issuer'=>$argv[1],'jwt.issuer'=>$argv[1],'url.base'=>$argv[1],'site.url'=>$argv[1],'compliance.age_gate.enabled'=>'0'] as $k=>$v)
      Database::query("INSERT INTO tblSettings (settingKey, settingValue, settingType, isSensitive, settingCategory) VALUES (?, ?, 'string', 0, 'oidc') ON DUPLICATE KEY UPDATE settingValue=VALUES(settingValue)", [$k,$v], 'ss');
    Database::query("DELETE FROM tblRateLimits");
    try { KeyManager::getActiveKey(); } catch (RuntimeException $e) { KeyManager::generateKey(true); }
    foreach ([$argv[2], $argv[3], $argv[4], $argv[9]] as $i => $email) {
      Auth::register($email, strstr($email, '@', true), $argv[5], ['firstName'=>'T','lastName'=>'User']);
      Database::query("UPDATE tblUsers SET emailVerified=1, accountStatus='active', ageStatus='adult', isSuperAdmin=? WHERE email=?", [$i === 2 ? 1 : 0, $email], 'is');
    }
    $admin = (int) Database::fetchOne("SELECT userID FROM tblUsers WHERE email=?", [$argv[4]], 's')['userID'];
    $scopes = ['openid','profile','email'];
    $web = OAuthClientManager::registerClient(null, 'Example app ' . $argv[2], 'confidential', [$argv[6] . '/signula-callback.php'], $scopes, ['isFirstParty'=>true]);
    $phone = OAuthClientManager::registerClient(null, 'Example phone app ' . $argv[2], 'public', [$argv[7]], $scopes, ['isFirstParty'=>true, 'sameAppAs'=>$web['clientID'], 'createdBy'=>$admin]);
    $errors = [OAuthClientManager::setLogoutSettings($web['clientID'], $argv[6] . '/signula-backchannel.php', [$argv[6] . '/index.php']),
               OAuthClientManager::setLogoutSettings($phone['clientID'], $argv[6] . '/signula-backchannel.php', ['app.example.signin:/signed-out'])];
    echo json_encode([$web['clientIdentifier'], $web['clientSecret'], $phone['clientIdentifier'], $errors,
        password_hash($argv[8], PASSWORD_BCRYPT)]);
    """, ID, ALICE, BOB, ADMIN, PASSWORD, APP, APP_CB, LOCAL_PASSWORD, CAROL))
    web_id, web_secret, PHONE, errors, local_hash = setup
    assert errors == [None, None], errors

    # The local account for bob is called by bob's SIGNula e-mail address, so an
    # app that matched on e-mail would be caught.
    config = dict(baseUrl=APP, dataDir=os.path.join(work, 'data'), library=LIB,
                  users={'demo': local_hash, BOB: local_hash, 'chrome': local_hash},
                  signula=dict(issuer=ID, clientId=web_id, clientSecret=web_secret,
                               redirectUri=APP + '/signula-callback.php', postLogoutRedirectUri=APP + '/index.php',
                               cookieSecret=secrets.token_hex(32), cacheDir=os.path.join(work, 'keys'),
                               appClientId=PHONE, appRedirectUris=[APP_CB],
                               appPostLogoutRedirectUri='app.example.signin:/signed-out'))
    with open(os.path.join(work, 'config.json'), 'w') as f: json.dump(config, f)
    with open(os.path.join(work, 'config.php'), 'w') as f:
        f.write("<?php return json_decode(file_get_contents(__DIR__ . '/config.json'), true);")

    start_php(8199, WEB + '/public_html', router)
    start_php(8200, EXAMPLE + '/public', env={'SIGNULA_EXAMPLE_CONFIG': os.path.join(work, 'config.php')})
    serve('127.0.0.1', 8446, Proxy, 8199)
    serve('93.184.216.34', 8443, Proxy, 8200)
    serve('127.0.0.1', 8443, Proxy, 8200)  # what rp.test.example's port means on this machine itself
    serve('127.0.0.1', 8444, Redirector)
    time.sleep(1)

    # ------------------------------------------------ no matching by e-mail
    b = signula_login(BOB)
    r, shown, _ = web_signin(b)
    check('first-party website: no consent or Continue screen', shown == '', shown[:300])
    check('a SIGNula person nobody connected is not signed in, even with a matching name and e-mail',
          r.status_code == 403 and 'not connected' in r.text and 'Signed in as' not in page_of(b), (r.status_code, r.text[-300:]))

    # --------------------------------------------- connecting, by the owner
    s = signula_login(ALICE)
    r = get(s, '/signula-link.php')
    check('connecting needs a local sign-in first', r.status_code == 303 and r.headers['Location'] == '/')
    check('local sign-in works on its own',
          post(s, '/login.php', dict(user='demo', password=LOCAL_PASSWORD)).status_code == 303 and 'your password' in page_of(s))
    r = post(s, '/signula-link.php', dict(password=LOCAL_PASSWORD), origin='https://evil.example')
    check('a connect form posted from another site is refused', r.status_code == 403, r.status_code)
    r = post(s, '/signula-link.php', dict(password='wrong'))
    check('connecting with a wrong password does not go to SIGNula', r.status_code == 401 and 'Location' not in r.headers)
    check('a login form posted from another site is refused',
          post(browser(), '/login.php', dict(user='demo', password=LOCAL_PASSWORD), origin='https://evil.example').status_code == 403)
    r = post(s, '/logout.php', {}, origin='https://evil.example')
    check('a sign-out form posted from another site is refused', r.status_code == 403 and 'Signed in as demo' in page_of(s), r.status_code)

    def ask():
        back, _ = at_signula(s, post(s, '/signula-link.php', dict(password=LOCAL_PASSWORD)).headers['Location'])
        return confirm_page(s, back)[1]
    shown = ask()
    check('connecting first shows which SIGNula.id and which account, and connects nothing',
          ALICE in shown and '>demo<' in shown and not store()['links'] and 'your password' in page_of(s), shown[-500:])
    check('a confirmation posted from another site is refused',
          confirm(s, shown, origin='https://evil.example').status_code == 403 and not store()['links'])
    check('a confirmation for something not on the screen is refused',
          confirm(s, shown, ref='0' * 32).status_code == 409 and not store()['links'])
    r = confirm(s, shown, 'cancel')
    check('Cancel connects nothing, and the button cannot be used afterwards',
          r.headers['Location'] == '/' and confirm(s, shown).headers['Location'] == '/' and not store()['links'])
    shown = ask()
    r = confirm(s, shown, 'other')
    check('"That is not me" connects nothing and signs that person out of SIGNula',
          r.headers['Location'].startswith(ID + '/oauth/logout?') and not store()['links'], r.headers.get('Location'))
    get(s, r.headers['Location'])
    check('...without asking', 'You are signed in as' not in get(s, ID + '/oauth/logout').text)
    s.cookies.update(signula_login(ALICE).cookies)
    r = confirm(s, ask())
    check('connect: password, SIGNula, confirm, connected', r.status_code == 303 and 'Signed in with SIGNula.id' in page_of(s), r.text[-400:])
    check('the file holding ID tokens is readable only by its owner',
          os.stat(os.path.join(work, 'data', 'store.json')).st_mode & 0o777 == 0o600)

    r = post(s, '/logout.php', {})
    check('signing out of the app only leaves SIGNula signed in',
          r.headers['Location'] == '/' and 'Signed in as' not in page_of(s) and 'You are signed in as' in get(s, ID + '/oauth/logout').text)
    r, shown, used = web_signin(s)
    check('then "Sign in with SIGNula.id" opens the connected account',
          r.status_code == 303 and 'Signed in as demo' in page_of(s) and shown == '', r.text[-400:])
    check('the same reply cannot be used twice', get(s, used).status_code == 400)

    # ----------------------------------------------- state and login fixation
    attacker = signula_login(ALICE)
    start = get(attacker, '/signula-start.php').headers['Location']
    theirs, _ = at_signula(attacker, start)
    victim = browser()
    r = get(victim, theirs)
    check("another browser's reply address signs nobody in", r.status_code == 400 and 'Signed in as' not in page_of(victim))
    get(victim, '/signula-start.php')
    r = get(victim, theirs)
    check("...nor when the victim has an attempt of their own under way", r.status_code == 400 and 'Signed in as' not in page_of(victim))
    check('...and the code was not spent by those tries', get(attacker, theirs).status_code == 303)

    # A second person cannot take over an already connected SIGNula account
    second = signula_login(ALICE)
    post(second, '/login.php', dict(user=BOB, password=LOCAL_PASSWORD))
    back, _ = at_signula(second, post(second, '/signula-link.php', dict(password=LOCAL_PASSWORD)).headers['Location'])
    r = confirm(second, confirm_page(second, back)[1])
    check('a SIGNula account already connected elsewhere is refused', r.status_code == 409, r.status_code)

    # A connect started by one local user is not finished for another
    swap = signula_login(BOB)
    post(swap, '/login.php', dict(user='demo', password=LOCAL_PASSWORD))
    back, _ = at_signula(swap, post(swap, '/signula-link.php', dict(password=LOCAL_PASSWORD)).headers['Location'])
    post(swap, '/login.php', dict(user=BOB, password=LOCAL_PASSWORD))
    check('a connect is not finished for a different local user', get(swap, back).status_code == 403
          and not any('bob' in v for v in store()['links'].values() if v == 'demo'))
    check('only alice is connected, to demo', list(store()['links'].values()) == ['demo'], store()['links'])

    # ----------------------------------------------------------- disconnecting
    r = post(s, '/signula-link.php', dict(password='wrong', disconnect='1'))
    check('disconnecting needs the password', r.status_code == 401 and list(store()['links'].values()) == ['demo'])
    r = post(s, '/signula-link.php', dict(password=LOCAL_PASSWORD, disconnect='1'))
    check('disconnect: the link and its sign-ins go, the person stays signed in locally',
          not store()['links'] and 'your password' in page_of(s)
          and not any(x['user'] == 'demo' and x['provider'] for x in store()['sessions'].values()), store()['links'])
    check('...and SIGNula no longer opens the account', web_signin(browser_with(s))[0].status_code == 403)
    back, _ = at_signula(s, post(s, '/signula-link.php', dict(password=LOCAL_PASSWORD)).headers['Location'])
    confirm(s, confirm_page(s, back)[1])
    web_signin(s)

    # ------------------------------------------------------------- phone app
    phone = signula_login(ALICE)
    sent, shown = phone_authorize(phone)
    check('phone app: SIGNula shows the Continue page', 'Continue to Example phone app' in shown, shown[:300])
    r = api('/signula-app.php', sent)
    token = r.json().get('token') if r.ok else None
    check('phone app: its server exchanges the code and finds the same person (grouped apps share the user ID)',
          r.status_code == 200 and r.json()['user'] == 'demo' and me(token).json() == {'user': 'demo', 'signula': True}, r.text)
    check('phone app: the same code does not work twice', api('/signula-app.php', sent).status_code == 400)
    sent, _ = phone_authorize(phone)
    check('phone app: a wrong nonce is refused', api('/signula-app.php', dict(sent, nonce=secrets.token_urlsafe(24))).status_code == 400)
    sent, _ = phone_authorize(phone)
    check('phone app: a wrong verifier is refused', api('/signula-app.php', dict(sent, codeVerifier='x' * 64)).status_code == 400)
    sent, _ = phone_authorize(phone)
    r = api('/signula-app.php', None, data=sent)
    check('phone endpoint refuses a web form', r.status_code == 400 and r.json()['error'] == 'bad_request', r.text)
    check('...and sets no cookie', 'Set-Cookie' not in api('/signula-app.php', sent).headers)

    bobs = signula_login(BOB)
    sent, _ = phone_authorize(bobs)
    r = api('/signula-app.php', sent)
    check('phone app: an unconnected person is not signed in by name or e-mail',
          r.status_code == 403 and r.json()['error'] == 'not_connected', r.text)
    local = api('/app-login.php', dict(user=BOB, password=LOCAL_PASSWORD)).json()['token']
    sent, _ = phone_authorize(bobs)
    r = api('/signula-app.php', dict(sent, password='wrong'), token=local)
    check('phone app: connecting with a wrong password is refused', r.status_code == 401, r.text)
    r = api('/signula-app.php', dict(sent, password=LOCAL_PASSWORD))
    check('phone app: a connect that lost its Authorization header is not treated as a sign-in', r.status_code == 401, r.text)
    r = api('/signula-app.php', dict(sent, password=LOCAL_PASSWORD), token=local)
    check('phone app: connecting with the password works (the code was still unused)', r.status_code == 200, r.text)
    bob_token = r.json().get('token', '')

    # ------------------------------------------------- signing out everywhere
    password_only = browser()
    post(password_only, '/login.php', dict(user='demo', password=LOCAL_PASSWORD))
    check('phone and web signed in', me(token).status_code == 200 and 'Signed in with SIGNula.id' in page_of(s))
    r = post(s, '/logout.php', dict(everywhere='1'))
    out_url = r.headers['Location']
    r = get(s, out_url)
    check('the sign-out address is accepted without asking and returns to the app',
          r.status_code == 303 and r.headers['Location'] == APP + '/index.php', (r.status_code, r.headers.get('Location'), r.text[-300:]))
    check('signed out of SIGNula', 'You are signed in as' not in get(s, ID + '/oauth/logout').text)

    # The web SIGNula session ended; the phone's is a different one
    check("the phone's sign-in is untouched", me(token).status_code == 200)
    url = php("""require $argv[1]; $c = new SignulaClient(json_decode(file_get_contents($argv[2]), true)['signula']);
                 echo $c->signOutUrl($argv[3], 'z', true);""",
              LIB, os.path.join(work, 'config.json'),
              next(x['idToken'] for x in store()['sessions'].values() if claims(x['idToken'] or 'a.e30.b').get('aud') == PHONE
                   and x['user'] == 'demo'))
    r = get(phone, url)
    check('phone sign-out address returns to the app scheme',
          r.status_code == 303 and r.headers['Location'] == 'app.example.signin:/signed-out?state=z', (r.status_code, r.headers.get('Location'), r.text[-300:]))
    check('SIGNula told the app (back-channel): the phone token stops working', me(token).status_code == 401, me(token).text)
    check("another person's phone sign-in is untouched", me(bob_token).status_code == 200)
    check('a session made with the local password is untouched', 'Signed in as demo' in page_of(password_only))

    # A sign-out with no session id (password reset and the like): all of that person's
    web2 = signula_login(ALICE)
    web_signin(web2)
    check('signed in again', 'Signed in with SIGNula.id' in page_of(web2))
    php("LogoutService::everythingEnded((int) Database::fetchOne('SELECT userID FROM tblUsers WHERE email=?', [$argv[1]], 's')['userID'], 'test'); echo 'ok';", ALICE)
    deliver()
    check('"end everything" reaches the app', 'Signed in as' not in page_of(web2), page_of(web2))
    check('...but not the password session or the other person',
          'Signed in as demo' in page_of(password_only) and me(bob_token).status_code == 200 and me(local).status_code == 200)

    # "Sign out everywhere else" / password change: the web sign-in is kept
    kept = signula_login(ALICE)
    web_signin(kept)
    sent, _ = phone_authorize(signula_login(ALICE))
    other_phone = api('/signula-app.php', sent).json()['token']
    web_sid = next(x['sid'] for x in reversed(list(store()['sessions'].values())) if x['user'] == 'demo' and x['clientId'] == web_id)
    time.sleep(2)
    php("""$row = Database::fetchOne('SELECT userID, userSessionID FROM tblOAuthSessions WHERE sid=?', [$argv[1]], 's');
           LogoutService::everythingEnded((int) $row['userID'], 'test', (int) $row['userSessionID']); echo 'ok';""", web_sid)
    deliver()
    check('"everywhere else" ends the phone sign-in', me(other_phone).status_code == 401, me(other_phone).text)
    check('...and not the web sign-in the person kept', 'Signed in with SIGNula.id' in page_of(kept), page_of(kept))

    # The same logout token a second time does nothing
    web_signin(kept)
    sub_ = next(x['sub'] for x in store()['sessions'].values() if x['user'] == 'demo' and x['clientId'] == web_id)
    logout = php("echo LogoutService::logoutToken($argv[1], $argv[2], null);", web_id, sub_)
    r = browser().post(APP + '/signula-backchannel.php', data=dict(logout_token=logout))
    check('a logout token for the website ends its sign-ins', r.status_code == 200 and 'Signed in as' not in page_of(kept), r.status_code)
    web_signin(kept)
    r = browser().post(APP + '/signula-backchannel.php', data=dict(logout_token=logout))
    check('the same logout token again is answered 200 and ends nothing',
          r.status_code == 200 and 'Signed in with SIGNula.id' in page_of(kept), r.status_code)

    r = browser().post(APP + '/signula-backchannel.php', data=dict(logout_token='rubbish'))
    check('a made-up logout token is answered 400 and ends nothing', r.status_code == 400 and me(bob_token).status_code == 200)
    r = browser().post(APP + '/signula-backchannel.php', data=dict(logout_token=claims_token()))
    check('an ID token is not a logout token', r.status_code == 400 and me(bob_token).status_code == 200)

    # ---------------------------------------- unconfirmed connection attempts
    post(s, '/login.php', dict(user='demo', password=LOCAL_PASSWORD))
    post(s, '/signula-link.php', dict(password=LOCAL_PASSWORD, disconnect='1'))

    def held():
        # demo, signed in to alice's SIGNula.id, on the confirmation page
        data = store()
        data['pending'] = {}  # nothing left over from the check before
        with open(os.path.join(work, 'data', 'store.json'), 'w') as f: json.dump(data, f)
        t = signula_login(ALICE)
        post(t, '/login.php', dict(user='demo', password=LOCAL_PASSWORD))
        back, _ = at_signula(t, post(t, '/signula-link.php', dict(password=LOCAL_PASSWORD)).headers['Location'])
        page = confirm_page(t, back)[1]
        assert ALICE in page and len(store()['pending']) == 1, page[-500:]
        return t, page, next(iter(store()['pending'].values()))['signin']

    def not_connected(t, page):
        r = confirm(t, page)
        ok = r.headers.get('Location') == '/' and 'demo' not in store()['links'].values() and 'your password' in page_of(t)
        post(t, '/signula-link.php', dict(password=LOCAL_PASSWORD, disconnect='1'))
        return ok

    t, page, _ = held()
    post(t, '/logout.php', {})
    check('signing out of the app clears the unconfirmed attempt', not store()['pending'], store()['pending'])

    t, page, _ = held()
    data = store()
    for p in data['pending'].values(): p['expires'] = int(time.time()) - 1
    with open(os.path.join(work, 'data', 'store.json'), 'w') as f: json.dump(data, f)
    get(browser_with(t), '/signula-link.php'); page_of(t)  # any ordinary visit
    check('an expired attempt and its ID token are removed from the file', not store()['pending'], store()['pending'])

    t, page, signin = held()
    logout = php("echo LogoutService::logoutToken($argv[1], $argv[2], $argv[3]);", web_id, signin['sub'], signin['sid'])
    r = browser().post(APP + '/signula-backchannel.php', data=dict(logout_token=logout))
    check('SIGNula ends that sign-in while the confirm page is open: Connect starts nothing',
          r.status_code == 200 and not_connected(t, page), (r.status_code, store()['links']))

    t, page, _ = held()
    php("LogoutService::everythingEnded((int) Database::fetchOne('SELECT userID FROM tblUsers WHERE email=?', [$argv[1]], 's')['userID'], 'test'); echo 'ok';", ALICE)
    deliver()
    check('...the same for "end everything"', not_connected(t, page), store()['links'])

    published_samples()

    # ------------------------------------------------------------ real browser
    if not os.environ.get('SKIP_BROWSER'):
        php("Database::query('DELETE FROM tblRateLimits'); echo 'ok';")
        modules = os.environ.get('NODE_PATH') or subprocess.run(['npm', 'root', '-g'], capture_output=True, text=True).stdout.strip()
        r = subprocess.run(['node', os.path.join(ROOT, '_tests', 'e2e', 'client_library_browser.js')], capture_output=True, text=True,
                           timeout=180, env=dict(os.environ, NODE_PATH=modules, APP=APP, ID=ID, EMAIL=CAROL,
                                                 PASSWORD=PASSWORD, LOCAL_PASSWORD=LOCAL_PASSWORD))
        check('a real browser can sign in, connect, confirm, sign in with SIGNula and sign out',
              r.returncode == 0, r.stdout[-600:] + r.stderr[-900:])

    # ----------------------------------------------------------------- network
    exchange = "$c->exchangeAppCode('c', str_repeat('v', 43), str_repeat('n', 22));"
    empty_ca = os.path.join(work, 'other-ca.pem')
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=other',
                    '-keyout', os.path.join(work, 'other.key'), '-out', empty_ca], check=True, capture_output=True)
    got = library(ID, exchange, ca=empty_ca)
    check('an untrusted certificate is refused', got == 'network', got)
    got = library(ID.replace('id.test.example', '127.0.0.1'), exchange)
    check('a certificate for another name is refused', got == 'network', got)
    got = library('https://internal.test.example:8444', exchange)
    check('a redirect from the token address is not followed', got == 'failed' and redirect_hits == [], (got, redirect_hits))
    token_for_keys = b64(b'{"alg":"RS256","typ":"logout+jwt","kid":"k"}') + '.' + b64(b'{}') + '.AA'
    got = library('https://internal.test.example:8444', "$c->validateLogoutToken('%s');" % token_for_keys)
    check('a redirect from the key address is not followed', got == 'key' and redirect_hits == [], (got, redirect_hits))

    logs = ''.join(open(os.path.join(work, f)).read() for f in os.listdir(work) if f.startswith('php-'))
    check('no PHP warnings or errors from the example app',
          not re.search(r'PHP (Warning|Fatal|Notice|Deprecated|Parse).*clients', logs), re.findall(r'PHP .*clients.*', logs)[:3])
    check('no code or token in what the example app logged',
          not re.search(r'SIGNula (sign-in|logout|app sign-in): .*(eyJ|[A-Za-z0-9_-]{30})', logs))

def samples(page):
    """The PHP examples printed in a developer guide, without their tags"""
    with open(os.path.join(WEB, 'private_html', 'api', 'docs', 'guides', page + '.php')) as f:
        found = re.findall(r'<code>(&lt;\?php.*?)</code>', f.read(), re.S)
    return [re.sub(r'^<\?php|\?>\s*$', '', html.unescape(x)) for x in found]

def published_samples():
    """Run the quickstart and server-side guides' examples as printed (test addresses put in)"""
    base = 'https://rp.test.example:8445'
    docroot = os.path.join(work, 'samples')
    os.mkdir(docroot)
    client_id, secret = json.loads(php("""
    $c = OAuthClientManager::registerClient(null, 'Docs samples ' . $argv[2], 'confidential',
        [$argv[1] . '/quick-callback.php', $argv[1] . '/server-callback.php'], ['openid','profile','email','offline_access'], ['isFirstParty'=>true]);
    echo json_encode([$c['clientIdentifier'], $c['clientSecret']]);
    """, base, RUN))
    q, v = samples('oidc-quickstart'), samples('oidc-server')
    # server guide: 0 start, 1 exchange, 2 verify, 3 refresh, 4 and 5 storage, 6 logout
    assert len(q) == 4 and len(v) == 7, (len(q), len(v))
    pages = {'quick-start': q[0], 'quick-callback': ''.join(q[1:]).replace('/auth/callback', '/quick-callback.php'),
             'server-start': v[0], 'server-callback': v[1] + v[2], 'server-refresh': v[3], 'server-logout': v[6]}
    for name, code in pages.items():
        code = (code.replace('https://app.example.com/auth/callback', base + '/' + name.split('-')[0] + '-callback.php')
                    .replace('https://app.example.com', base).replace('https://signula.id', ID))
        if name == 'server-callback':  # the storage example keeps the refresh token
            code = code.replace("unset($_SESSION['oauth']);", "unset($_SESSION['oauth']); $_SESSION['refresh_token'] = $tokens['refresh_token'];")
        with open(os.path.join(docroot, name + '.php'), 'w') as f: f.write('<?php' + code)
    prepend = os.path.join(work, 'prepend.php')
    with open(prepend, 'w') as f:
        f.write("<?php foreach (['JWTExceptionWithPayloadInterface','BeforeValidException','ExpiredException',"
                "'SignatureInvalidException','Key','JWT','JWK'] as $n) require_once %s . $n . '.php';"
                "function findOrCreateUser(string $issuer, string $sub): string { return 'local-1'; }"
                % json.dumps(os.path.join(ROOT, 'clients', 'php', 'jwt') + '/'))
    start_php(8201, docroot, env={'SIGNULA_CLIENT_ID': client_id, 'SIGNULA_CLIENT_SECRET': secret},
              ini=['openssl.cafile=' + CERT, 'auto_prepend_file=' + prepend])
    serve('93.184.216.34', 8445, Proxy, 8201)
    time.sleep(1)

    def begin(s, guide, **change):
        url = s.get(base + '/%s-start.php' % guide, allow_redirects=False).headers['Location']
        for name, value in change.items():
            url = re.sub(r'(?<=[?&]%s=)[^&]*' % name, value, url)
        return at_signula(s, url)[0]

    for guide in ('quick', 'server'):
        s = signula_login('alice%s@example.test' % RUN)
        back = begin(s, guide)
        before = next((c.value for c in s.cookies if c.name == 'PHPSESSID' and 'rp.' in c.domain), None)
        r = s.get(back, allow_redirects=False)
        after = r.cookies.get('PHPSESSID')
        check(guide + ' guide example signs in', r.status_code == 302 and r.headers.get('Location') == '/dashboard', (r.status_code, r.text[-400:]))
        check(guide + ' guide example gives a new session ID at sign-in', None not in (before, after) and before != after, (before, after))
        if guide == 'server':
            r = s.get(base + '/server-refresh.php', allow_redirects=False)
            check('server guide refresh example runs', r.status_code == 200 and r.text.strip() == '', (r.status_code, r.headers.get('Location'), r.text[-400:]))
            r = s.get(base + '/server-logout.php', allow_redirects=False)
            check('server guide sign-out example runs', r.status_code == 302 and r.headers['Location'] == '/' and r.text == '', (r.status_code, r.text[-400:]))

    s = signula_login('alice%s@example.test' % RUN)
    r = s.get(base + '/quick-callback.php?code=x&state=y', allow_redirects=False)
    check('quickstart: a reply with no attempt is not answered 200', r.status_code == 400, r.status_code)
    for guide in ('quick', 'server'):
        back = begin(s, guide)
        r = s.get(re.sub(r'(?<=[?&]code=)[^&]*', 'rubbish', back), allow_redirects=False)
        check(guide + ' guide: a refused code is not answered 200', r.status_code == 400, (r.status_code, r.text[-200:]))
        r = s.get(begin(s, guide, nonce='another-nonce-0123456789'), allow_redirects=False)
        check(guide + ' guide: a token that fails the checks is not answered 200', r.status_code == 400, (r.status_code, r.text[-200:]))
    logs = open(os.path.join(work, 'php-8201.log')).read()
    check('no PHP errors or warnings from the printed examples', not re.search(r'PHP (Warning|Fatal|Notice|Deprecated|Parse)', logs),
          re.findall(r'PHP .*', logs)[:3])

def claims_token():
    return next(x['idToken'] for x in store()['sessions'].values() if x['idToken'])

try:
    main()
finally:
    for p in processes:
        try: os.killpg(p.pid, 15)
        except ProcessLookupError: pass
    if failed or sys.exc_info()[0]:
        print('server logs kept in', work)
    else:
        shutil.rmtree(work, ignore_errors=True)
print('%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
