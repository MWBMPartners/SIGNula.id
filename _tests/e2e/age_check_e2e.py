#!/usr/bin/env python3
"""
The age rule (#170): the pages, the API, social sign-up and a parent's approval
over real HTTP, against a real database, with a stand-in for Google. Also what is
different for under-18s: what apps are told, other companies' apps, pictures,
analytics and joining organisations.

Needs, all on a throwaway machine:
  * a database holding every migration, reachable through the DB_* environment
    variables, and ENCRYPTION_KEY;
  * permission to listen on 127.0.0.1:443, with
    127.0.0.1 oauth2.googleapis.com www.googleapis.com  in /etc/hosts;
  * openssl, mysqldump (or MYSQLDUMP=path) and Python "requests".
It starts the servers it needs and stops them. It changes settings and empties
rate limits. Never run it on a live copy.
"""
import base64, datetime, hashlib, json, os, re, secrets, shutil, ssl, subprocess, sys, tempfile, threading, time, zlib
from xml.etree import ElementTree
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlparse
import requests

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
BASE = 'http://127.0.0.1:8299'
RUN = secrets.token_hex(3)
PASSWORD = 'Correct-Horse-Battery-9!'
for name in ('http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'):
    os.environ.pop(name, None)

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:600])

# ------------------------------------------------------------------- servers
work = tempfile.mkdtemp(prefix='signula_age_e2e_')
sessions = os.path.join(work, 'sessions'); os.mkdir(sessions)
CERT, KEY = os.path.join(work, 'cert.pem'), os.path.join(work, 'key.pem')
subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-keyout', KEY, '-out', CERT,
                '-subj', '/CN=oauth2.googleapis.com', '-addext',
                'subjectAltName=DNS:oauth2.googleapis.com,DNS:www.googleapis.com'], check=True, capture_output=True)

# The stand-in for Google: the "code" the browser brings back names the person
class Google(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def reply(self, data):
        body = json.dumps(data).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    def do_POST(self):
        sent = parse_qs(self.rfile.read(int(self.headers.get('Content-Length', 0))).decode())
        self.reply({'access_token': sent['code'][0], 'token_type': 'Bearer', 'expires_in': 3600})
    def do_GET(self):
        who = self.headers['Authorization'].split()[-1]
        self.reply({'id': 'g-' + who, 'email': who + '@social.example', 'verified_email': True,
                    'name': 'Social ' + who, 'given_name': 'Social', 'family_name': who})

google = ThreadingHTTPServer(('127.0.0.1', 443), Google)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(CERT, KEY)
google.socket = context.wrap_socket(google.socket, server_side=True)
google.handle_error = lambda *a: None
threading.Thread(target=google.serve_forever, daemon=True).start()

router = os.path.join(work, 'router.php')
with open(router, 'w') as f:
    f.write(r"""<?php
// Stands in for SIGNula's clean-URL rules
$root = %s;
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (is_dir($root . $path) && is_file($root . $path . '/index.php')) { require $root . $path . '/index.php'; return true; }
if (str_starts_with($path, '/api/')) { $_SERVER['SCRIPT_NAME'] = '/api/v1/index.php'; require $root . '/api/v1/index.php'; return true; }
if (is_file($root . $path . '.php')) { require $root . $path . '.php'; return true; }
return false;
""" % json.dumps(WEB + '/public_html'))
server_log = os.path.join(work, 'server.log')
ERRORS = os.path.join(work, 'php-errors.log')
server = subprocess.Popen(
    ['php', '-d', 'curl.cainfo=' + CERT, '-d', 'sendmail_path=/bin/true', '-d', 'display_errors=0', '-d', 'log_errors=1',
     '-d', 'error_log=' + ERRORS, '-d', 'session.save_path=' + sessions, '-S', '127.0.0.1:8299',
     '-t', WEB + '/public_html', router],
    stdout=open(server_log, 'w'), stderr=subprocess.STDOUT)

# ------------------------------------------------------------------- helpers
def php(code, *args):
    boot = ("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='cli';"
            "require %s;" % json.dumps(WEB + '/_config/config.php'))
    r = subprocess.run(['php', '-d', 'display_errors=1', '-d', 'sendmail_path=/bin/true', '-r',
                        boot + 'try{' + code + '}catch(Throwable $e){echo "EXCEPTION ", $e; exit(1);}', '--', *map(str, args)],
                       capture_output=True, text=True)
    if r.returncode != 0: raise RuntimeError(r.stdout[-1500:] + r.stderr[-800:])
    return r.stdout.strip().split('\n')[-1]

def setting(key, value):
    php("Database::query('INSERT INTO tblSettings (settingCategory, settingKey, settingValue) VALUES (?, ?, ?) "
        "ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)', [strtok($argv[1], '.'), $argv[1], $argv[2]], 'sss'); echo 'ok';", key, value)

def rows(sql, *args):
    return json.loads(php("echo json_encode(Database::fetchAll($argv[1], array_slice($argv, 2), "
                          "str_repeat('s', $argc - 2)));", sql, *args))

def counts():
    """Rows in every table, apart from the ones that only count requests"""
    tables = [r['t'] for r in rows("SELECT TABLE_NAME AS t FROM information_schema.TABLES "
                                   "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")]
    # Every request without a browscap file logs a warning (older than this work)
    where = {'tblErrorLog': " WHERE errorMessage NOT LIKE 'get_browser()%'"}
    return {t: int(rows('SELECT COUNT(*) AS n FROM `%s`%s' % (t, where.get(t, '')))[0]['n'])
            for t in tables if 'RateLimit' not in t}

def reset_limits():
    php("Database::query('DELETE FROM tblRateLimits'); echo 'ok';")

class Forms(HTMLParser):
    def __init__(self, text):
        super().__init__(); self.forms = []; self.cur = None; self.feed(text)
    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form': self.cur = {}; self.forms.append(self.cur)
        elif self.cur is not None and tag == 'input' and a.get('name'):
            if a.get('type') not in ('checkbox', 'radio') or 'checked' in a:
                self.cur[a['name']] = a.get('value', '')

def browser():
    s = requests.Session(); s.trust_env = False
    s.headers['User-Agent'] = 'Mozilla/5.0 (X11; Linux x86_64) age-e2e'
    return s

def get(s, path):
    return s.get(BASE + path, allow_redirects=False)

def post(s, path, data):
    return s.post(BASE + path, data=data, allow_redirects=False)

today = datetime.date.today()
def born(years):
    """A date of birth for somebody who turned `years` some months ago; no seeded data has these days"""
    d = today - datetime.timedelta(days=200)
    return '%04d-%02d-%02d' % (d.year - years, d.month, min(d.day, 28))

def age_check(s, birth, country=None, query=''):
    """Fill in both steps: (the confirmation page, the reply to "yes")"""
    path = '/age-check' + query
    form = Forms(get(s, path).text).forms[0]
    first = post(s, path, dict(form, birth_date=birth))
    confirm = Forms(first.text).forms[0]
    data = dict(confirm, answer='yes')
    if country is not None:
        data['country'] = country
    return first, post(s, path, data)

def register(s, name, query='', form=None):
    reset_limits()
    if form is None:
        page = get(s, '/register' + query)
        assert page.status_code == 200, (page.status_code, page.headers)
        form = next(f for f in Forms(page.text).forms if 'password' in f)
    time.sleep(3.5)  # the sign-up form refuses instant posts
    form.update(email=name + '@form.example', username=name, password=PASSWORD, confirm_password=PASSWORD, agree_terms='on')
    return post(s, '/register' + query, form)

def user(email):
    found = rows('SELECT ageStatus, childUntil, parentUntil, dateOfBirth FROM tblUsers WHERE email = ?', email)
    return found[0] if found else None

def social(s, who, query='', follow=True):
    """Start at Google from a sign-in or sign-up page and come back: the callback's reply"""
    reset_limits()
    start = get(s, '/oauth/authorize?provider=google&purpose=signin' + query)
    assert start.headers.get('Location', '').startswith('https://accounts.google.com/'), (start.status_code, start.text[-500:])
    state = parse_qs(urlparse(start.headers['Location']).query)['state'][0]
    return get(s, '/oauth/callback?' + urlencode({'code': who, 'state': state}))

def signed_in(s):
    return get(s, '/register').status_code == 302 and '/age-check' not in get(s, '/register').headers['Location']

def stored_text():
    """Everything written anywhere: the whole database, the sessions and the logs"""
    env = dict(os.environ, MYSQL_PWD=os.environ.get('DB_PASS', ''))
    dump = subprocess.run([os.environ.get('MYSQLDUMP', 'mysqldump'), '--no-tablespaces', '--skip-extended-insert',
                           '-h', os.environ['DB_HOST'], '-P', os.environ.get('DB_PORT', '3306'),
                           '-u', os.environ['DB_USER'], os.environ['DB_NAME']],
                          env=env, capture_output=True, text=True, errors='replace', check=True).stdout
    text = [dump]
    for folder in (sessions, os.path.join(WEB, '_private', 'logs'), os.path.join(WEB, '_logs')):
        for base, _, names in os.walk(folder):
            for name in names:
                with open(os.path.join(base, name), errors='replace') as f:
                    text.append(f.read())
    for path in (server_log, ERRORS):
        if os.path.exists(path):
            with open(path, errors='replace') as f:
                text.append(f.read())
    return '\n'.join(text)

SETTINGS = {'compliance.age_gate.enabled': '1', 'captcha.enabled': '0', 'api.registration.enabled': '1', 'oidc.enabled': '1',
            'oauth.google.client_id': 'age-e2e', 'oauth.google.client_secret': 'age-e2e-secret',
            'oauth.google.redirect_uri': BASE + '/oauth/callback'}

try:
    time.sleep(1)
    for key, value in SETTINGS.items():
        setting(key, value)

    # ---------------------------------------------------------------- the form
    s = browser()
    r = get(s, '/register?redirect=%2Fdashboard')
    check('/register sends a new person to the age question first', r.headers.get('Location') == '/age-check?redirect=%2Fdashboard', r.headers)
    r = post(s, '/register', {'email': 'skip-%s@form.example' % RUN, 'username': 'skip' + RUN, 'password': PASSWORD})
    check('posting straight to /register is sent there too', r.headers.get('Location') == '/age-check' and user('skip-%s@form.example' % RUN) is None, r.headers)
    page = get(s, '/age-check')
    check('the question has nothing filled in and names no age',
          'name="birth_date"' in page.text and not re.search(r'name="birth_date"[^>]*value=', page.text)
          and not re.search(r'name="birth_date"[^>]*\b(min|max)=', page.text) and '13' not in re.sub(r'<head>.*?</head>|value="[^"]*"', '', page.text, flags=re.S)
          and page.headers.get('Cache-Control') == 'no-store')

    r = post(s, '/age-check', {'birth_date': born(30), 'csrf_token': 'wrong'})
    check('a forged post is not accepted', 'had expired' in r.text and 'You entered' not in r.text)
    form = Forms(page.text).forms[0]
    for bad in ('', 'yesterday', '2001-02-29', '2090-01-01'):
        r = post(s, '/age-check', dict(Forms(get(s, '/age-check').text).forms[0], birth_date=bad))
        check('not a real date: %r' % bad, 'real date of birth' in r.text)
    r = post(s, '/age-check', {'csrf_token': form['csrf_token'], 'birth_date[]': 'x'})
    check('a list instead of a date does no harm', r.status_code == 200 and 'real date of birth' in r.text, r.status_code)

    adult = born(31)
    first, r = age_check(s, adult)
    check('the date is shown back, and an adult is not asked the country',
          '%d %s %d' % (int(adult[8:]), datetime.date.fromisoformat(adult).strftime('%B'), int(adult[:4])) in first.text and 'name="country"' not in first.text)
    check('an adult goes on to the sign-up form', r.headers.get('Location') == '/register', r.headers)
    r = register(s, 'adult' + RUN)
    u = user('adult%s@form.example' % RUN)
    check('the adult account says adult', r.status_code == 200 and u == {'ageStatus': 'adult', 'childUntil': None, 'parentUntil': None, 'dateOfBirth': None}, u)
    r = get(s, '/register')
    check('one pass, one account', r.headers.get('Location') == '/age-check', r.headers)

    s = browser()
    teen = born(14)
    first, r = age_check(s, teen, 'GB')
    check('a 14 year old is asked the country, with nothing chosen',
          'name="country"' in first.text and '<option value="">' in first.text and 'selected' not in first.text
          and 'Somewhere else' in first.text and first.text.count('<option') == 55)
    check('in the UK they go on', r.headers.get('Location') == '/register', (r.status_code, r.headers))
    register(s, 'teen' + RUN)
    u = user('teen%s@form.example' % RUN)
    check('the child account keeps only the end of its protection',
          u == {'ageStatus': 'child', 'childUntil': '%d-12-31' % (int(teen[:4]) + 18), 'parentUntil': None, 'dateOfBirth': None}, u)

    s = browser()
    first, r = age_check(s, teen)
    check('no country chosen: asked again', r.status_code == 200 and 'choose where you live' in r.text)
    before = counts()
    first, r = age_check(s, teen, 'DE')
    check('in Germany a parent is needed: they are offered to ask one, or type a code',
          'name="parent_email"' in r.text and 'name="parent_code"' in r.text and not r.headers.get('Set-Cookie'), r.text[-900:])
    check('...and there is still no pass', get(s, '/register').headers.get('Location') == '/age-check')
    check('...and nothing was stored', counts() == before, {k: (before[k], v) for k, v in counts().items() if before.get(k) != v})

    # ------------------------------------------------------- too young: the form
    s = browser()
    get(s, '/age-check')
    before = counts()
    young = born(10)
    first, r = age_check(s, young)
    cookie = s.cookies.get('SIGNULA_AGE_WAIT', '')
    check('under 13 is refused without saying why', 'cannot create an account' in r.text and '13' not in re.sub(r'<head>.*?</head>|value="[^"]*"', '', r.text, flags=re.S), r.text[-500:])
    check('...with a cookie holding only when it runs out',
          re.fullmatch(r'\d+\.[0-9a-f]{64}', cookie) and abs(int(cookie.split('.')[0]) - time.time() - 86400) < 120, cookie)
    set_cookie = r.headers.get('Set-Cookie', '')
    check('...kept from scripts and other sites', 'HttpOnly' in set_cookie and 'SameSite=Lax' in set_cookie, set_cookie)
    check('...nothing stored, sent or logged in the database', counts() == before, {k: (before[k], v) for k, v in counts().items() if before.get(k) != v})
    check('...the question is not asked again', 'name="birth_date"' not in get(s, '/age-check').text)
    r = post(s, '/age-check', dict(form, birth_date=born(30)))
    check('...a second date is not listened to', 'cannot create an account' in r.text)
    check('...and /register sends them back', get(s, '/register').headers.get('Location') == '/age-check')
    check('...a changed cookie is not ours', browser().get(BASE + '/age-check', cookies={'SIGNULA_AGE_WAIT': '9999999999.' + 'a' * 64}).text.count('name="birth_date"') == 1)

    r = social(s, 'blocked' + RUN)
    check('...social sign-up is refused too', r.headers.get('Location') == '/age-check?provider=google' and user('blocked%s@social.example' % RUN) is None, r.headers)
    reset_limits()
    s.get(BASE + '/login')
    form_in = next(f for f in Forms(get(s, '/login').text).forms if 'password' in f)
    time.sleep(3.5)
    php("Database::query(\"UPDATE tblUsers SET accountStatus = 'active', emailVerified = 1 WHERE username = ?\", [$argv[1]], 's'); echo 'ok';", 'adult' + RUN)
    r = post(s, '/login', dict(form_in, identifier='adult%s@form.example' % RUN, password=PASSWORD))
    check('...but somebody with an account can still sign in from that browser', r.status_code == 302 and 'login' not in r.headers['Location'], (r.status_code, r.headers))

    # ------------------------------------------------------- too young: from an app
    client = json.loads(php(
        "$c = OAuthClientManager::registerClient(null, $argv[1], 'confidential', ['https://rp.example/cb'], ['openid']);"
        "echo json_encode($c);", 'Age app ' + RUN))
    client_id = client['clientIdentifier'] if 'clientIdentifier' in client else client['client_id']
    ask = '/oauth/authorize-idp?' + urlencode(dict(response_type='code', client_id=client_id, redirect_uri='https://rp.example/cb',
                                                   scope='openid', state='st-' + RUN,
                                                   code_challenge='a' * 43, code_challenge_method='S256'))
    a = browser()
    r = get(a, ask)
    login = r.headers.get('Location', '')
    check('an app sends its visitor to /login', login.startswith('/login?redirect='), (r.status_code, login))
    link = re.search(r'href="(/register\?redirect=[^"]*)"', get(a, login).text)
    check('...which offers to create an account and come back', link is not None)
    r = get(a, link.group(1))
    query = r.headers['Location'][len('/age-check'):]
    check('...through the age question', r.headers['Location'].startswith('/age-check?redirect='), r.headers)
    first, r = age_check(a, young, query=query)
    back = re.search(r'href="(https://rp\.example/cb[^"]*)"', r.text)
    params = parse_qs(urlparse(back.group(1).replace('&amp;', '&')).query) if back else {}
    check('"Back to the app" says access_denied and no more', params == {'error': ['access_denied'], 'state': ['st-' + RUN]}, params)
    forged = '?' + urlencode({'redirect': ask.replace('rp.example', 'evil.example')})
    r = get(a, '/age-check' + forged)
    check('a request the app never registered gets no way back', 'cannot create an account' in r.text and 'Back to the app' not in r.text)
    for other in ('//evil.example/x', 'https://evil.example/', '/dashboard'):
        r = get(a, '/age-check?' + urlencode({'redirect': other}))
        check('no "Back to the app" for %s' % other, 'Back to the app' not in r.text and 'evil.example' not in r.text)

    # ----------------------------------------------------------------- social
    for start, query in (('/register', ''), ('/login', '&redirect=%2Fsettings')):
        who = 'soc%s%s' % (start[1], RUN)
        email = who + '@social.example'
        s = browser()
        if start == '/login':
            page = get(s, '/login?redirect=%2Fsettings').text
            check('/login offers Google', 'provider=google' in page)
        before = counts()
        r = social(s, who, query)
        want = '/age-check?provider=google' + query
        check('new Google user from %s is asked first' % start, r.headers.get('Location') == want, (r.status_code, r.headers, r.text[-300:]))
        check('...with nothing about them stored', counts() == before and user(email) is None, {k: (before[k], v) for k, v in counts().items() if before.get(k) != v})
        check('...or kept in the session', not any(who in open(os.path.join(sessions, f)).read() for f in os.listdir(sessions)))
        _, r = age_check(s, born(15) if start == '/login' else born(40), 'GB' if start == '/login' else None, want[len('/age-check'):])
        check('...then starts again at Google', r.headers.get('Location') == '/oauth/authorize?provider=google&purpose=signin' + query, r.headers)
        r = social(s, who, query)
        u = user(email)
        status = 'child' if start == '/login' else 'adult'
        check('...and gets a %s account' % status, u is not None and u['ageStatus'] == status, (u, r.status_code, r.text[-300:]))
        check('...signed in', signed_in(s))
        r = social(browser(), who)
        check('...and signs in again with no question', r.status_code == 302 and '/age-check' not in r.headers.get('Location', '/age-check'), r.headers)

        s = browser()
        refused = 'kid%s%s' % (start[1], RUN)
        social(s, refused, query)
        before = counts()
        _, r = age_check(s, born(9), query='?provider=google' + query)
        check('a child from %s: refused, no row, e-mail or log entry' % start,
              'cannot create an account' in r.text and counts() == before and user(refused + '@social.example') is None,
              {k: (before[k], v) for k, v in counts().items() if before.get(k) != v})
        r = social(s, refused, query)
        check('...and trying Google again creates nothing', user(refused + '@social.example') is None and r.headers.get('Location', '').startswith('/age-check'))


    # ------------------------------------------------------- parents' approval
    def mail(to=None):
        found = rows('SELECT recipientEmail, subject, bodyText, bodyHTML FROM tblEmailQueue ORDER BY emailID')
        return [m for m in found if to is None or m['recipientEmail'] == to]

    def link_in(m):
        return re.search(r'token=([0-9a-f]{64})', m['bodyText']).group(1)

    def code_in(m):
        return re.search(r'^([A-Z2-9]{10})$', m['bodyText'], re.M).group(1)

    def step(s, page, name, value, query=''):
        """Fill in the form on an age-check page that holds the field `name`"""
        form = next(f for f in Forms(page.text).forms if name in f)
        return post(s, '/age-check' + query, dict(form, **{name: value}))

    def teenager(country='DE', query=''):
        s = browser()
        _, r = age_check(s, born(14), country, query)
        return s, r

    def parent_page(s, token):
        return s.get(BASE + '/parent-approval?token=' + token, allow_redirects=False)

    def press(s, token, action, **extra):
        page = parent_page(s, token)
        form = next(f for f in Forms(page.text).forms if f.get('action') == action)
        return post(s, '/parent-approval', dict(form, **extra))

    def account(email):
        return rows('SELECT userID, ageStatus, parentUntil, childUntil, deletionReason, deletionScheduledFor '
                    'FROM tblUsers WHERE email = ?', email)[0]

    reset_limits()
    php("Database::query('DELETE FROM tblEmailQueue'); echo 'ok';")
    children = []

    # --- by the sign-up form
    mum = 'mum%s@family.example' % RUN
    s, r = teenager()
    r = step(s, r, 'parent_email', mum)
    check('asking a parent: one message, the same words whatever the address',
          'If that address can be sent a message' in r.text and len(mail(mum)) == 1 and 'name="parent_code"' in r.text, r.text[-900:])
    check('...the browser key is kept from scripts', 'HttpOnly' in r.headers.get('Set-Cookie', ''), r.headers)
    token = link_in(mail(mum)[0])

    parent = browser()
    before = counts()
    r = parent_page(parent, token)
    head = parent.head(BASE + '/parent-approval?token=' + token, allow_redirects=False)
    parent_page(parent, token)
    check('opening the link (GET, HEAD, twice) changes nothing', counts() == before and head.status_code == 200,
          {k: (before[k], v) for k, v in counts().items() if before.get(k) != v})
    check('...no referrer, not stored, nothing from anywhere else',
          r.headers.get('Referrer-Policy') == 'no-referrer' and r.headers.get('Cache-Control') == 'no-store'
          and "default-src 'none'" in r.headers.get('Content-Security-Policy', '')
          and not re.search(r'(src|href)="(https?:)?//', r.text), r.headers)
    check('...says who, what is held, how long, the year of birth, and what approving means',
          all(t in r.text for t in ('Who this is', 'MWBM Partners', 'What approving means', 'What we hold, and for how long',
                                    'year the child was born', 'are deleted too', '/legal/data-request')))
    form = next(f for f in Forms(r.text).forms if f.get('action') == 'approve')
    r = post(parent, '/parent-approval', form)
    check('approving needs the box ticked', 'tick the box' in r.text and len(mail(mum)) == 1)
    r = post(parent, '/parent-approval', dict(form, agree='yes', csrf_token='x'))
    check('...and the form token', 'had expired' in r.text and len(mail(mum)) == 1)
    r = press(parent, token, 'approve', agree='yes')
    check('approved: the code goes to the parent', 'code to give to the child' in r.text and len(mail(mum)) == 2, r.text[-900:])
    first_code = code_in(mail(mum)[1])

    # the child closed the page: they answer their age again, then type the code
    s, r = teenager()
    r = step(s, r, 'parent_code', 'WRONGCODE2')
    check('a wrong code is refused', 'does not work' in r.text)
    r = step(s, r, 'parent_code', first_code.lower())
    check('the code leads to the sign-up form', r.headers.get('Location') == '/register', (r.status_code, r.headers, r.text[-600:]))
    check('...and nothing about the child is stored yet', user('pform%s@form.example' % RUN) is None)

    # that page is closed before signing up: the parent sends a new code
    r = press(parent, token, 'new_code')
    check('the parent can send a new code', 'new code' in r.text and len(mail(mum)) == 3, r.text[-600:])
    s2, r = teenager()
    check('...the used one is dead', 'does not work' in step(s2, r, 'parent_code', first_code).text)
    r = step(s2, r, 'parent_code', code_in(mail(mum)[2]))
    register(s2, 'pform' + RUN)
    children.append('pform' + RUN)
    a = account('pform%s@form.example' % RUN)
    check('the account is an approved child, with both dates and no deletion',
          a['ageStatus'] == 'child' and a['childUntil'] and a['parentUntil'] and a['deletionScheduledFor'] is None, a)
    check('the parent is told again, once the account exists',
          len(mail(mum)) == 4 and 'now been created' in mail(mum)[3]['bodyText'])
    newer = link_in(mail(mum)[3])
    check('...with a link that replaces the old one',
          newer != token and 'does not work now' in parent_page(parent, token).text
          and 'the child has an account' in parent_page(parent, newer).text)
    r = press(parent, newer, 'withdraw')
    check('the parent takes it back: the account is withdrawn', account('pform%s@form.example' % RUN)['ageStatus'] == 'withdrawn', r.text[-600:])
    r = press(parent, newer, 'undo')
    check('...and undoes that', account('pform%s@form.example' % RUN)['ageStatus'] == 'child', r.text[-600:])

    # lost link
    page = parent_page(parent, 'f' * 64)
    check('a wrong link offers to send links again', 'does not work now' in page.text and 'href="/parent-approval"' in page.text)
    form = Forms(get(parent, '/parent-approval').text).forms[0]
    r = post(parent, '/parent-approval', dict(form, parent_email='nobody%s@family.example' % RUN))
    r2 = post(parent, '/parent-approval', dict(form, parent_email=mum))
    check('lost link: the same words, and mail only where there is something',
          'If we hold an approval' in r.text and 'If we hold an approval' in r2.text and len(mail(mum)) == 7
          and not mail('nobody%s@family.example' % RUN), (len(mail(mum)), r2.text[-600:]))
    newest = link_in(mail(mum)[-1])
    r = press(parent, newest, 'block')
    check('"never e-mail me again": no more requests reach them', 'no more requests' in r.text, r.text[-600:])
    s, r = teenager()
    count = len(mail(mum))
    r = step(s, r, 'parent_email', mum)
    check('...though the child is told the same', 'If that address can be sent' in r.text and len(mail(mum)) == count)

    # --- by social sign-up
    dad = 'dad%s@family.example' % RUN
    who = 'psoc' + RUN
    s = browser()
    social(s, who)
    _, r = age_check(s, born(14), 'DE', '?provider=google')
    step(s, r, 'parent_email', dad, '?provider=google')
    token = link_in(mail(dad)[0])
    press(browser(), token, 'approve', agree='yes')
    s = browser()
    social(s, who)
    _, r = age_check(s, born(14), 'DE', '?provider=google')
    r = step(s, r, 'parent_code', code_in(mail(dad)[1]), '?provider=google')
    check('social: the code goes back to Google', r.headers.get('Location') == '/oauth/authorize?provider=google&purpose=signin', (r.headers, r.text[-600:]))
    social(s, who)
    children.append(who)
    a = account(who + '@social.example')
    check('social: an approved child, signed in, and the parent told',
          a['ageStatus'] == 'child' and a['parentUntil'] and signed_in(s) and len(mail(dad)) == 3, a)

    # --- no code without an age answer that needs a parent
    s = browser()
    social(s, 'under' + RUN)
    _, r = age_check(s, born(9), query='?provider=google')
    r = post(s, '/age-check?provider=google', {'step': 'code', 'parent_code': first_code})
    check('under 13 gets no code box, and a posted code is not looked at',
          r.status_code == 200 and 'name="parent_code"' not in r.text and 'does not work' not in r.text)
    r = post(browser(), '/age-check', {'step': 'ask', 'parent_email': 'x%s@family.example' % RUN})
    check('without an age answer nobody can be asked', not mail('x%s@family.example' % RUN) and 'name="parent_email"' not in r.text)

    # --- an existing account
    gran = 'gran%s@family.example' % RUN
    who = 'old' + RUN
    setting('compliance.age_gate.enabled', '0')
    register(browser(), who)
    setting('compliance.age_gate.enabled', '1')
    php("Database::query(\"UPDATE tblUsers SET accountStatus = 'active', emailVerified = 1 WHERE username = ?\", [$argv[1]], 's'); echo 'ok';", who)
    children.append(who)
    email = who + '@form.example'
    def sign_in(name):
        reset_limits()
        s = browser()
        form = next(f for f in Forms(get(s, '/login').text).forms if 'password' in f)
        time.sleep(3.5)
        post(s, '/login', dict(form, identifier=name + '@form.example', password=PASSWORD))
        return s
    s = sign_in(who)
    _, r = age_check(s, born(14), 'DE')
    a = account(email)
    due = datetime.date.fromisoformat(a['deletionScheduledFor'][:10])
    check('an existing account waits, with a deletion date 30 days off',
          a['ageStatus'] == 'waiting_parent' and a['deletionReason'] == 'age_rule' and 29 <= (due - today).days <= 30
          and '%d %s %d' % (due.day, due.strftime('%B'), due.year) in r.text and 'name="parent_email"' in r.text
          and 'name="parent_code"' not in r.text, (a, r.text[-900:]))
    r = step(s, r, 'parent_email', email)
    check('...its own address is not a parent', 'your own address' in r.text and not mail(email)[1:], r.text[-900:])
    r = get(s, '/settings/privacy')
    check('...it may still ask for deletion', r.status_code == 200 and 'name="action" value="request_deletion"' in r.text
          and 'Cancel Deletion' not in r.text, r.status_code)
    r = step(s, get(s, '/age-check'), 'parent_email', gran)
    token = link_in(mail(gran)[0])
    r = press(browser(), token, 'approve', agree='yes')
    a = account(email)
    check('approval opens it and cancels the deletion',
          a['ageStatus'] == 'child' and a['deletionScheduledFor'] is None and a['deletionReason'] is None, a)
    check('...and the child gets on', get(s, '/settings/privacy').status_code == 200 and get(s, '/age-check').status_code == 302)

    # --- what was written down
    logged = lambda: json.dumps(rows('SELECT requestURL, requestData, requestHeaders, errorMessage, errorTrace FROM tblErrorLog'))
    php("Database::query(\"UPDATE tblEmailTemplates SET isActive = 0 WHERE templateKey LIKE 'parent_approval_%'\"); echo 'ok';")
    s, r = teenager()
    failed_to = 'unsent%s@family.example' % RUN
    r = step(s, r, 'parent_email', failed_to)
    check('when the message cannot be queued the child is told', 'cannot send that' in r.text, r.text[-600:])
    reset_limits()
    form = Forms(get(parent, '/parent-approval').text).forms[0]
    post(parent, '/parent-approval', dict(form, parent_email=dad))
    token = link_in(mail(dad)[-1])
    press(browser(), token, 'withdraw')
    text = logged()
    check('the error log saw the failures', 'Template not found' in text)
    check('...but no parent address, link or code', failed_to not in text and dad not in text and token not in text
          and first_code not in text, text[:600])
    php("Database::query(\"UPDATE tblEmailTemplates SET isActive = 1 WHERE templateKey LIKE 'parent_approval_%'\"); echo 'ok';")
    parents = [m for m in mail() if m['recipientEmail'].endswith('@family.example')]
    check('no message to a parent holds anything about a child', len(parents) > 8 and not any(
        c.lower() in (m['subject'] + m['bodyText'] + (m['bodyHTML'] or '')).lower() for m in parents for c in children),
          len(parents))

    # -------------------------------------------------------------------- API
    body = {'email': 'api%s@form.example' % RUN, 'username': 'api' + RUN, 'password': PASSWORD}
    reset_limits()
    r = browser().post(BASE + '/api/v1/auth/register', json=body)
    check('the API will not register while the rule is on', r.status_code == 403 and user(body['email']) is None, (r.status_code, r.text[:300]))

    # ------------------------------------------- what was written down anywhere
    everything = stored_text()
    check('the search does see what is stored, sessions included',
          'adult%s@form.example' % RUN in everything and len(os.listdir(sessions)) > 0 and 'csrf_token' in everything)
    for birth in (adult, teen, young, born(15), born(40), born(9)):
        d = datetime.date.fromisoformat(birth)
        check('born %s: in no table, session or log' % birth,
              birth not in everything and '%d %s %d' % (d.day, d.strftime('%B'), d.year) not in everything)

    # ------------------------------------------- under-18s and other companies' apps
    setting('jwt.issuer', BASE); setting('oidc.issuer', BASE); setting('saml.enabled', '1')
    setting('url.base', BASE)
    CB = 'https://rp.example/cb'
    SURNAME = 'Zylvarado' + RUN
    FACE = 'https://lh3.googleusercontent.example/face-' + RUN
    SCOPES = ['openid', 'profile', 'email', 'offline_access']
    NAMES = ['email', 'name', 'given_name', 'family_name', 'preferred_username', 'picture']
    setup = json.loads(php("""
      try { KeyManager::getActiveKey(); } catch (RuntimeException $e) { KeyManager::generateKey(true); }
      try { SamlKeyManager::generateKey(true); } catch (Throwable $e) {}
      $out = [];
      foreach (['ours' => true, 'theirs' => false] as $who => $first) {
        $c = OAuthClientManager::registerClient(null, "U18 $who " . $argv[1], 'confidential', [$argv[2]],
            json_decode($argv[3]), ['isFirstParty' => $first]);
        $sp = SamlServiceProviderManager::registerServiceProvider(null, "https://$who{$argv[1]}.example/meta", "SP $who",
            ["https://$who{$argv[1]}.example/acs"], ['isFirstParty' => $first,
            'attributeMap' => array_combine(json_decode($argv[4]), json_decode($argv[4]))]);
        SamlServiceProviderManager::activate($sp['spID']);
        $out[$who] = [$c['clientIdentifier'], $c['clientSecret'], $c['clientID']];
      }
      foreach (['some' => ['mail' => 'email', 'first' => 'given_name'], 'none' => null] as $who => $map) {
        $sp = SamlServiceProviderManager::registerServiceProvider(null, "https://$who{$argv[1]}.example/meta", "SP $who",
            ["https://$who{$argv[1]}.example/acs"], ['attributeMap' => $map]);
        SamlServiceProviderManager::activate($sp['spID']);
      }
      echo json_encode($out);""", RUN, CB, json.dumps(SCOPES), json.dumps(NAMES)))

    def set_up(email_name, first_name):
        """Make a sign-up usable and give it what an older account may hold: a surname and a provider photo"""
        php("""$u = Database::fetchOne('SELECT userID FROM tblUsers WHERE username = ?', [$argv[1]], 's');
          Database::query("UPDATE tblUsers SET accountStatus='active', emailVerified=1, firstName=?, lastName=?,
              displayName=?, profilePicture=? WHERE userID=?", [$argv[2], $argv[3], $argv[2].' '.$argv[3], $argv[4], $u['userID']], 'ssssi');
          Database::query("INSERT INTO tblUserAvatars (userID, avatarType, avatarURL, isActive) VALUES (?, 'url', ?, TRUE)",
              [$u['userID'], $argv[4]], 'is');
          Database::query("INSERT INTO tblOAuthAccounts (userID, provider, providerUserID, email, profilePicture, isPrimary)
              VALUES (?, 'google', ?, ?, ?, TRUE)", [$u['userID'], 'p-'.$argv[1], $argv[1].'@form.example', $argv[4]], 'isss');
          echo 'ok';""", email_name, first_name, SURNAME, FACE)

    def sign_up(s, name, first_name):
        reset_limits()
        page = get(s, '/register')
        form = next(f for f in Forms(page.text).forms if 'password' in f)
        form.update(first_name=first_name, last_name=SURNAME)
        register(s, name, form=form)
        return page.text

    reset_limits()
    php("Database::query('DELETE FROM tblEmailQueue'); echo 'ok';")
    # an adult
    s = browser(); age_check(s, born(31))
    page = sign_up(s, 'u18a' + RUN, 'Grace')
    check('adult: asked for a last name, and it is kept',
          'name="last_name"' in page and rows('SELECT lastName FROM tblUsers WHERE username = ?', 'u18a' + RUN)[0]['lastName'] == SURNAME)
    # a child who needs no parent
    s = browser(); age_check(s, born(16), 'GB')
    page = sign_up(s, 'u18t' + RUN, 'Tess')
    row = rows('SELECT ageStatus, lastName, displayName FROM tblUsers WHERE username = ?', 'u18t' + RUN)[0]
    check('under-18: no last-name box', 'name="first_name"' in page and 'name="last_name"' not in page)
    check('...and a last name posted anyway is not kept',
          row == {'ageStatus': 'child', 'lastName': None, 'displayName': 'Tess'}, row)
    # a child a parent approved, without ticking the box
    pa = 'pa%s@family.example' % RUN
    s, r = teenager()
    step(s, r, 'parent_email', pa)
    ptoken = link_in(mail(pa)[0])
    page = parent_page(browser(), ptoken).text
    check('the approval page offers other companies\' apps, unticked',
          re.search(r'<input type="checkbox" name="other_apps" value="yes">', page) is not None
          and 'surname or photo' in page)
    press(browser(), ptoken, 'approve', agree='yes')
    s, r = teenager()
    step(s, r, 'parent_code', code_in(mail(pa)[1]))
    sign_up(s, 'u18p' + RUN, 'Pip')
    ptoken = link_in(mail(pa)[-1])
    otherApps = lambda: int(rows('SELECT a.otherApps FROM tblParentApprovals a JOIN tblUsers u ON u.userID = a.userID '
                                 'WHERE u.username = ?', 'u18p' + RUN)[0]['otherApps'])
    check('parent-approved child: other companies\' apps are off', otherApps() == 0)
    # ...and one whose parent ticked it
    pb = 'pb%s@family.example' % RUN
    s, r = teenager()
    step(s, r, 'parent_email', pb)
    press(browser(), link_in(mail(pb)[0]), 'approve', agree='yes', other_apps='yes')
    s, r = teenager()
    step(s, r, 'parent_code', code_in(mail(pb)[1]))
    sign_up(s, 'u18y' + RUN, 'Yaz')

    for name, first_name in (('u18a', 'Grace'), ('u18t', 'Tess'), ('u18p', 'Pip'), ('u18y', 'Yaz')):
        set_up(name + RUN, first_name)

    def authorize(s, app, **more):
        cid, secret, _ = setup[app]
        verifier = secrets.token_urlsafe(48)
        challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b'=').decode()
        reset_limits()
        r = s.get(BASE + '/oauth/authorize-idp', params=dict(response_type='code', client_id=cid, redirect_uri=CB,
                  scope=' '.join(SCOPES), state='st', code_challenge=challenge, code_challenge_method='S256', **more),
                  allow_redirects=False)
        if r.status_code == 200 and 'name="decision"' in r.text:
            form = dict(re.findall(r'<input type="hidden" name="([a-z_]+)" value="([^"]*)">', r.text))
            r = post(s, '/oauth/authorize-idp', dict(form, decision='approve'))
        code = parse_qs(urlparse(r.headers.get('Location', '')).query).get('code')
        return r, code and dict(grant_type='authorization_code', code=code[0], redirect_uri=CB, client_id=cid,
                                client_secret=secret, code_verifier=verifier)

    def token(data):
        reset_limits()
        return browser().post(BASE + '/oauth/token', data=data)

    def refresh(app, value):
        return token(dict(grant_type='refresh_token', refresh_token=value, client_id=setup[app][0], client_secret=setup[app][1]))

    def userinfo(access):
        reset_limits()
        return browser().get(BASE + '/oauth/userinfo', headers={'Authorization': 'Bearer ' + access})

    def claims(jwt):
        seg = jwt.split('.')[1]
        return json.loads(base64.urlsafe_b64decode(seg + '=' * (-len(seg) % 4)))

    def tokens(s, app):
        r, data = authorize(s, app)
        assert data, ('no code', app, r.status_code, r.headers, r.text[-700:])
        r = token(data)
        assert r.status_code == 200, r.text
        return r.json()

    def saml(s, app):
        entity = 'https://%s%s.example/meta' % (app, RUN)
        xml = ('<samlp:AuthnRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" '
               'xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_%s" Version="2.0" IssueInstant="%s">'
               '<saml:Issuer>%s</saml:Issuer></samlp:AuthnRequest>'
               % (secrets.token_hex(16), time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), entity))
        c = zlib.compressobj(wbits=-15)
        reset_limits()
        r = s.get(BASE + '/saml/sso', params={'SAMLRequest': base64.b64encode(c.compress(xml.encode()) + c.flush()).decode()},
                  allow_redirects=False)
        r = s.get(BASE + r.headers['Location'], allow_redirects=False)
        if 'name="decision"' in r.text:
            form = dict(re.findall(r'<input type="hidden" name="([a-z_]+)" value="([^"]*)">', r.text))
            r = post(s, '/saml/sso', dict(form, decision='approve'))
        m = re.search(r'name="SAMLResponse" value="([^"]+)"', r.text)
        assert m, ('no SAML answer', r.status_code, r.headers, r.text[-700:])
        out = base64.b64decode(m.group(1).replace('&#43;', '+').replace('&#x2B;', '+')).decode()
        sent.append(out)
        return 'status:Success' in out, out

    sent = []  # every SAML answer a service was really sent

    def attributes(xml):
        """The attributes in an answer a service was really sent, {name: value}"""
        ns = '{urn:oasis:names:tc:SAML:2.0:assertion}'
        return {a.get('Name'): a.findtext(ns + 'AttributeValue')
                for a in ElementTree.fromstring(xml.encode()).iter(ns + 'Attribute')}

    def saml_built(uid):
        """For an account the sign-in pages would stop first: what the builder itself would send"""
        return attributes(json.loads(php(
            "$sp = SamlServiceProviderManager::getByEntityID($argv[2]);"
            "$r = SamlResponseBuilder::buildSuccessResponse($sp, (int) $argv[1], 'req', 'https://x.example/acs', '1', '127.0.0.1');"
            "echo json_encode($r['xml']);", uid, 'https://theirs%s.example/meta' % RUN)))

    user_id = lambda n: rows('SELECT userID FROM tblUsers WHERE username = ?', n + RUN)[0]['userID']

    def inside(s):
        """A sign-in that worked: its own browser, signed in"""
        assert get(s, '/dashboard').status_code != 302, get(s, '/dashboard').headers
        return s

    A, T, P, Y = (inside(sign_in(n + RUN)) for n in ('u18a', 'u18t', 'u18p', 'u18y'))

    # --- what an app is told
    full = SURNAME
    for s, label, first_name in ((A, 'adult', 'Grace'), (T, 'under-18', 'Tess')):
        t = tokens(s, 'theirs')
        idt, info = claims(t['id_token']), userinfo(t['access_token']).json()
        ok, xml = saml(s, 'theirs')
        attrs = attributes(xml)
        outputs = (('ID token', idt), ('userinfo', info), ('SAML', attrs))
        for output, got in outputs:
            if label == 'adult':
                check('adult, %s: full name and surname as before' % output,
                      got.get('name') == first_name + ' ' + full and got.get('family_name') == full, got)
            else:
                check('under-18, %s: first name only, no surname or photo' % output,
                      got.get('name') == first_name and got.get('given_name') == first_name
                      and 'family_name' not in got and 'picture' not in got
                      and full not in json.dumps(got) and FACE not in json.dumps(got) and got.get('email'), got)
        if label == 'adult':
            check('adult: the photo is given', info.get('picture') == FACE and attrs.get('picture') == FACE, (info, attrs))
        else:
            check('under-18: the surname and photo are nowhere in the SAML answer', ok and full not in xml and FACE not in xml)
        if label == 'adult':
            adult_tokens = t
        else:
            r = refresh('theirs', t['refresh_token'])
            check('under-18 with no parent needed: another company\'s app can still refresh', r.status_code == 200, r.text)

    # --- only what a service is set up to get, under its own names
    ok, xml = saml(A, 'theirs')
    got = attributes(xml)
    check('SAML: every configured attribute arrives', ok and got == {'email': 'u18a%s@form.example' % RUN,
          'name': 'Grace ' + SURNAME, 'given_name': 'Grace', 'family_name': SURNAME, 'preferred_username': 'u18a' + RUN,
          'picture': FACE}, got)
    ok, xml = saml(A, 'some')
    check('SAML: nothing that is not configured, and under the configured names',
          ok and attributes(xml) == {'mail': 'u18a%s@form.example' % RUN, 'first': 'Grace'} and SURNAME not in xml and FACE not in xml,
          attributes(xml))
    ok, xml = saml(A, 'none')
    check('SAML: a service set up with none gets none', ok and 'AttributeStatement' not in xml and SURNAME not in xml, xml[-600:])
    odd = 'Tom & <Jerry> "R"'
    rename = lambda v: php("Database::query('UPDATE tblUsers SET displayName = ? WHERE username = ?', [$argv[1], $argv[2]], 'ss'); echo 'ok';", v, 'u18a' + RUN)
    rename(odd)
    ok, xml = saml(A, 'theirs')
    check('SAML: a name with &, < and quotes arrives whole', ok and attributes(xml).get('name') == odd, attributes(xml))
    rename('Grace ' + SURNAME)

    bad = php("""foreach (json_decode($argv[1]) as $xml) { $d = new DOMDocument(); $d->loadXML($xml);
          libxml_use_internal_errors(true); if (!$d->schemaValidate($argv[2])) { echo libxml_get_errors()[0]->message; exit; } }
          echo 'ok';""", json.dumps(sent), ROOT + '/_tests/Fixtures/saml-schema/saml-schema-protocol-2.0.xsd')
    check('SAML: every answer so far passes the SAML schema', bad == 'ok' and len(sent) >= 6, (len(sent), bad))

    # --- another company's app and a parent-approved child
    r, data = authorize(P, 'theirs')
    check('not allowed: no code, and the page says why',
          r.status_code == 403 and not data and 'parent or guardian' in r.text and 'error=access_denied' in r.text, (r.status_code, r.text[-500:]))
    r, data = authorize(P, 'theirs', prompt='none')
    q = parse_qs(urlparse(r.headers.get('Location', '')).query)
    check('...a silent request goes straight back with access_denied', q == {'error': ['access_denied'], 'state': ['st']}, (r.status_code, q))
    ok, xml = saml(P, 'theirs')
    check('...SAML: refused, with no assertion', not ok and 'status:Responder' in xml and 'Assertion' not in xml, xml[-500:])
    ours = tokens(P, 'ours')
    ok, xml = saml(P, 'ours')
    attrs = attributes(xml)
    info = userinfo(ours['access_token']).json()
    check('...SIGNula\'s own apps work, still with no surname or photo',
          ok and info.get('name') == 'Pip' and 'family_name' not in info and full not in xml and FACE not in xml, (info, attrs))
    check('...and can refresh', refresh('ours', ours['refresh_token']).status_code == 200)

    parent = browser()
    check('the parent is shown the choice, off', 'cannot use their account with them' in parent_page(parent, ptoken).text)
    r = press(parent, ptoken, 'allow_apps')
    check('the parent allows other companies\' apps', 'may now use' in r.text and otherApps() == 1, r.text[-500:])
    theirs = tokens(P, 'theirs')
    info = userinfo(theirs['access_token']).json()
    ok, xml = saml(P, 'theirs')
    attrs = attributes(xml)
    check('allowed: the app works, with no surname or photo',
          info.get('name') == 'Pip' and 'family_name' not in info and 'picture' not in info and ok and full not in xml, (info, attrs))
    r = refresh('theirs', theirs['refresh_token'])
    check('...and can refresh', r.status_code == 200, r.text)
    theirs['refresh_token'] = r.json()['refresh_token']
    _, pending = authorize(P, 'theirs')
    r = press(parent, ptoken, 'stop_apps')
    check('the parent stops them again', 'may no longer use' in r.text and otherApps() == 0, r.text[-500:])
    r = token(pending)
    check('...a code already given cannot be exchanged', r.status_code == 400 and r.json()['error'] == 'invalid_grant', r.text)
    r = refresh('theirs', theirs['refresh_token'])
    check('...the refresh token is refused', r.status_code == 400 and r.json()['error'] == 'invalid_grant', r.text)
    check('...userinfo answers no more', userinfo(theirs['access_token']).status_code == 401)
    check('...while SIGNula\'s own app is untouched', userinfo(tokens(P, 'ours')['access_token']).status_code == 200)
    # the checks at each step, with the parent's choice changed underneath (no tokens are taken back by this)
    allow = lambda v: php("Database::query('UPDATE tblParentApprovals a JOIN tblUsers u ON u.userID = a.userID SET a.otherApps = ? "
                          "WHERE u.username = ?', [(int) $argv[1], $argv[2]], 'is'); echo 'ok';", v, 'u18p' + RUN)
    allow(1); theirs = tokens(P, 'theirs'); _, pending = authorize(P, 'theirs'); allow(0)
    check('each step checks for itself: userinfo', userinfo(theirs['access_token']).status_code == 401)
    r = token(pending)
    check('...code exchange', r.status_code == 400 and 'may not be used' in r.text, r.text)
    check('...refresh', refresh('theirs', theirs['refresh_token']).status_code == 400)
    allow(1)
    check('...and the refused refresh token was not spent', refresh('theirs', theirs['refresh_token']).status_code == 200)
    r, data = authorize(Y, 'theirs')
    check('a parent who ticked the box at approval: allowed at once', bool(data), (r.status_code, r.text[-400:]))

    # --- pictures
    uuid = lambda n: rows('SELECT userUUID FROM tblUsers WHERE username = ?', n + RUN)[0]['userUUID']
    def picture(n):
        return browser().get(BASE + '/avatar?uuid=%s&size=96' % uuid(n), allow_redirects=False)
    OUTSIDE = ('gravatar.com', 'libravatar', 'ui-avatars.com', 'dicebear.com', 'robohash.org', 'googleusercontent')
    check('adult: the provider photo, as before', picture('u18a').headers.get('Location') == FACE)
    r = picture('u18t')
    check('under-18: initials drawn here, no redirect', r.status_code == 200 and 'Location' not in r.headers
          and 'svg' in r.headers.get('Content-Type', ''), (r.status_code, r.headers))
    for page in ('/settings/profile', '/account'):
        a, t = get(A, page), get(T, page)
        found = [w for w in OUTSIDE if w in t.text]
        check('%s: an adult is shown outside pictures, an under-18 none' % page,
              a.status_code == 200 and t.status_code == 200 and any(w in a.text for w in OUTSIDE) and not found,
              (a.status_code, t.status_code, found))
    for s, label in ((A, 'adult'), (T, 'under-18')):
        reset_limits()
        r = s.get(BASE + '/api/v1/user/profile')
        url = r.json()['data']['profile']['avatar_url']
        reset_limits()
        sources = s.get(BASE + '/api/v1/user/avatar/sources').json()['data']
        if label == 'adult':
            check('API, adult: outside picture and sources as before',
                  url == FACE and sources['oauth_accounts'] and sources['available_fallback_services'], (url, sources))
        else:
            check('API, under-18: no outside picture or source', url.startswith('data:image/svg')
                  and sources['oauth_accounts'] == [] and sources['available_fallback_services'] == []
                  and sources['uploaded_avatar'] is None and FACE not in json.dumps(sources), (url[:60], sources))

    # --- analytics and marketing
    def privacy(s, **data):
        form = next(f for f in Forms(get(s, '/settings/privacy').text).forms if f.get('action') == data['action'])
        return post(s, '/settings/privacy', dict(form, **data))
    box = lambda s: re.search(r'name="analyticsTracking"[^>]*?(checked)?\s*>', get(s, '/settings/privacy').text, re.S)
    check('analytics is off until somebody turns it on', box(A) is not None and box(A).group(1) is None)
    pref = lambda n: {r['preferenceKey']: r['preferenceValue'] for r in rows(
        'SELECT preferenceKey, preferenceValue FROM tblUserPreferences p JOIN tblUsers u ON u.userID = p.userID '
        'WHERE u.username = ?', n + RUN)}
    for s, n, want in ((A, 'u18a', '1'), (T, 'u18t', '0')):
        privacy(s, action='update_privacy', analyticsTracking='on', marketingEmails='on', profileVisibility='private')
        got = pref(n)
        check('%s: asks for analytics and marketing, stored %s' % (n, want),
              got.get('privacy.analyticsTracking') == want and got.get('privacy.marketingEmails') == want, got)
    def granted(n):
        return {r['consentType'] for r in rows('SELECT consentType FROM tblConsentRecords c JOIN tblUsers u ON u.userID = c.userID '
                                               'WHERE u.username = ? AND granted = 1', n + RUN)}
    for s, n in ((A, 'u18a'), (T, 'u18t')):
        reset_limits()
        csrf = Forms(get(s, '/settings/privacy').text).forms[-1]['csrf_token']
        r = s.post(BASE + '/api/v1/consent', json={'accept_mode': 'all', 'csrf_token': csrf})
        got = granted(n) & {'cookies.analytics', 'cookies.marketing'}
        check('%s: "Accept all" records analytics and marketing %s' % (n, 'granted' if n == 'u18a' else 'refused'),
              r.status_code == 200 and len(got) == (2 if n == 'u18a' else 0), (r.status_code, r.text[:300], got))

    # --- organisations join nobody under 18
    org = 'org%s.example' % RUN
    php("""$u = Database::fetchOne('SELECT userID FROM tblUsers WHERE username = ?', [$argv[1]], 's');
      $id = Database::insert("INSERT INTO tblOrganizations (organizationUUID, organizationName, organizationSlug, createdBy, accountStatus)
          VALUES (UUID(), ?, ?, ?, 'active')", [$argv[2], $argv[2], $u['userID']], 'ssi');
      Database::query("INSERT INTO tblOrganizationDomains (organizationID, domain, isVerified, autoEnroll) VALUES (?, ?, 1, 1)",
          [$id, $argv[2]], 'is'); echo 'ok';""", 'u18a' + RUN, org)
    for years, n, joined in ((31, 'ja', 1), (16, 'jt', 0)):
        s = browser(); age_check(s, born(years), 'GB')
        reset_limits()
        form = next(f for f in Forms(get(s, '/register').text).forms if 'password' in f)
        time.sleep(3.5)
        form.update(email='%s@%s' % (n + RUN, org), username=n + RUN, password=PASSWORD, confirm_password=PASSWORD, agree_terms='on')
        post(s, '/register', form)
        got = rows('SELECT u.organizationID AS o, (SELECT COUNT(*) FROM tblOrganizationMembers m WHERE m.userID = u.userID) AS n '
                   'FROM tblUsers u WHERE u.username = ?', n + RUN)
        check('%s with the organisation\'s address: %s' % ('adult' if joined else 'under-18', 'joined' if joined else 'not joined'),
              len(got) == 1 and int(got[0]['n']) == joined and (got[0]['o'] is not None) == bool(joined), got)

    # --- social sign-up
    got = rows('SELECT username, displayName, firstName, lastName FROM tblUsers WHERE email = ?', 'psoc%s@social.example' % RUN)[0]
    check('social sign-up of a child: no part of the surname is kept', got['username'].rstrip('0123456789') == 'social'
          and got['displayName'] == 'Social' and got['firstName'] == 'Social' and got['lastName'] is None, got)

    # --- a partner's list
    ids = {n: user_id(n) for n in ('u18a', 'u18t')}
    partner = lambda n: php("echo ChildDefaults::partnerName((int) $argv[1], $argv[2]);", ids[n], 'First ' + SURNAME)
    check('partner list: adult in full, under-18 by first name', partner('u18a') == 'First ' + SURNAME and partner('u18t') == 'Tess',
          (partner('u18a'), partner('u18t')))

    # --- a partner's invoices
    pid = int(php("echo Database::insert(\"INSERT INTO tblPartners (partnerName, partnerEmail) VALUES (?, ?)\", "
                  "['P ' . $argv[1], $argv[1] . '@partner.example'], 'ss');", RUN))
    def invoiced(n, partner):
        return php("require_once SIGNULA_ROOT . '/private_html/payments/InvoiceManager.php';"
                   "$r = InvoiceManager::createInvoice((int) $argv[1], 'subscription', [['description' => 'x', 'quantity' => 1, "
                   "'unitPrice' => 1, 'total' => 1]], ['partnerID' => (int) $argv[2] ?: null]);"
                   "echo Database::fetchOne('SELECT billedToName FROM tblInvoices WHERE invoiceID = ?', [$r['invoiceID']], 'i')['billedToName'];",
                   user_id(n), partner)
    got = (invoiced('u18a', pid), invoiced('u18t', pid), invoiced('u18t', 0))
    check('partner invoice: adult in full, under-18 by first name; SIGNula\'s own unchanged',
          got == ('Grace ' + SURNAME, 'Tess', 'Tess ' + SURNAME), got)

    # --- the account page
    box = 'name="last_name"'
    check('account page: a last-name box for an adult, none for an under-18',
          box in get(A, '/account').text and box not in get(T, '/account').text)
    form = next(f for f in Forms(get(T, '/account').text).forms if f.get('action') == 'update_profile')
    post(T, '/account', dict(form, first_name='Tess', last_name='Posted'))
    got = rows('SELECT lastName FROM tblUsers WHERE username = ?', 'u18t' + RUN)[0]['lastName']
    check('...and a last name posted anyway changes nothing', got == SURNAME, got)

    # --- an age SIGNula never asked
    status = lambda v: php("Database::query('UPDATE tblUsers SET ageStatus = NULLIF(?, \"\") WHERE username = ?', [$argv[1], $argv[2]], 'ss'); echo 'ok';", v, 'u18a' + RUN)
    status('')
    info = userinfo(adult_tokens['access_token']).json()
    check('unknown age, userinfo: told as for a child', info.get('name') == 'Grace' and 'family_name' not in info and 'picture' not in info, info)
    r, data = authorize(A, 'theirs')
    check('unknown age: asked before any code', not data and '/age-check' in r.headers.get('Location', ''), (r.status_code, r.headers))
    r = refresh('theirs', adult_tokens['refresh_token'])
    check('unknown age: no refresh', r.status_code == 400, r.text)
    saml_attrs = saml_built(ids['u18a'])
    idt = json.loads(php("$m = new ReflectionMethod('OAuthTokenService', 'addProfileClaims'); $c = [];"
        "$a = [&$c, (int) $argv[1], ['profile','email']]; $m->invokeArgs(null, $a); echo json_encode($c);", ids['u18a']))
    check('unknown age, SAML and ID token: told as for a child', all('family_name' not in g and 'picture' not in g and g.get('name') == 'Grace'
          for g in (saml_attrs, idt)), (saml_attrs, idt))
    check('unknown age: no outside picture', 'Location' not in picture('u18a').headers)

    # --- with the rule off, all as before
    setting('compliance.age_gate.enabled', '0')
    info = userinfo(adult_tokens['access_token']).json()
    check('off: unknown age is told as before', info.get('family_name') == SURNAME and info.get('picture') == FACE, info)
    theirs = tokens(P, 'theirs')
    info = userinfo(theirs['access_token']).json()
    check('off: the parent-approved child uses the app, with surname and photo',
          info.get('family_name') == SURNAME and info.get('picture') == FACE
          and attributes(saml(P, 'theirs')[1]).get('family_name') == SURNAME, info)
    check('off: pictures as before', picture('u18t').headers.get('Location') == FACE)
    setting('compliance.age_gate.enabled', '1')
    status('adult')

    # ------------------------------------- "Close: under age" by an administrator
    def make(name, extra=''):
        setting('compliance.age_gate.enabled', '0')
        register(browser(), name)
        setting('compliance.age_gate.enabled', '1')
        php("Database::query(\"UPDATE tblUsers SET accountStatus = 'active', emailVerified = 1 %s "
            "WHERE username = ?\", [$argv[1]], 's'); echo 'ok';" % extra, name)
        return account(name + '@form.example')['userID']

    boss, plain, other = 'boss' + RUN, 'plain' + RUN, 'boss2' + RUN
    boss_id = make(boss, ", isSuperAdmin = 1, ageStatus = 'adult'")
    other_id = make(other, ", isSuperAdmin = 1, ageStatus = 'adult'")
    make(plain, ", ageStatus = 'adult'")
    admin, nobody, user_session = sign_in(boss), browser(), sign_in(plain)

    def csrf(s, page):
        return re.search(r"csrfToken = '([^']+)'", get(s, page).text).group(1)
    form_token = csrf(admin, '/admin/users/index.php')

    def close(s, who, token=None):
        reset_limits()
        return s.post(BASE + '/admin/api/user-actions.php', allow_redirects=False,
                      json={'action': 'close_under_age', 'userID': int(who), 'csrf_token': token or form_token})

    def state(uid):
        return rows('SELECT ageStatus, ageDeadline, deletionReason, deletionScheduledFor, '
                    'TIMESTAMPDIFF(HOUR, NOW(), deletionScheduledFor) AS hours FROM tblUsers WHERE userID = ?', uid)[0]

    def days(a):
        return round(int(a['hours']) / 24)

    def audit(uid):
        return int(rows("SELECT COUNT(*) AS n FROM tblAdminAuditLog WHERE action = 'close_under_age' "
                        "AND userID = ? AND targetID = ?", boss_id, uid)[0]['n'])

    victim = 'victim' + RUN
    victim_id = make(victim, ", ageStatus = 'adult'")
    victim_session = sign_in(victim)
    check('close: (the victim is signed in)', get(victim_session, '/settings/privacy').status_code == 200)
    check('close: not signed in is refused', close(nobody, victim_id).status_code == 401)
    r = close(user_session, victim_id)
    check('...and somebody who is not a super admin', r.status_code == 403 and state(victim_id)['ageStatus'] == 'adult', (r.status_code, r.text[:200]))
    r = close(admin, victim_id, 'wrong')
    check('...and a wrong form token', r.status_code == 403 and state(victim_id)['ageStatus'] == 'adult', (r.status_code, r.text[:200]))
    r = admin.get(BASE + '/admin/api/user-actions.php', params={'action': 'close_under_age', 'userID': victim_id}, allow_redirects=False)
    check('...and a GET', r.status_code == 405 and state(victim_id)['ageStatus'] == 'adult', (r.status_code, r.text[:200]))
    for who, words in ((boss_id, 'your own account'), (other_id, 'super administrator')):
        r = close(admin, who)
        check('close: never ' + words, r.status_code == 400 and words in r.text and state(who)['ageStatus'] == 'adult'
              and audit(who) == 0, (r.status_code, r.text[:200], state(who)))
    listed = {int(u['userID']): u for u in admin.get(BASE + '/admin/api/user-actions.php',
              params={'action': 'list_users', 'perPage': 100, 'search': RUN}).json()['users']}
    check('user list: no PHP warning', 'ageColumn' not in (open(ERRORS).read() if os.path.exists(ERRORS) else ''))
    odd_ids = ([int(victim_id)], str(victim_id) + 'abc', int(victim_id) + 0.5, True, -1, None, {'id': 1})
    for odd_id in odd_ids:
        reset_limits()
        r = admin.post(BASE + '/admin/api/user-actions.php', allow_redirects=False,
                       json={'action': 'close_under_age', 'userID': odd_id, 'csrf_token': form_token})
        check('close: userID %r is refused' % (odd_id,), r.status_code == 400 and state(victim_id)['ageStatus'] == 'adult'
              and int(rows("SELECT COUNT(*) AS n FROM tblAdminAuditLog WHERE action = 'close_under_age'")[0]['n']) == 0,
              (r.status_code, r.text[:200]))
    check('close: offered for an ordinary account, not for super admins',
          listed[int(victim_id)]['canCloseUnderAge'] and not listed[int(other_id)]['canCloseUnderAge'], listed.keys())

    r = close(admin, victim_id)
    a = state(victim_id)
    check('close: an account that said it was adult is closed, deletion 30 days off',
          r.json().get('success') and a['ageStatus'] == 'refused' and a['deletionReason'] == 'age_rule'
          and days(a) == 30, (r.text[:300], a))
    check('...logged, its owner e-mailed, the admin still signed in',
          audit(victim_id) == 1 and len([m for m in mail(victim + '@form.example') if 'has been closed' in m['subject']]) == 1
          and get(admin, '/admin/users/index.php').status_code == 200)
    r = get(victim_session, '/settings/privacy')
    check('...the person is signed out', r.status_code == 302 and '/login' in r.headers.get('Location', ''), (r.status_code, r.headers))
    check('...and cannot sign in again', get(sign_in(victim), '/settings/privacy').status_code == 302)
    r = close(admin, victim_id)
    check('...a second close says so and logs nothing', 'closed already' in r.text and audit(victim_id) == 1, r.text[:200])

    # waiting for a parent, with a request open: the link must not open it again
    waiting, nan = 'waitc' + RUN, 'nan%s@family.example' % RUN
    waiting_id = make(waiting)
    s = sign_in(waiting)
    _, r = age_check(s, born(14), 'DE')
    step(s, r, 'parent_email', nan)
    token = link_in(mail(nan)[0])
    keeper = browser()
    page = parent_page(keeper, token)
    approve = next(f for f in Forms(page.text).forms if f.get('action') == 'approve')
    php("Database::query('UPDATE tblUsers SET deletionScheduledFor = DATE_ADD(NOW(), INTERVAL 2 DAY), "
        "ageDeadline = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE userID = ?', [$argv[1]], 's'); echo 'ok';", waiting_id)
    r = close(admin, waiting_id)
    a = state(waiting_id)
    check('close: a waiting account, with a fresh 30 days to put a mistake right',
          a['ageStatus'] == 'refused' and a['ageDeadline'] is None and days(a) == 30, (r.text[:200], a))
    post(keeper, '/parent-approval', dict(approve, agree='yes'))
    a = state(waiting_id)
    check("...the parent's approval no longer opens it",
          a['ageStatus'] == 'refused' and a['deletionScheduledFor'] is not None, a)

    # withdrawn: the parent's undo must not reopen it
    dad2 = 'dadc%s@family.example' % RUN
    gone = 'withc' + RUN
    gone_id = make(gone)
    s = sign_in(gone)
    _, r = age_check(s, born(14), 'DE')
    step(s, r, 'parent_email', dad2)
    token = link_in(mail(dad2)[0])
    press(browser(), token, 'approve', agree='yes')
    keeper = browser()
    press(keeper, token, 'withdraw')
    undo = next(f for f in Forms(parent_page(keeper, token).text).forms if f.get('action') == 'undo')
    check('close: (a withdrawn account, which the parent could undo)', state(gone_id)['ageStatus'] == 'withdrawn', state(gone_id))
    close(admin, gone_id)
    post(keeper, '/parent-approval', undo)
    check('close: a withdrawn approval cannot be undone afterwards', state(gone_id)['ageStatus'] == 'refused', state(gone_id))

    # a deletion the person asked for keeps its date and reason
    asked = 'asked' + RUN
    asked_id = make(asked, ", deletionRequestedAt = NOW(), deletionScheduledFor = DATE_ADD(NOW(), INTERVAL 5 DAY), "
                    "deletionReason = 'my own reason'")
    setting('compliance.age_gate.enabled', '0')
    r = close(admin, asked_id)
    setting('compliance.age_gate.enabled', '1')
    a = state(asked_id)
    check('close: works with the rule switched off; their own deletion date stays',
          a['ageStatus'] == 'refused' and a['deletionReason'] == 'my own reason' and days(a) == 5, (r.text[:200], a))

    # putting a mistake right, with the statement in SECURITY_SETUP.md
    with open(os.path.join(ROOT, '_docs', 'setup', 'SECURITY_SETUP.md')) as f:
        undo_sql = re.search(r'```sql\n(-- reopen an account closed as under age.*?)```', f.read(), re.S).group(1)
    undo_sql = ' '.join(l for l in undo_sql.splitlines() if not l.startswith('--')).strip().rstrip(';')
    php("Database::query($argv[1], [$argv[2]], 's'); echo 'ok';", undo_sql.replace('123', '?'), victim_id)
    a = state(victim_id)
    check('close: the written way to reopen works', a['ageStatus'] == 'adult' and a['deletionScheduledFor'] is None
          and get(sign_in(victim), '/settings/privacy').status_code == 200, a)

    # ------------------------------------------------------------ switch off
    setting('compliance.age_gate.enabled', '0')
    s = browser()
    s.cookies.set('SIGNULA_AGE_WAIT', cookie)
    r = get(s, '/register')
    check('off: /register is the form, even with the cookie', r.status_code == 200 and 'name="password"' in r.text)
    check('off: /age-check goes to /register', get(s, '/age-check').headers.get('Location') == '/register')
    register(s, 'off' + RUN)
    u = user('off%s@form.example' % RUN)
    check('off: the account is not marked', u is not None and u['ageStatus'] is None and u['childUntil'] is None, u)
    social(browser(), 'socoff' + RUN)
    u = user('socoff%s@social.example' % RUN)
    check('off: social sign-up as before', u is not None and u['ageStatus'] is None, u)
    reset_limits()
    body = {'email': 'apioff%s@form.example' % RUN, 'username': 'apioff' + RUN, 'password': PASSWORD}
    r = browser().post(BASE + '/api/v1/auth/register', json=body)
    check('off: the API answers as before', r.status_code != 403, (r.status_code, r.text[:300]))
finally:
    server.terminate()
    google.shutdown()
    try:
        setting('compliance.age_gate.enabled', '0')
    finally:
        if failed: print('logs kept in', work)
        else: shutil.rmtree(work, ignore_errors=True)

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
