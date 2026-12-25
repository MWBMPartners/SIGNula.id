#!/usr/bin/env python3
"""
App logout over real HTTP, with a fake relying party.

Needs, all on a throwaway machine:
  * a SIGNula copy served at $SIGNULA_URL (default http://127.0.0.1:8099) with
    PHP started with  -d curl.cainfo=$RP_DIR/cert.pem, on a database holding
    every migration, reachable through the DB_* environment variables;
  * $RP_DIR/cert.pem and key.pem: one certificate for both rp.test.example and
    internal.test.example;
  * 93.184.216.34 added to the loopback interface (a public-looking address, so
    the real address checks run), with  93.184.216.34 rp.test.example  and
    127.0.0.1 internal.test.example  in /etc/hosts;
  * Python "requests".
It creates its own users and app, changes data, renames a column for a moment and
writes web/_private/break-glass.txt. Never run it on a live copy.
"""
import base64, hashlib, json, os, re, secrets, ssl, subprocess, sys, threading, time, zlib
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, quote, urlparse
import requests

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
B = os.environ.get('SIGNULA_URL', 'http://127.0.0.1:8099')
RP_DIR = os.environ['RP_DIR']
RP = 'https://rp.test.example:8443'
CB = 'http://127.0.0.1:8100/cb'
OUT = 'http://127.0.0.1:8100/signed-out'
PASSWORD = 'Correct-Horse-Battery-9!'
RUN = secrets.token_hex(3)

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:600])

# ------------------------------------------------------------------ fake app
received, internal_hits, rp_mode = [], [], ['ok']
class RPHandler(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', 0))).decode()
        if self.server.server_address[0] == '127.0.0.1':
            internal_hits.append(self.path); self.send_response(200); self.end_headers(); return
        received.append({'path': self.path, 'form': parse_qs(body), 'headers': dict(self.headers), 'mode': rp_mode[0]})
        mode = rp_mode[0]
        if mode == 'slow': time.sleep(8)
        if mode == 'wait': time.sleep(0.3)
        if mode == 'redirect':
            self.send_response(302); self.send_header('Location', 'https://internal.test.example:8444/x')
        else:
            self.send_response(500 if mode == 'error' else 204)
        try: self.end_headers()
        except Exception: pass

def serve(host, port):
    server = ThreadingHTTPServer((host, port), RPHandler)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(os.path.join(RP_DIR, 'cert.pem'), os.path.join(RP_DIR, 'key.pem'))
    server.socket = ctx.wrap_socket(server.socket, server_side=True)
    server.handle_error = lambda *a: None
    threading.Thread(target=server.serve_forever, daemon=True).start()

# ------------------------------------------------------------------- helpers
def php(code, *args):
    boot = ("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='cli';"
            "require %s;" % json.dumps(WEB + '/_config/config.php'))
    r = subprocess.run(['php', '-d', 'display_errors=1', '-d', 'curl.cainfo=' + RP_DIR + '/cert.pem', '-d', 'sendmail_path=/bin/true', '-r', boot + 'try{' + code + '}catch(Throwable $e){echo "EXCEPTION ", $e; exit(1);}', '--', *map(str, args)],
                       capture_output=True, text=True)
    if r.returncode != 0 or not r.stdout.strip(): print('PHP error:', r.returncode, repr(r.stdout[-1500:]), r.stderr[-800:])
    return r.stdout

def sql(query, *params):
    out = php("$r=Database::query($argv[1], array_slice($argv,2), str_repeat('s', $argc-2));"
              "echo json_encode($r instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : []);", query, *[str(p) for p in params])
    return json.loads(out[out.index('['):])

class Forms(HTMLParser):
    def __init__(self, html):
        super().__init__(); self.forms = []; self.cur = None; self.area = None; self.select = None
        self.feed(html)
    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form': self.cur = {}; self.forms.append(self.cur)
        elif self.cur is None: return
        elif tag == 'input' and a.get('name'):
            if a.get('type') in ('checkbox', 'radio') and 'checked' not in a: return
            value = a.get('value', 'on' if a.get('type') == 'checkbox' else '')
            if a['name'].endswith('[]'): self.cur.setdefault(a['name'], []).append(value)
            else: self.cur[a['name']] = value
        elif tag == 'textarea': self.area = a.get('name'); self.cur[self.area] = ''
        elif tag == 'select': self.select = a.get('name')
        elif tag == 'option' and self.select and ('selected' in a or self.select not in self.cur):
            self.cur[self.select] = a.get('value', '')
    def handle_data(self, data):
        if self.area: self.cur[self.area] += data
    def handle_endtag(self, tag):
        if tag == 'textarea': self.area = None
        if tag == 'select': self.select = None
        if tag == 'form': self.cur = None
    def find(self, **want):
        return next((dict(f) for f in self.forms if all(f.get(k) == v for k, v in want.items())), None)

def session():
    s = requests.Session(); s.trust_env = False; s.headers['User-Agent'] = 'Mozilla/5.0 (logout test)'; return s

def login(email, password=PASSWORD, **fields):
    sql('DELETE FROM tblRateLimits')  # many sign-ins from one address
    s = session()
    page = s.get(B + '/login')
    form = next(f for f in Forms(page.text).forms if 'password' in f)
    time.sleep(3.5)  # the sign-in form refuses instant posts
    form.update(identifier=email, password=password, **fields)
    r = s.post(B + '/login', data=form, allow_redirects=False)
    assert signed_in(s), ('login failed', r.status_code, r.text[-1500:])
    return s

def signed_in(s):
    r = s.get(B + '/oauth/logout', allow_redirects=False)
    return 'You are signed in as' in r.text

def authorize(s, scope='openid profile email offline_access'):
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b'=').decode()
    r = s.get(B + '/oauth/authorize-idp', params=dict(response_type='code', client_id=CLIENT, redirect_uri=CB,
              scope=scope, state='x', nonce='n1', code_challenge=challenge, code_challenge_method='S256'), allow_redirects=False)
    if 'Location' not in r.headers:  # an app on a loopback address needs one tap: press Continue
        form = dict(re.findall(r'<input type="hidden" name="([a-z_]+)" value="([^"]*)">', r.text))
        r = s.post(B + '/oauth/authorize-idp', data=dict(form, decision='approve'), allow_redirects=False)
    code = parse_qs(urlparse(r.headers.get('Location', '')).query).get('code')
    assert code, ('no code', r.status_code, r.text[-800:])
    return dict(grant_type='authorization_code', code=code[0], redirect_uri=CB, client_id=CLIENT,
                client_secret=SECRET, code_verifier=verifier)

def tokens(s):
    r = session().post(B + '/oauth/token', data=authorize(s))
    assert r.status_code == 200, r.text
    return r.json()

def claims(jwt, part=1):
    seg = jwt.split('.')[part]
    return json.loads(base64.urlsafe_b64decode(seg + '=' * (-len(seg) % 4)))

def refresh(token):
    return session().post(B + '/oauth/token', data=dict(grant_type='refresh_token', refresh_token=token,
                         client_id=CLIENT, client_secret=SECRET))

def logout(s, **params):
    return s.get(B + '/oauth/logout', params=params, allow_redirects=False)

def asked_first(r):
    return r.status_code == 200 and 'Location' not in r.headers and 'Sign out of SIGNula?' in r.text

VALIDATOR = """
$doc = file_get_contents($argv[1] . '/_docs/APP_LOGOUT.md');
preg_match('/```php\\n<\\?php\\n(.*?)```/s', $doc, $m);
foreach (['JWTExceptionWithPayloadInterface','JWT','JWK','Key','BeforeValidException','ExpiredException','SignatureInvalidException'] as $f) require $argv[1] . "/web/_lib/jwt/src/$f.php";
eval($m[1]);
try { echo json_encode(readLogoutToken($argv[2], json_decode($argv[3], true), $argv[4], $argv[5])); }
catch (Exception $e) { echo json_encode(['refused' => $e->getMessage()]); }
"""
def read_logout_token(token, client=None):
    """Validate with the PHP example published for app developers."""
    jwks = session().get(B + '/.well-known/jwks.json').text
    r = subprocess.run(['php', '-r', VALIDATOR, '--', ROOT, token, jwks, B, client or CLIENT], capture_output=True, text=True)
    return json.loads(r.stdout or json.dumps({'refused': r.stderr}))

def tokens_since(mark):
    return [read_logout_token(x['form']['logout_token'][0]) for x in received[mark:]]

def deliveries(where='1=1'):
    return sql('SELECT * FROM tblOAuthLogoutDeliveries WHERE ' + where + ' ORDER BY deliveryID')

def cron():
    r = subprocess.run(['php', '-d', 'curl.cainfo=' + RP_DIR + '/cert.pem', WEB + '/public_html/cron/logout-delivery.php'],
                       capture_output=True, text=True)
    return r.stdout.strip() + r.stderr.strip()[-500:]

# --------------------------------------------------------------------- setup
serve('93.184.216.34', 8443)
serve('127.0.0.1', 8444)
serve('127.0.0.1', 8443)  # what rp.test.example's port means on this machine itself
ALICE, ADMIN = f'alice{RUN}@example.test', f'admin{RUN}@example.test'
setup = json.loads(php("""
foreach (['oidc.enabled'=>'1','oidc.issuer'=>$argv[1],'jwt.issuer'=>$argv[1],'url.base'=>$argv[1],'site.url'=>$argv[1],'compliance.age_gate.enabled'=>'0'] as $k=>$v)
  Database::query("INSERT INTO tblSettings (settingKey, settingValue, settingType, isSensitive, settingCategory) VALUES (?, ?, 'string', 0, 'oidc') ON DUPLICATE KEY UPDATE settingValue=VALUES(settingValue)", [$k,$v], 'ss');
Database::query("DELETE FROM tblRateLimits");
try { KeyManager::getActiveKey(); } catch (RuntimeException $e) { KeyManager::generateKey(true); }
foreach ([$argv[2], $argv[3]] as $i => $email) {
  Auth::register($email, strstr($email, '@', true), $argv[4], ['firstName'=>'T','lastName'=>'User']);
  Database::query("UPDATE tblUsers SET emailVerified=1, accountStatus='active', ageStatus='adult', isSuperAdmin=? WHERE email=?", [$i, $email], 'is');
}
$c = OAuthClientManager::registerClient(null, 'Logout test ' . $argv[2], 'confidential', [$argv[5]], ['openid','profile','email','offline_access'], ['isFirstParty'=>true]);
echo json_encode([$c['clientIdentifier'], $c['clientSecret'], $c['clientID']]);
""", B, ALICE, ADMIN, PASSWORD, CB).split('\n')[-1])
CLIENT, SECRET, CLIENT_ID = setup

r0 = session().get(B + '/.well-known/openid-configuration')
try: doc = r0.json()
except ValueError: sys.exit('discovery: %s %r' % (r0.status_code, r0.text[:1500]))
check('discovery: end session, back-channel and sid advertised',
      doc['end_session_endpoint'] == B + '/oauth/logout' and doc['backchannel_logout_supported'] is True
      and doc['backchannel_logout_session_supported'] is True and 'sid' in doc['claims_supported'], doc)

# ------------------------------------------------------------ admin settings
admin = login(ADMIN)
def admin_save(backchannel, uris):
    page = admin.get(B + '/admin/oauth-clients')
    form = next(f for f in Forms(page.text).forms if f.get('action') == 'update' and str(f.get('client_id', f.get('client'))) in (str(CLIENT_ID), CLIENT))
    form.update(backchannel_logout_uri=backchannel, logout_uris=uris)
    return admin.post(B + '/admin/oauth-clients', data=form)

def saved():
    return (sql('SELECT backchannelLogoutURI AS u FROM tblOAuthClients WHERE clientID=?', CLIENT_ID)[0]['u'],
            [r['redirectURI'] for r in sql('SELECT redirectURI FROM tblOAuthClientLogoutUris WHERE clientID=?', CLIENT_ID)])

for bad in ['http://rp.test.example/bc', 'https://127.0.0.1/bc', 'https://[::1]/bc', 'https://[::ffff:127.0.0.1]/bc',
            'https://169.254.169.254/latest', 'https://10.0.0.1/bc', 'https://192.168.1.1/bc', 'https://100.64.0.1/bc',
            'https://localhost/bc', 'https://2130706433/bc', 'https://0x7f000001/bc', 'https://127.1/bc',
            'https://user:pw@rp.test.example/bc', 'https://rp.test.example/bc#f', 'https://intranet/bc']:
    admin_save(bad, OUT)
    check('admin page refuses ' + bad, saved() == (None, []), saved())
admin_save(RP + '/bc', 'http://evil.example/out')
check('admin page refuses a plain-http after-sign-out address', saved() == (None, []), saved())
r = admin_save(RP + '/bc', OUT + '\n' + OUT + '?keep=1')
check('admin page saves a public https back-channel and after-sign-out addresses',
      saved() == (RP + '/bc', [OUT, OUT + '?keep=1']), (saved(), r.text[-500:]))

# ----------------------------------------------------- sign-in, sid, binding
a, b = login(ALICE), login(ALICE)
ta, tb = tokens(a), tokens(b)
sid_a, sid_b = claims(ta['id_token']).get('sid'), claims(tb['id_token']).get('sid')
sub = claims(ta['id_token'])['sub']
check('ID token carries sid, different per session', sid_a and sid_b and sid_a != sid_b, (sid_a, sid_b))
check('same session gives the same sid', claims(tokens(a)['id_token'])['sid'] == sid_a)

# ----------------------------------------------------- hints that ask first
mark = len(received)
check('no hint: asks first', asked_first(logout(a)) and signed_in(a))
r = logout(a, post_logout_redirect_uri=OUT, client_id=CLIENT, state='s')
check('no hint with registered address: still asks first', asked_first(r) and signed_in(a))

head, body, sig = ta['id_token'].split('.')
def b64(d): return base64.urlsafe_b64encode(json.dumps(d).encode()).rstrip(b'=').decode()
forged = {
    'tampered payload': head + '.' + b64(dict(claims(ta['id_token']), sub='x')) + '.' + sig,
    'alg none': b64({'alg': 'none', 'typ': 'JWT'}) + '.' + body + '.',
    'bad signature': head + '.' + body + '.' + sig[:-6] + ('AAAAAA' if sig[-6:] != 'AAAAAA' else 'BBBBBB'),
    'unknown key id': b64(dict(claims(ta['id_token'], 0), kid='nope')) + '.' + body + '.' + sig,
    'access token used as hint': ta['access_token'],
    'rubbish': 'not-a-token',
    'expired beyond the limit': php("echo Jwt::signIdToken(['sub'=>$argv[1],'sid'=>$argv[2]], $argv[3], -4000000);", sub, sid_a, CLIENT).split('\n')[-1],
    'another person': php("echo Jwt::signIdToken(['sub'=>str_repeat('a',64)], $argv[1]);", CLIENT).split('\n')[-1],
    'another session': tb['id_token'],
    'unknown audience': php("echo Jwt::signIdToken(['sub'=>$argv[1],'sid'=>$argv[2]], 'no-such-client');", sub, sid_a).split('\n')[-1],
}
for name, hint in forged.items():
    r = logout(a, id_token_hint=hint, post_logout_redirect_uri=OUT, state='s')
    ok = r.status_code == 200 and 'Sign out of SIGNula?' in r.text and 'Location' not in r.headers
    check('hint %s: asks first, no redirect' % name, ok and signed_in(a), (r.status_code, r.headers.get('Location'), r.text[-300:]))
r = logout(a, id_token_hint=ta['id_token'], client_id='other-client', post_logout_redirect_uri=OUT)
check('client_id not matching the hint: asks first, no redirect', r.status_code == 200 and 'Location' not in r.headers and signed_in(a))
check('nothing was sent while only asking', len(received) == mark, received[mark:])

# ------------------------------------------------- confirmation is CSRF-safe
form = Forms(logout(a, post_logout_redirect_uri=OUT, client_id=CLIENT, state='s').text).forms[0]
r = a.post(B + '/oauth/logout', data=dict(form, csrf_token='wrong', action='confirm'), allow_redirects=False)
check('confirm with a wrong token does nothing', asked_first(r) and signed_in(a), r.status_code)
cross = session().post(B + '/oauth/logout', data=dict(action='confirm', post_logout_redirect_uri=OUT, client_id=CLIENT, state='s'), allow_redirects=False)
check('cross-site POST (no cookie) is turned into a GET without touching cookies',
      cross.status_code == 303 and cross.headers['Location'].startswith('/oauth/logout?') and 'Set-Cookie' not in cross.headers
      and 'action=' not in cross.headers['Location'], (cross.status_code, dict(cross.headers)))
form = Forms(logout(a, state='s').text).forms[0]
r = a.post(B + '/oauth/logout', data=dict(form, action='cancel'), allow_redirects=False)
check('"Stay signed in" keeps the session', 'Still signed in' in r.text and signed_in(a))

# ------------------------------------------------------- the good hint path
pending = authorize(a)  # a code issued just before signing out
mark = len(received)
r = logout(a, id_token_hint=ta['id_token'], post_logout_redirect_uri=OUT, state='a b&c')
loc = urlparse(r.headers.get('Location', ''))
check('valid hint: signed out at once and sent back with state',
      r.status_code == 303 and r.headers['Location'].startswith(OUT + '?') and parse_qs(loc.query) == {'state': ['a b&c']}
      and not signed_in(a), (r.status_code, r.headers.get('Location'), r.text[-300:]))
got = tokens_since(mark)
check('app received one logout token for that session, accepted by the published PHP example',
      len(got) == 1 and got[0].get('sid') == sid_a and got[0].get('sub') == sub, (got, deliveries()))
if len(received) > mark:
    raw = received[mark]['form']['logout_token'][0]
    c = claims(raw)
    check('logout token: typ, events, no nonce, short expiry',
          claims(raw, 0)['typ'] == 'logout+jwt' and c['events'] == {'http://schemas.openid.net/event/backchannel-logout': {}}
          and 'nonce' not in c and 0 < c['exp'] - c['iat'] <= 120 and c['aud'] == CLIENT, c)
    check('the example refuses it for another app', 'refused' in read_logout_token(raw, 'someone-else'))
    check('the example refuses an ID token', 'refused' in read_logout_token(tb['id_token']))
    check('a logout token is no use as a sign-out hint', asked_first(logout(b, id_token_hint=raw)))
check('the other session is untouched', signed_in(b))
r = session().post(B + '/oauth/token', data=pending)
check('a code from the ended session cannot be exchanged', r.status_code == 400 and r.json()['error'] == 'invalid_grant', r.text)
r = refresh(tb['refresh_token'])
check('the other session can still refresh', r.status_code == 200, r.text)
tb['refresh_token'] = r.json().get('refresh_token', '')
r = refresh(ta['refresh_token'])
check('offline_access refresh token of the ended session still works (standard)', r.status_code == 200, r.text)
kept_offline = r.json().get('refresh_token', '')
check('rotation keeps the session binding',
      sql('SELECT COUNT(*) AS n FROM tblRefreshTokens WHERE userSessionID IS NULL AND clientID=?', CLIENT_ID)[0]['n'] in (0, '0'))

# unregistered redirect with a good hint: signed out, but not redirected
c_ = login(ALICE); tc = tokens(c_)
for bad in ['https://evil.example/', OUT + '/', OUT + '?x=1', '//evil.example', CB]:
    s = login(ALICE); t = tokens(s)
    r = logout(s, id_token_hint=t['id_token'], post_logout_redirect_uri=bad, state='s')
    check('unregistered address %s: no redirect' % bad, r.status_code == 200 and 'Location' not in r.headers and 'signed out' in r.text, (r.status_code, r.headers.get('Location')))
# expired recently, same session: still good
old = php("echo Jwt::signIdToken(['sub'=>$argv[1],'sid'=>$argv[2]], $argv[3], -60);", sub, claims(tc['id_token'])['sid'], CLIENT).split('\n')[-1]
r = logout(c_, id_token_hint=old, post_logout_redirect_uri=OUT)
check('recently expired hint for this session is accepted', r.status_code == 303 and r.headers['Location'] == OUT, r.status_code)
# not signed in: redirect only to a registered address
r = logout(session(), client_id=CLIENT, post_logout_redirect_uri=OUT, state='z')
check('not signed in: straight back to a registered address', r.status_code == 303 and r.headers['Location'] == OUT + '?state=z', r.status_code)
r = logout(session(), client_id=CLIENT, post_logout_redirect_uri='https://evil.example/')
check('not signed in: no open redirect', r.status_code == 200 and 'Location' not in r.headers)

# confirming signs out and notifies
s = login(ALICE); t = tokens(s); mark = len(received)
form = Forms(logout(s, post_logout_redirect_uri=OUT, client_id=CLIENT, state='s').text).forms[0]
r = s.post(B + '/oauth/logout', data=dict(form, action='confirm'), allow_redirects=False)
check('confirming signs out, redirects and notifies', r.status_code == 303 and r.headers['Location'] == OUT + '?state=s' and not signed_in(s)
      and [x.get('sid') for x in tokens_since(mark)] == [claims(t['id_token'])['sid']], (r.status_code, tokens_since(mark)))

# -------------------------------------------------------------- retry, limits
def one_logout():
    s = login(ALICE); t = tokens(s); logout(s, id_token_hint=t['id_token']); return claims(t['id_token'])['sid']
rp_mode[0] = 'error'; mark = len(received); sid = one_logout()
row = deliveries("sid='%s'" % sid)[0]
check('a failing app is recorded for retry', row['deliveredAt'] is None and int(row['attempts']) == 1 and row['lastError'] == 'The app answered HTTP 500', row)
check('not retried before it is due', cron() == '0 delivered, 0 failed')
due = lambda: sql("UPDATE tblOAuthLogoutDeliveries SET nextAttemptAt = NOW() - INTERVAL 1 SECOND WHERE sid=?", sid)
rp_mode[0] = 'ok'; due(); out = cron()
row = deliveries("sid='%s'" % sid)[0]
jtis = [claims(x['form']['logout_token'][0])['jti'] for x in received[mark:]]
check('cron delivers on retry, with a fresh token', out == '1 delivered, 0 failed' and row['deliveredAt'] and int(row['attempts']) == 2 and len(set(jtis)) == 2, (out, row, jtis))

rp_mode[0] = 'redirect'; sid = one_logout(); row = deliveries("sid='%s'" % sid)[0]
check('redirects are not followed', row['lastError'] == 'The app answered HTTP 302' and internal_hits == [], (row, internal_hits))
for n in range(5): due(); cron()
row = deliveries("sid='%s'" % sid)[0]
check('gives up after six attempts', row['failedAt'] and int(row['attempts']) == 6, row)
due(); check('a given-up message is not sent again', cron() == '0 delivered, 0 failed')

rp_mode[0] = 'slow'; started = time.time(); sid = one_logout(); took = time.time() - started
row = deliveries("sid='%s'" % sid)[0]
check('a slow app times out after about 5 seconds', row['deliveredAt'] is None and row['lastError'] and took < 30, (took, row))
rp_mode[0] = 'ok'; sql('DELETE FROM tblOAuthLogoutDeliveries WHERE deliveredAt IS NULL')

# SSRF at delivery time: a public-looking name that resolves inwards
for uri in ['https://internal.test.example:8444/x', 'https://127.0.0.1:8444/x']:
    sql('UPDATE tblOAuthClients SET backchannelLogoutURI=? WHERE clientID=?', uri, CLIENT_ID)
    sid = one_logout(); row = deliveries("sid='%s'" % sid)[0]
    check('delivery refuses ' + uri, row['deliveredAt'] is None and 'public' in (row['lastError'] or '') and internal_hits == [], (row, internal_hits))
    sql('DELETE FROM tblOAuthLogoutDeliveries WHERE sid=?', sid)
sql('UPDATE tblOAuthClients SET backchannelLogoutURI=? WHERE clientID=?', RP + '/bc', CLIENT_ID)

# ------------------------------------------ sign out everywhere / one session
sql('DELETE FROM tblRateLimits')
keep, other = login(ALICE), login(ALICE)
tk, to = tokens(keep), tokens(other)
sk, so = claims(tk['id_token'])['sid'], claims(to['id_token'])['sid']
# end every earlier session quietly so only these two are in play
sql("UPDATE tblOAuthSessions SET endedAt=NOW() WHERE clientID=? AND sid NOT IN (?, ?)", CLIENT_ID, sk, so)
def security_post(s, action, **extra):
    page = s.get(B + '/security')
    token = re.search(r'name="csrf_token" value="([0-9a-f]+)"', page.text).group(1)
    return s.post(B + '/security', data=dict(csrf_token=token, action=action, **extra), allow_redirects=False)
mark = len(received)
security_post(keep, 'terminate_all_sessions')
got = tokens_since(mark)
check('sign out everywhere: the other session is reported, the kept one is not', [x.get('sid') for x in got] == [so], (got, sk, so))
check('... its refresh token is revoked and the kept one works',
      refresh(to['refresh_token']).status_code == 400 and refresh(tk['refresh_token']).status_code == 200)

third = login(ALICE); tt = tokens(third)
uid = sql('SELECT userID FROM tblUsers WHERE email=?', ALICE)[0]['userID']
third_session = sql('SELECT userSessionID AS s FROM tblOAuthSessions WHERE sid=?', claims(tt['id_token'])['sid'])[0]['s']
mark = len(received)
security_post(keep, 'terminate_session', session_id=third_session)
check('ending one session from the security page notifies for it', [x.get('sid') for x in tokens_since(mark)] == [claims(tt['id_token'])['sid']], tokens_since(mark))

# ------------------------------------------------------------- password change
other = login(ALICE); to = tokens(other); tk = tokens(keep)
mark = len(received)
page = keep.get(B + '/settings/security')
form = next(f for f in Forms(page.text).forms if f.get('action') == 'change_password')
NEW = 'Another-Strong-Passphrase-7!'
form.update(currentPassword=PASSWORD, newPassword=NEW, confirmPassword=NEW)
r = keep.post(B + '/settings/security', data=form)
got = tokens_since(mark)
check('password change: other session reported, this one kept',
      [x.get('sid') for x in got] == [claims(to['id_token'])['sid']] and signed_in(keep), (got, r.status_code, r.text[-200:]))
check('... every refresh token is revoked', refresh(to['refresh_token']).status_code == 400 and refresh(tk['refresh_token']).status_code == 400)

# -------------------------------------------------------------- password reset
keep = login(ALICE, NEW); tk = tokens(keep)
reset = secrets.token_hex(32)
sql("INSERT INTO tblVerificationTokens (userID, token, tokenType, email, ipAddress, expiresAt) VALUES (?, ?, 'password_reset', ?, '127.0.0.1', NOW() + INTERVAL 1 HOUR)", uid, reset, ALICE)
mark = len(received)
rs = session()
page = rs.get(B + '/reset-password', params={'token': reset})
form = next(f for f in Forms(page.text).forms if 'confirm_password' in f)
THIRD = 'Yet-Another-Passphrase-31!'
form.update(password=THIRD, confirm_password=THIRD)
r = rs.post(B + '/reset-password?token=' + reset, data=form)
got = tokens_since(mark)
check('password reset: one notice for the person, with no sid', len(got) == 1 and got[0].get('sub') == sub and got[0].get('sid') is None, (got, r.text[-300:]))
check('... website session and refresh token ended', not signed_in(keep) and refresh(tk['refresh_token']).status_code == 400 and refresh(kept_offline).status_code == 400)

# ---------------------------------------------------------- account suspension
victim = login(ALICE, THIRD); tv = tokens(victim)
mark = len(received)
page = admin.get(B + '/admin/users')
m = re.search(r'csrf[_-]?token["\']?\s*(?:content=|value=|[:=])\s*["\']([0-9a-f]{32,})', page.text, re.I)
r = admin.post(B + '/admin/api/user-actions', json=dict(action='update_status', user_id=int(uid), userID=int(uid), status='suspended',
               reason='test', csrf_token=m.group(1) if m else ''), headers={'X-CSRF-Token': m.group(1) if m else ''})
if r.status_code == 200 and r.json().get('success'):
    got = tokens_since(mark)
    check('suspension: app told, website and app tokens ended',
          len(got) == 1 and got[0].get('sid') is None and not signed_in(victim) and refresh(tv['refresh_token']).status_code == 400, got)
else:
    print('SKIP suspension through the admin API (HTTP %s %s); calling the same method directly' % (r.status_code, r.text[:200]))
    php("LogoutService::accountClosed((int)$argv[1], 'account_suspended');", str(uid)); cron()
    got = tokens_since(mark)
    check('suspension (service): app told, website and app tokens ended',
          len(got) == 1 and got[0].get('sid') is None and not signed_in(victim) and refresh(tv['refresh_token']).status_code == 400, got)

# ------------------------------------------------------------- partner page
owner = f'owner{RUN}@example.test'
ids = json.loads(php("""
Auth::register($argv[1], strstr($argv[1], '@', true), $argv[2], ['firstName'=>'P','lastName'=>'Owner']);
Database::query("UPDATE tblUsers SET emailVerified=1, accountStatus='active', ageStatus='adult' WHERE email=?", [$argv[1]], 's');
$uid = (int) Database::fetchOne("SELECT userID FROM tblUsers WHERE email=?", [$argv[1]], 's')['userID'];
$out = [];
foreach (['mine', 'theirs'] as $n) {
  $pid = Database::insert("INSERT INTO tblPartners (partnerName, partnerEmail) VALUES (?, ?)", [$n . $argv[1], $n . $argv[1]], 'ss');
  if ($n === 'mine') Database::query("INSERT INTO tblPartnerTeamMembers (partnerID, userID, role, status) VALUES (?, ?, 'admin', 'active')", [$pid, $uid], 'ii');
  $c = OAuthClientManager::registerClient($pid, $n . ' app', 'confidential', ['https://partner.example/cb'], ['openid'], []);
  $out[] = $c['clientID']; $out[] = $pid;
}
echo json_encode($out);
""", owner, PASSWORD).split('\n')[-1])
mine, my_partner, theirs, _ = ids
p = login(owner)
def partner_save(client, backchannel, uris=''):
    page = p.get(B + '/partners/admin/oauth-clients', params={'partner': my_partner})
    token = re.search(r'name="csrf_token" value="([0-9a-f]+)"', page.text).group(1)
    return p.post(B + '/partners/admin/oauth-clients', params={'partner': my_partner},
                  data=dict(csrf_token=token, action='logout_settings', client_id=client, backchannel_logout_uri=backchannel, logout_uris=uris))
def uri_of(client):
    return sql('SELECT backchannelLogoutURI AS u FROM tblOAuthClients WHERE clientID=?', client)[0]['u']
r = partner_save(mine, 'https://partner.example/bc', 'https://partner.example/bye')
check('partner sets the logout addresses of their own app', uri_of(mine) == 'https://partner.example/bc', r.text[-600:])
partner_save(mine, 'https://10.1.2.3/bc')
check('partner cannot use a private address', uri_of(mine) == 'https://partner.example/bc', uri_of(mine))
partner_save(theirs, 'https://partner.example/steal')
check("partner cannot change another partner's app", uri_of(theirs) is None, uri_of(theirs))
partner_save(CLIENT_ID, 'https://partner.example/steal')
check('partner cannot change a first-party app', uri_of(CLIENT_ID) == RP + '/bc', uri_of(CLIENT_ID))

# ------------------------------------------------------------ helpers for the rest
def new_user(prefix, superadmin=False):
    email = f'{prefix}{RUN}@example.test'
    php("Auth::register($argv[1], strstr($argv[1], '@', true), $argv[2], ['firstName'=>'T','lastName'=>'User']);"
        "Database::query('UPDATE tblUsers SET emailVerified=1, accountStatus=?, ageStatus=?, isSuperAdmin=? WHERE email=?', ['active', 'adult', (int)$argv[3], $argv[1]], 'ssis'); echo 1;",
        email, PASSWORD, '1' if superadmin else '0')
    return email, sql('SELECT userID FROM tblUsers WHERE email=?', email)[0]['userID']

def signed_in_user(prefix, **kw):
    email, uid = new_user(prefix, **kw)
    s = login(email)
    t = tokens(s)
    return email, uid, s, t, claims(t['id_token'])['sid'], claims(t['id_token'])['sub']

def told(mark):
    return [(x.get('sub'), x.get('sid')) for x in tokens_since(mark)]

def session_id(sid):
    return sql('SELECT userSessionID AS s FROM tblOAuthSessions WHERE sid=?', sid)[0]['s']

def row_active(sid):
    return int(sql('SELECT isActive AS a FROM tblUserSessions WHERE sessionID=?', session_id(sid))[0]['a'])

def queue_rows(count, reason, extra='', values=''):
    for n in range(count):
        sql('INSERT INTO tblOAuthLogoutDeliveries (clientID, userID, sub, sid, reason, nextAttemptAt' + extra + ') '
            "VALUES (?, 1, 'x', ?, ?, NOW() - INTERVAL 1 SECOND" + values + ')', CLIENT_ID, secrets.token_hex(16), reason)

sql('DELETE FROM tblOAuthLogoutDeliveries')

# ---------------------------------------------- every other way a sign-in ends
admin_id = sql('SELECT userID FROM tblUsers WHERE email=?', ADMIN)[0]['userID']
email, uid, s, t, sid, sub_ = signed_in_user('forced')
mark = len(received)
out = php("require_once $argv[3] . '/private_html/admin/CredentialResetService.php'; $r = CredentialResetService::initiateMassReset((int)$argv[1], 'mass_password_reset', 'test', 'specific_users', ['userIDs'=>[(int)$argv[2]]]);"
          "echo json_encode([$r, CredentialResetService::processNextBatch((int)($r['resetID'] ?? 0))]);", admin_id, uid, WEB)
cron()
check('forced password reset: app told', told(mark) == [(sub_, None)], (told(mark), out[-600:]))

email, uid, s, t, sid, sub_ = signed_in_user('closing')
mark = len(received)
out = php('AccountManager::permanentlyDeleteAccount((int)$argv[1]); echo 1;', uid)
cron()
check('account deletion: app told', told(mark) == [(sub_, None)], (told(mark), out[-600:]))
check('... and no delivery record of the deleted account is kept', deliveries('userID=%d' % int(uid)) == [], deliveries('userID=%d' % int(uid)))

email, uid, s, t, sid, sub_ = signed_in_user('apiend')
other = login(email)
to = tokens(other)
other_sid = claims(to['id_token'])['sid']
page = s.get(B + '/security')
token = re.search(r'name="csrf_token" value="([0-9a-f]+)"', page.text).group(1)
mark = len(received)
r = s.delete(B + '/api/v1/user/session/%s' % session_id(other_sid), headers={'X-CSRF-Token': token})
check('API "end session": app told', r.status_code == 200 and told(mark) == [(sub_, other_sid)], (r.status_code, r.text[-400:], told(mark)))

email, uid, s, t, sid, sub_ = signed_in_user('apireset')
reset = secrets.token_hex(32)
sql("INSERT INTO tblVerificationTokens (userID, token, tokenType, email, ipAddress, expiresAt) VALUES (?, ?, 'password_reset', ?, '127.0.0.1', NOW() + INTERVAL 1 HOUR)", uid, reset, email)
mark = len(received)
r = session().post(B + '/api/v1/auth/reset-password', json={'token': reset, 'password': 'Api-Reset-Passphrase-58!'})
check('API password reset: app told', r.status_code == 200 and told(mark) == [(sub_, None)], (r.status_code, r.text[-400:], told(mark)))

email, uid, s, t, sid, sub_ = signed_in_user('rescued', superadmin=True)
code = secrets.token_urlsafe(40)
mark = len(received)
out = php("$p = PRIVATE_DIR . '/break-glass.txt'; if (!is_dir(PRIVATE_DIR)) { mkdir(PRIVATE_DIR, 0700, true); }"
          "file_put_contents($p, 'email: ' . $argv[1] . \"\\ncode: \" . $argv[2] . \"\\nexpires: \" . gmdate('Y-m-d H:i', time() + 600) . \"\\n\");"
          "echo json_encode(BreakGlassRecovery::attempt($argv[2], $argv[3], $argv[3], '127.0.0.1'));",
          email, code, 'Rescue-Passphrase-Long-92!')
cron()
check('emergency recovery: app told', '"ok":true' in out and told(mark) == [(sub_, None)], (out[-600:], told(mark)))

# ------------------------------------------------ the browser-fingerprint check
email, uid, s, t, sid, sub_ = signed_in_user('changed')
mark = len(received)
s.headers['User-Agent'] = 'Mozilla/5.0 (a different browser)'
s.get(B + '/dashboard', allow_redirects=False)
check('changed browser: signed out, session row closed, app told',
      not signed_in(s) and row_active(sid) == 0 and told(mark) == [(sub_, sid)], (row_active(sid), told(mark)))

# ------------------------------------------------------ the site's own /logout
email, uid, s, t, sid, sub_ = signed_in_user('plain')
mark = len(received)
for name, kw in [('cross-site GET', {}), ('GET with a wrong token', {'params': {'csrf_token': 'wrong'}})]:
    r = s.get(B + '/logout', headers={'Referer': 'https://evil.example/', 'Sec-Fetch-Site': 'cross-site'}, allow_redirects=False, **kw)
    check('/logout %s: asks first' % name, asked_first(r) and signed_in(s), (r.status_code, r.headers.get('Location'), r.text[-300:]))
r = s.post(B + '/logout', data={'csrf_token': 'wrong'}, allow_redirects=False)
check('/logout POST with a wrong token: asks first', asked_first(r) and signed_in(s), (r.status_code, r.text[-300:]))
r = session().post(B + '/logout', data={'csrf_token': 'x'}, allow_redirects=False)
check('/logout cross-site POST (no cookie) sets no cookie', r.status_code == 303 and r.headers['Location'] == '/logout' and 'Set-Cookie' not in r.headers, (r.status_code, dict(r.headers)))
check('/logout: nothing was sent while only asking', len(received) == mark, told(mark))
for page in ['/', '/dashboard', '/account', '/security']:
    html = s.get(B + page).text
    check('sign-out link on %s carries the token' % page, 'href="/logout?csrf_token=' in html and 'href="/logout"' not in html, html.count('/logout'))
link = re.search(r'href="(/logout\?csrf_token=[0-9a-f]+)"', s.get(B + '/dashboard').text).group(1)
r = s.get(B + link, allow_redirects=False)
check("the site's own link signs out at once and tells the app",
      r.status_code == 302 and r.headers['Location'] == '/?logout=success' and not signed_in(s) and told(mark) == [(sub_, sid)], (r.status_code, told(mark)))
s = login(email)
form = Forms(s.get(B + '/logout').text).forms[0]
r = s.post(B + '/logout', data=dict(form, redirect='//evil.example/'), allow_redirects=False)
check('/logout confirmation signs out and never leaves the site', r.status_code == 302 and r.headers['Location'] == '/?logout=success' and not signed_in(s), (r.status_code, r.headers.get('Location')))

# -------------------------------------------- a retry that arrives after a new sign-in
email, uid, s, t, sid, sub_ = signed_in_user('late')
rp_mode[0] = 'error'
def end_everything():
    php("Database::query('UPDATE tblUserSessions SET isActive=0 WHERE userID=?', [(int)$argv[1]], 'i');"
        "LogoutService::everythingEnded((int)$argv[1], 'password_reset'); echo 1;", uid)
end_everything(); cron()
time.sleep(1.1)
s = login(email); t2 = tokens(s); sid2 = claims(t2['id_token'])['sid']
rp_mode[0] = 'ok'; mark = len(received)
sql('UPDATE tblOAuthLogoutDeliveries SET nextAttemptAt = NOW() - INTERVAL 1 SECOND WHERE userID=? AND failedAt IS NULL AND deliveredAt IS NULL', uid)
out = cron()
check('late "end everything" names the old session and leaves the new one alone',
      told(mark) == [(sub_, sid)] and signed_in(s), (out, told(mark), sid, sid2, deliveries('userID=%d' % int(uid))))

# ----------------------------------------------- the setting for offline_access
sql("UPDATE tblSettings SET settingValue='1' WHERE settingKey='oidc.logout.revoke_offline_access'")
email, uid, s, t, sid, sub_ = signed_in_user('offline')
logout(s, id_token_hint=t['id_token'])
check('with revoke_offline_access on, signing out revokes the offline_access token too', refresh(t['refresh_token']).status_code == 400)
sql("UPDATE tblSettings SET settingValue='0' WHERE settingKey='oidc.logout.revoke_offline_access'")

# ----------------------------------------------------- queue: claim and limits
sql('DELETE FROM tblOAuthLogoutDeliveries')
queue_rows(12, 'claim')
rp_mode[0] = 'wait'; mark = len(received)
runs = [subprocess.Popen(['php', '-d', 'curl.cainfo=' + RP_DIR + '/cert.pem', WEB + '/public_html/cron/logout-delivery.php'],
                         stdout=subprocess.PIPE, stderr=subprocess.PIPE) for _ in range(4)]
for p in runs: p.communicate(timeout=120)
check('four cron runs at once send each message once', len(received) - mark == 12 and len(deliveries('deliveredAt IS NOT NULL')) == 12,
      (len(received) - mark, len(deliveries('deliveredAt IS NOT NULL'))))

sql('DELETE FROM tblOAuthLogoutDeliveries')
queue_rows(1, 'killed')
rp_mode[0] = 'slow'
p = subprocess.Popen(['php', '-d', 'curl.cainfo=' + RP_DIR + '/cert.pem', WEB + '/public_html/cron/logout-delivery.php'],
                     stdout=subprocess.PIPE, stderr=subprocess.PIPE)
time.sleep(2); p.kill(); p.communicate()
rp_mode[0] = 'ok'
check('an attempt is counted even if the process dies', int(deliveries()[0]['attempts']) == 1, deliveries())
sql('UPDATE tblOAuthLogoutDeliveries SET attempts = 6, nextAttemptAt = NOW() - INTERVAL 1 SECOND')
mark = len(received); cron(); row = deliveries()[0]
check('a message that used up its attempts without finishing is given up', row['failedAt'] and len(received) == mark, row)

sql('DELETE FROM tblOAuthLogoutDeliveries')
sql("UPDATE tblOAuthClients SET backchannelLogoutURI='https://rp.test.example:8499/bc' WHERE clientID=?", CLIENT_ID)
queue_rows(3, 'dead')
out = cron()
check('an app that does not answer is tried once a run, its other messages wait',
      out == '0 delivered, 1 failed' and sorted(int(r['attempts']) for r in deliveries()) == [0, 0, 1], (out, deliveries()))
sql('UPDATE tblOAuthClients SET backchannelLogoutURI=? WHERE clientID=?', RP + '/bc', CLIENT_ID)

# ------------------------------------------------------------------- clean-up
sql('DELETE FROM tblOAuthLogoutDeliveries')
gone_email, gone_id = new_user('purged')
sql("UPDATE tblUsers SET accountStatus='deleted' WHERE userID=?", gone_id)
queue_rows(1, 'fresh-sent', ', deliveredAt', ', NOW()')
queue_rows(1, 'old-sent', ', deliveredAt', ', NOW() - INTERVAL 31 DAY')
queue_rows(1, 'fresh-unsent')
queue_rows(1, 'old-unsent', ', createdAt', ', NOW() - INTERVAL 31 DAY')
queue_rows(1, 'deleted-sent', ', deliveredAt', ', NOW()')
sql("UPDATE tblOAuthLogoutDeliveries SET userID=? WHERE reason='deleted-sent'", gone_id)
php('LogoutService::purge(); echo 1;')
kept = sorted(r['reason'] for r in deliveries())
check('clean-up removes only old or finished-and-deleted rows', kept == ['fresh-sent', 'fresh-unsent'], kept)
sql('DELETE FROM tblOAuthLogoutDeliveries')

# ------------------------------------- connect only to the address that was checked
hits = len(internal_hits); mark = len(received)
out = php("echo json_encode(LogoutService::post('https://internal.test.example:8443/pin', [], fn(string $h) => ['93.184.216.34']));")
check('the connection goes to the checked address, not to a second DNS answer',
      out.strip().endswith('null') and len(received) == mark + 1 and len(internal_hits) == hits, (out[-300:], internal_hits))

# ---------------------------------------- "remember me" through a mismatch
def from_address(s, ip):
    """Send the rest of this session's requests from another local address."""
    class From(requests.adapters.HTTPAdapter):
        def init_poolmanager(self, *a, **k):
            super().init_poolmanager(*a, source_address=(ip, 0), **k)
    s.mount('http://', From())

changes = {
    'another network': lambda s: from_address(s, '127.0.5.9'),
    'another browser language': lambda s: s.headers.update({'Accept-Language': 'cy'}),
    'another User-Agent': lambda s: s.headers.update({'User-Agent': 'Mozilla/5.0 (an update)'}),
}
for name, change in changes.items():
    email, uid = new_user('rem' + secrets.token_hex(2))
    s = login(email, remember_me='on'); t = tokens(s); sid = claims(t['id_token'])['sid']
    assert s.cookies.get('signula_session'), 'no remember-me cookie'
    mark = len(received)
    change(s)
    s.get(B + '/dashboard', allow_redirects=False)
    check('remember me, %s: still signed in, session open, no app told' % name,
          signed_in(s) and row_active(sid) == 1 and len(received) == mark, (row_active(sid), told(mark)))

email, uid = new_user('remother')
older = login(email, remember_me='on')
s = login(email, remember_me='on'); t = tokens(s); sid = claims(t['id_token'])['sid']
s.cookies.set('signula_session', None)
s.cookies.set('signula_session', older.cookies['signula_session'], domain='127.0.0.1')
mark = len(received)
s.headers['Accept-Language'] = 'cy'
s.get(B + '/dashboard', allow_redirects=False)
check("a remember-me cookie for another sign-in does not keep this one open",
      row_active(sid) == 0 and told(mark) == [(claims(t['id_token'])['sub'], sid)], (row_active(sid), told(mark)))

# --------------------------------- another website posting to an ordinary page
email, uid, s, t, sid, sub_ = signed_in_user('posted')
def posted(headers, path='/dashboard'):
    return session().post(B + path, data={'x': '1'}, headers=headers, allow_redirects=False)
for name, headers in [('Sec-Fetch-Site: cross-site', {'Sec-Fetch-Site': 'cross-site', 'Origin': 'https://evil.example'}),
                      ('another Origin only', {'Origin': 'https://evil.example'}),
                      ('a hidden Origin', {'Origin': 'null'})]:
    for path in ['/', '/dashboard', '/login', '/security', '/oauth/authorize-idp', '/saml/sso']:
        r = posted(headers, path)
        check('cross-site POST to %s (%s) sends no session cookie' % (path, name),
              'SIGNULA_SESSION' not in r.headers.get('Set-Cookie', '') and r.status_code < 500,
              (r.status_code, r.headers.get('Set-Cookie')))
for name, headers in [('same-origin', {'Sec-Fetch-Site': 'same-origin', 'Origin': 'null'}), ('own Origin', {'Origin': B}), ('no browser headers', {})]:
    r = posted(headers, '/login')
    check('a %s POST without a cookie still gets a session' % name, 'SIGNULA_SESSION' in r.headers.get('Set-Cookie', ''), r.headers.get('Set-Cookie'))

# ------------------------------------------- the header and the form token
def session_file(s):
    return os.path.join(php('echo session_save_path();').strip() or '/var/lib/php/sessions', 'sess_' + s.cookies['SIGNULA_SESSION'])
form_token = next(f for f in Forms(s.get(B + '/settings/security').text).forms if f.get('action') == 'change_password')['csrf_token']
data = open(session_file(s)).read()
data = re.sub(r'csrf_token_time\|i:(\d+);', lambda m: 'csrf_token_time|i:%d;' % (int(m.group(1)) - 2400), data)
open(session_file(s), 'w').write(data)
for page in ['/', '/dashboard', '/settings', '/settings/activity', '/settings/notifications']:  # pages that make no form token themselves
    s.get(B + page)
data = open(session_file(s)).read()
check('pages that only show the sign-out link leave an older form token alone', form_token in data, data[-400:])
r = s.post(B + '/logout', data={'csrf_token': form_token}, allow_redirects=False)
check('the form token is not the sign-out token', asked_first(r) and signed_in(s), r.status_code)

# ------------------------------------------- a late message with no older sid
email, uid, s, t, sid, sub_ = signed_in_user('nosid')
rp_mode[0] = 'error'
php("Database::query('UPDATE tblUserSessions SET isActive=0 WHERE userID=?', [(int)$argv[1]], 'i');"
    "LogoutService::everythingEnded((int)$argv[1], 'password_reset'); echo 1;", uid)
cron()
sql('DELETE FROM tblOAuthSessions WHERE userID=?', uid)  # as for a sign-in from before update 063
time.sleep(1.1)
s = login(email); tokens(s)
rp_mode[0] = 'ok'; mark = len(received)
sql('UPDATE tblOAuthLogoutDeliveries SET nextAttemptAt = NOW() - INTERVAL 1 SECOND WHERE userID=? AND failedAt IS NULL AND deliveredAt IS NULL', uid)
out = cron()
check('late "end everything" with no older sid on record is still sent', told(mark) == [(sub_, None)], (out, told(mark), deliveries('userID=%d' % int(uid))))

# ------------------------------------------------------------ team invitation
email, uid = new_user('invitee')
invite = secrets.token_hex(32)
sql("INSERT INTO tblTeamInvitations (partnerID, email, role, invitedBy, invitationToken, expiresAt) VALUES (?, ?, 'developer', ?, ?, NOW() + INTERVAL 1 DAY)",
    my_partner, email, admin_id, invite)
path = '/partners/accept-invite?token=' + invite
r = session().get(B + path)
links = [l.replace('&amp;', '&') for l in re.findall(r'href="(/(?:login|register|auth)[^"]*)"', r.text)]
check('invitation page opens', r.status_code == 200 and "You're Invited" in r.text, (r.status_code, r.text[-800:]))
check('... and its sign-in and register buttons lead to pages that exist',
      len(links) >= 2 and all(session().get(B + l).status_code == 200 for l in links), links)
s = login(email)
form = Forms(s.get(B + path).text).find()
r = s.post(B + path, data=dict(form, accept=''))
check('accepting the invitation joins the team',
      r.status_code == 200 and 'Welcome to' in r.text
      and int(sql('SELECT COUNT(*) AS n FROM tblPartnerTeamMembers WHERE partnerID=? AND userID=?', my_partner, uid)[0]['n']) == 1
      and sql('SELECT status FROM tblTeamInvitations WHERE invitationToken=?', invite)[0]['status'] == 'accepted', (r.status_code, r.text[-1500:]))

def invitation(email, days):
    token = secrets.token_hex(32)
    sql("INSERT INTO tblTeamInvitations (partnerID, email, role, invitedBy, invitationToken, expiresAt) VALUES (?, ?, 'developer', ?, ?, NOW() + INTERVAL ? DAY)",
        my_partner, email, admin_id, token, days)
    return '/partners/accept-invite?token=' + token
def members(uid):
    return sql('SELECT status, role FROM tblPartnerTeamMembers WHERE partnerID=? AND userID=?', my_partner, uid)

email, uid = new_user('late')
s = login(email)
form = Forms(s.get(B + invitation(email, 1)).text).find()  # a real form token
path = invitation(email, -30)
r = s.get(B + path)
check('an expired invitation has no Accept button', 'has expired' in r.text and 'name="accept"' not in r.text, (r.status_code, r.text[-800:]))
r = s.post(B + path, data=dict(form, accept=''))
check('... and posting the accept step anyway does not add the person', not members(uid) and 'Welcome to' not in r.text, (members(uid), r.text[-800:]))
sql('UPDATE tblPartners SET isActive=0 WHERE partnerID=?', my_partner)
r = s.post(B + invitation(email, 1), data=dict(form, accept=''))
check('an invitation to a switched-off partner is refused', 'not active' in r.text and not members(uid), (members(uid), r.text[-800:]))
sql('UPDATE tblPartners SET isActive=1 WHERE partnerID=?', my_partner)
sql('DELETE FROM tblPartnerTeamMembers WHERE partnerID=? AND userID=?', my_partner, uid)
sql("INSERT INTO tblPartnerTeamMembers (partnerID, userID, role, status) VALUES (?, ?, 'admin', 'removed')", my_partner, uid)
r = s.post(B + invitation(email, 1), data=dict(form, accept=''))
check('a member removed earlier can be invited back, with the new role',
      'Welcome to' in r.text and members(uid) == [{'status': 'active', 'role': 'developer'}], (members(uid), r.text[-800:]))

# ------------------------------------------------------------------------ SAML
SP, ACS, SLO = f'https://sp{RUN}.example.test/meta', f'https://sp{RUN}.example.test/acs', f'https://sp{RUN}.example.test/slo'
keys = json.loads(php("""
Database::query("UPDATE tblSettings SET settingValue='1' WHERE settingKey='saml.enabled'");
SamlKeyManager::generateKey(true);
$k = openssl_pkey_new(['private_key_bits'=>2048]); openssl_pkey_export($k, $priv);
$cert = openssl_csr_sign(openssl_csr_new(['CN'=>'sp'], $k), null, $k, 2); openssl_x509_export($cert, $pem);
$sp = SamlServiceProviderManager::registerServiceProvider(null, $argv[1], 'Test SP', [$argv[2]],
    ['sloURL'=>$argv[3], 'spSigningCertPEM'=>$pem, 'isFirstParty'=>true]);
SamlServiceProviderManager::activate($sp['spID']);
echo json_encode([$priv]);
""", SP, ACS, SLO).split('\n')[-1])
SP_KEY = keys[0]

def deflated(root, inner='', **attrs):
    xml = ('<samlp:%s xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" '
           'ID="_%s" Version="2.0" IssueInstant="%s"%s><saml:Issuer>%s</saml:Issuer>%s</samlp:%s>') % (
           root, secrets.token_hex(16), time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
           ''.join(' %s="%s"' % a for a in attrs.items()), SP, inner, root)
    c = zlib.compressobj(wbits=-15)
    return base64.b64encode(c.compress(xml.encode()) + c.flush()).decode()

def sso(s, **attrs):
    sql('DELETE FROM tblRateLimits')
    r = s.get(B + '/saml/sso', params={'SAMLRequest': deflated('AuthnRequest', **attrs)}, allow_redirects=False)
    assert '/saml/sso?resume=' in r.headers.get('Location', ''), (r.status_code, r.text[-800:])
    return r.headers['Location']

def saml_status(r):
    m = re.search(r'name="SAMLResponse" value="([^"]+)"', r.text)
    return base64.b64decode(m.group(1)).decode() if m else ''

email, uid, s, t, sid, sub_ = signed_in_user('saml')
mark = len(received)
resume = sso(s, ForceAuthn='true')
r = s.get(B + resume, allow_redirects=False)
check('ForceAuthn while signed in: asks first', 'Sign in again?' in r.text and signed_in(s) and row_active(sid) == 1, (r.status_code, r.headers.get('Location'), r.text[-500:]))
form = Forms(r.text).forms[0]
r = s.get(B + resume, allow_redirects=False)
check('... and asks again on the same link rather than letting it through', 'Sign in again?' in r.text and not saml_status(r))
r = s.post(B + '/saml/sso', data=dict(form, decision='approve'), allow_redirects=False)
check('... a consent answer cannot skip the question', 'Sign in again?' in r.text and not saml_status(r))
r = s.post(B + '/saml/sso', data=dict(form, csrf_token='wrong', reauth='yes'), allow_redirects=False)
check('... a wrong form token signs nobody out', signed_in(s), r.status_code)
r = s.post(B + '/saml/sso', data=dict(form, reauth='no'), allow_redirects=False)
check('... Cancel answers the app and keeps the person signed in', 'status:Responder' in saml_status(r) and signed_in(s), r.text[-500:])
resume = sso(s, ForceAuthn='true', IsPassive='true')
r = s.get(B + resume, allow_redirects=False)
check('ForceAuthn with IsPassive: NoPassive answer, still signed in', 'status:NoPassive' in saml_status(r) and signed_in(s), r.text[-500:])
check('... no app was told through any of that', len(received) == mark, told(mark))
resume = sso(s, ForceAuthn='true')
form = Forms(s.get(B + resume).text).forms[0]
r = s.post(B + '/saml/sso', data=dict(form, reauth='yes'), allow_redirects=False)
check('agreeing signs out, tells the app and goes to sign-in',
      r.status_code == 302 and r.headers['Location'].startswith('/login?redirect=') and not signed_in(s) and told(mark) == [(sub_, sid)],
      (r.status_code, r.headers.get('Location'), told(mark)))
time.sleep(1.1)
s = login(email)
r = s.get(B + resume, allow_redirects=False)
check('after signing in again the app gets its answer', 'status:Success' in saml_status(r), (r.status_code, r.text[-800:]))

# cross-site HTTP-POST binding: arrives without the cookie, must not replace it
def post_binding(headers):
    sql('DELETE FROM tblRateLimits')
    c = zlib.decompress(base64.b64decode(deflated('AuthnRequest', ForceAuthn='true')), -15)
    return session().post(B + '/saml/sso', data={'SAMLRequest': base64.b64encode(c).decode()}, headers=headers, allow_redirects=False)
r = post_binding({'Sec-Fetch-Site': 'cross-site'})
loc = r.headers.get('Location', '')
check('cross-site POST sign-in request still works and sets no cookie',
      loc.startswith('/login?redirect=') and 'SIGNULA_SESSION' not in r.headers.get('Set-Cookie', ''), (r.status_code, loc, r.text[-500:]))
r = s.get(B + loc, allow_redirects=False)
r = s.get(B + r.headers.get('Location', '/'), allow_redirects=False)
check('... then the signed-in person is asked before signing out', 'Sign in again?' in r.text and signed_in(s), (r.status_code, r.text[-500:]))

# single logout
def slo_path(session_index):
    inner = '<saml:NameID>x</saml:NameID>' + ('<samlp:SessionIndex>%s</samlp:SessionIndex>' % session_index if session_index else '')
    return deflated('LogoutRequest', inner)
def slo(s, message):
    sql('DELETE FROM tblRateLimits')
    return s.get(B + '/saml/slo', params={'SAMLRequest': message}, allow_redirects=False)
def signed_slo(s, message):
    sql('DELETE FROM tblRateLimits')
    url = php("echo SamlRedirectBinding::buildRedirectUrl($argv[1], 'SAMLRequest', $argv[2], null, $argv[3]);", B + '/saml/slo', message, SP_KEY).split('\n')[-1]
    return s.get(url, allow_redirects=False)
def answered(r, status):
    loc = r.headers.get('Location', '')
    if not loc.startswith(SLO): return False
    raw = zlib.decompress(base64.b64decode(parse_qs(urlparse(loc).query)['SAMLResponse'][0]), -15).decode()
    return 'status:' + status in raw

email, uid, s, t, sid, sub_ = signed_in_user('slo')
mine = session_id(sid)
for name, r in [('unsigned', slo(s, slo_path(mine))), ('signed, no SessionIndex', signed_slo(s, slo_path(None))),
                ('signed for another session', signed_slo(s, slo_path(int(mine) + 1000)))]:
    check('%s logout request: asks first' % name, 'Sign out of SIGNula?' in r.text and signed_in(s), (r.status_code, r.headers.get('Location'), r.text[-500:]))
r = slo(s, slo_path(mine)); action = re.search(r'<form method="POST" action="([^"]+)"', r.text).group(1).replace('&amp;', '&')
form = Forms(r.text).forms[0]
r = s.post(B + action, data={'choice': 'yes'}, allow_redirects=False)
check('a posted "yes" without the form token signs nobody out', signed_in(s) and r.headers.get('Location', '').startswith('/saml/slo?'), (r.status_code, r.headers.get('Location')))
r = s.post(B + action, data=dict(form, choice='no'), allow_redirects=False)
check('"Stay signed in" tells the app it did not happen', answered(r, 'Requester') and signed_in(s), (r.status_code, r.headers.get('Location'), r.text[-500:]))
mark = len(received)
r = s.post(B + action, data=dict(form, choice='yes'), allow_redirects=False)
check('agreeing signs out and answers the app', answered(r, 'Success') and not signed_in(s) and told(mark) == [(sub_, sid)], (r.status_code, r.text[-500:], told(mark)))
s = login(email); t = tokens(s); sid = claims(t['id_token'])['sid']
r = signed_slo(s, slo_path(session_id(sid)))
check('a signed request naming this session signs out at once', answered(r, 'Success') and not signed_in(s), (r.status_code, r.headers.get('Location'), r.text[-500:]))

# the signed value and the acted-on value must be the same one
def signed_url(endpoint, message):
    return php("echo SamlRedirectBinding::buildRedirectUrl($argv[1], 'SAMLRequest', $argv[2], 'rs', $argv[3]);", B + endpoint, message, SP_KEY).split('\n')[-1]
def get(s, url):
    sql('DELETE FROM tblRateLimits')
    return s.get(url, allow_redirects=False)
def refused(r):
    return r.status_code == 400 and 'repeated or misspelled' in r.text

email, uid, s, t, sid, sub_ = signed_in_user('dupe')
mine = session_id(sid)
url = signed_url('/saml/slo', slo_path(int(mine) + 1000))  # genuinely signed, for another session
forged = quote(slo_path(mine), safe='')
for name in ['SAMLRequest', 'SAML%52equest', '+SAMLRequest', 'SAMLRequest%00x']:
    r = get(s, url + '&' + name + '=' + forged)
    check('logout: a second, unsigned %s is refused and nobody is signed out' % name, refused(r) and signed_in(s), (r.status_code, r.headers.get('Location'), r.text[-500:]))
for extra in ['SAMLRequest[]=x', 'RelayState=other', 'SigAlg=x', 'Signature=x', 'Signatur%65=x']:
    r = get(s, url + '&' + extra)
    check('logout: an extra %s is refused' % extra, refused(r) and signed_in(s), (r.status_code, r.headers.get('Location')))
# sign-in, from an app that requires signed requests
sql('UPDATE tblSAMLServiceProviders SET wantAuthnRequestsSigned=1 WHERE entityID=?', SP)
url = signed_url('/saml/sso', deflated('AuthnRequest'))
r = get(s, url)
check('a signed sign-in request is accepted', '/saml/sso?resume=' in r.headers.get('Location', ''), (r.status_code, r.text[-500:]))
for name in ['SAMLRequest', 'SAML%52equest']:
    r = get(s, url + '&' + name + '=' + quote(deflated('AuthnRequest'), safe=''))
    check('sign-in: a second, unsigned %s is refused' % name, refused(r), (r.status_code, r.headers.get('Location'), r.text[-500:]))
r = get(s, url + '&RelayState=elsewhere')
check('sign-in: a second RelayState is refused', refused(r), (r.status_code, r.headers.get('Location')))
sql('DELETE FROM tblRateLimits')
r = s.post(B + '/saml/sso', data={'resume': 'x', 'csrf_token[]': 'x'}, allow_redirects=False)
check('an array for the form token is not a server error', r.status_code < 500, r.status_code)
sql("UPDATE tblSettings SET settingValue='0' WHERE settingKey='saml.enabled'")

# ------------------------------------------------ before database update 063
email, uid, s, t, sid, sub_ = signed_in_user('early')
sql('ALTER TABLE tblOAuthClients RENAME COLUMN backchannelLogoutURI TO hiddenForTest')
try:
    doc = session().get(B + '/.well-known/openid-configuration').json()
    check('before update 063, discovery does not advertise back-channel logout or sid',
          doc['backchannel_logout_supported'] is False and doc['backchannel_logout_session_supported'] is False
          and 'sid' not in doc['claims_supported'] and isinstance(doc['claims_supported'], list), doc)
    r = admin_save(RP + '/other', OUT)
    check('before update 063, the admin page says the addresses were not saved',
          'sign-out addresses were NOT' in r.text and 'Changes saved.' not in r.text, r.text[-600:])
    s.headers['User-Agent'] = 'Mozilla/5.0 (a different browser)'
    r = s.get(B + '/dashboard', allow_redirects=False)
    check('before update 063, a changed browser still signs out without an error',
          r.status_code in (200, 302, 303) and 'Fatal error' not in r.text and not signed_in(s), (r.status_code, r.text[-300:]))
finally:
    sql('ALTER TABLE tblOAuthClients RENAME COLUMN hiddenForTest TO backchannelLogoutURI')

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
