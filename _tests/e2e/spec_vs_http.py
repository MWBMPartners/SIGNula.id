#!/usr/bin/env python3
"""
The public API description (web/private_html/api/docs/openapi.yaml) against a
real SIGNula: every public address is called over HTTP, and each answer's status
code and field names must be ones the description names. Rename a field, drop a
status or change an error in either place and this turns red.

Also checked here, because the guide promises it: prompt=none, prompt=login,
max_age, the 429 answer, the switched-off 404, and the claims in the ID token
and logout token.

Needs, on a throwaway machine: a database holding every migration, reachable
through the DB_* environment variables, ENCRYPTION_KEY, and Python "requests"
and "yaml". It starts its own PHP server, adds users and apps, and changes
settings. Never run it on a live copy.

    python3 _tests/e2e/spec_vs_http.py
"""
import base64, hashlib, json, os, re, secrets, socket, subprocess, sys, tempfile, time
from html.parser import HTMLParser
from urllib.parse import parse_qs, urlencode, urlparse
import requests, yaml

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
with open(os.path.join(WEB, 'private_html', 'api', 'docs', 'openapi.yaml')) as f:
    SPEC = yaml.safe_load(f)

with socket.socket() as s:
    s.bind(('127.0.0.1', 0)); PORT = s.getsockname()[1]
B = 'http://127.0.0.1:%d' % PORT
RUN = secrets.token_hex(3)
PASSWORD = 'Correct-Horse-Battery-9!'
CB = 'https://app.example/cb'

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:600])

# ------------------------------------------------------------- the comparison
def resolve(node):
    while isinstance(node, dict) and '$ref' in node:
        target = SPEC
        for part in node['$ref'][2:].split('/'): target = target[part]
        node = target
    return node

used = set()  # (path, method, status) the calls below have compared
def same(label, method, path, r, status):
    """The answer has this status, the description names it, and the field names agree"""
    if r.status_code != status:
        return check(label, False, 'status %s, expected %s: %s' % (r.status_code, status, r.text[:300]))
    operation = SPEC['paths'].get(path, {}).get(method)
    if operation is None:
        return check(label, False, 'no %s %s in the description' % (method, path))
    described = operation['responses'].get(str(status))
    if described is None:
        return check(label, False, 'status %s is not described for %s %s' % (status, method, path))
    used.add((path, method, str(status)))
    described = resolve(described)
    content = described.get('content', {})
    kind = r.headers.get('Content-Type', '').split(';')[0]
    problems = []
    for header in described.get('headers', {}):
        # WWW-Authenticate for a client is only sent when Basic was used
        if header != 'WWW-Authenticate' and header not in r.headers:
            problems.append('header %s is described but was not sent' % header)
    if content and kind not in content:
        problems.append('type %r, described %s' % (kind, list(content)))
    if 'application/json' in content and kind == 'application/json':
        schema = resolve(content['application/json']['schema'])
        body = r.json()
        unknown = sorted(set(body) - set(schema.get('properties', {})))
        absent = sorted(set(schema.get('required', [])) - set(body))
        if unknown: problems.append('fields not described: %s' % unknown)
        if absent: problems.append('required fields absent: %s' % absent)
    if not content and r.content:
        problems.append('described with no body, sent %r' % r.text[:100])
    check(label, not problems, problems)

def described_fields(label, schema_name, seen):
    """Every property the description lists really does turn up"""
    missing = sorted(set(SPEC['components']['schemas'][schema_name]['properties']) - set(seen))
    check(label, not missing, 'described but never sent: %s' % missing)

# ------------------------------------------------------------------ plumbing
def php(code, *args):
    boot = ("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='cli';"
            "require %s;" % json.dumps(WEB + '/_config/config.php'))
    r = subprocess.run(['php', '-d', 'display_errors=1', '-d', 'sendmail_path=/bin/true', '-r',
                        boot + 'try{' + code + '}catch(Throwable $e){echo "EXCEPTION ", $e; exit(1);}', '--',
                        *map(str, args)], capture_output=True, text=True)
    if r.returncode != 0: raise RuntimeError(r.stdout[-1500:] + r.stderr[-800:])
    return r.stdout.strip().split('\n')[-1]

def setting(key, value):
    php("Database::query('INSERT INTO tblSettings (settingKey, settingValue, settingType, isSensitive, settingCategory)"
        " VALUES (?, ?, \"string\", 0, \"oidc\") ON DUPLICATE KEY UPDATE settingValue=VALUES(settingValue)',"
        " [$argv[1], $argv[2]], 'ss');", key, value)

def clear_limits():
    php("Database::query('DELETE FROM tblRateLimits');")

class Forms(HTMLParser):
    def __init__(self, text):
        super().__init__(); self.forms = []; self.cur = None
        self.feed(text)
    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form': self.cur = {}; self.forms.append(self.cur)
        elif self.cur is not None and tag == 'input' and a.get('name'):
            if a.get('type') not in ('checkbox', 'radio') or 'checked' in a:
                self.cur[a['name']] = a.get('value', '')

def session():
    s = requests.Session(); s.trust_env = False
    s.headers['User-Agent'] = 'spec-check'
    return s

def sign_in(s, email, query=''):
    page = s.get(B + '/login' + query)
    form = next(f for f in Forms(page.text).forms if 'csrf_token' in f)
    form.update(identifier=email, password=PASSWORD)
    time.sleep(4)  # the sign-in form refuses answers that come back instantly
    r = s.post(B + '/login' + query, data=form, allow_redirects=False)
    assert r.status_code == 302, (r.status_code, r.text[-600:])
    return r.headers['Location']

def b64(raw):
    return base64.urlsafe_b64encode(raw).rstrip(b'=').decode()

def claims(jwt, part=1):
    raw = jwt.split('.')[part]
    return json.loads(base64.urlsafe_b64decode(raw + '=' * (-len(raw) % 4)))

def authorize(s, client, **changes):
    verifier = b64(secrets.token_bytes(48))
    q = dict(response_type='code', client_id=client, redirect_uri=CB, scope='openid profile email offline_access',
             state='st-' + RUN, nonce='no-' + RUN, code_challenge=b64(hashlib.sha256(verifier.encode()).digest()),
             code_challenge_method='S256')
    q.update(changes)
    r = s.get(B + '/oauth/authorize-idp', params={k: v for k, v in q.items() if v is not None}, allow_redirects=False)
    return r, verifier

def back(r):
    """The query the app gets back, or {} when the person was not sent there"""
    where = r.headers.get('Location', '')
    if not where.startswith(CB): return {}
    return {k: v[0] for k, v in parse_qs(urlparse(where).query).items()}

# --------------------------------------------------------------------- tests
def main():
    ALICE, BOB = ('%s%s@example.test' % (n, RUN) for n in ('alice', 'bob'))
    old_enabled = php("echo (string) getSetting('oidc.enabled', '0');")
    for key, value in (('oidc.enabled', '1'), ('oidc.issuer', B), ('jwt.issuer', B), ('url.base', B),
                       ('site.url', B), ('compliance.age_gate.enabled', '0')):
        setting(key, value)
    web_id, web_secret, phone_id, other_id, other_secret = json.loads(php("""
    Database::query('DELETE FROM tblRateLimits');
    try { KeyManager::getActiveKey(); } catch (RuntimeException $e) { KeyManager::generateKey(true); }
    foreach ([$argv[1], $argv[2]] as $email) {
      Auth::register($email, strstr($email, '@', true), $argv[3], ['firstName'=>'Test','lastName'=>'User']);
      Database::query("UPDATE tblUsers SET emailVerified=1, accountStatus='active', ageStatus='adult' WHERE email=?", [$email], 's');
    }
    $scopes = ['openid','profile','email','offline_access'];
    $web = OAuthClientManager::registerClient(null, 'Spec web ' . $argv[1], 'confidential', [$argv[4]], $scopes, ['isFirstParty'=>true]);
    $phone = OAuthClientManager::registerClient(null, 'Spec phone ' . $argv[1], 'public', [$argv[4]], $scopes, ['isFirstParty'=>true]);
    $other = OAuthClientManager::registerClient(null, 'Spec other ' . $argv[1], 'confidential', [$argv[4]], $scopes, ['isFirstParty'=>false]);
    OAuthClientManager::setLogoutSettings($web['clientID'], 'https://app.example/logout', ['https://app.example/bye']);
    echo json_encode([$web['clientIdentifier'], $web['clientSecret'], $phone['clientIdentifier'],
                      $other['clientIdentifier'], $other['clientSecret']]);
    """, ALICE, BOB, PASSWORD, CB))

    log = tempfile.NamedTemporaryFile('w', suffix='.log', delete=False)
    router = tempfile.NamedTemporaryFile('w', suffix='.php', delete=False)
    router.write(r"""<?php
$f = %s . rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (is_dir($f) && is_file($f . '/index.php')) { require $f . '/index.php'; return true; }
if (is_file($f . '.php')) { require $f . '.php'; return true; }
return false;
""" % json.dumps(WEB + '/public_html'))
    router.close()
    server = subprocess.Popen(['php', '-d', 'sendmail_path=/bin/true', '-d', 'display_errors=0', '-S',
                               '127.0.0.1:%d' % PORT, '-t', WEB + '/public_html', router.name], stdout=log, stderr=log)
    try:
        time.sleep(1)
        run(ALICE, BOB, web_id, web_secret, phone_id, other_id, other_secret)
    finally:
        server.terminate(); server.wait()
        setting('oidc.enabled', old_enabled or '0')
        clear_limits()
        os.unlink(router.name)

def run(ALICE, BOB, web_id, web_secret, phone_id, other_id, other_secret):
    anyone = session()
    auth = (web_id, web_secret)

    # ------------------------------------------------------------- discovery
    D, J = '/.well-known/openid-configuration', '/.well-known/jwks.json'
    r = anyone.get(B + D)
    same('discovery', 'get', D, r, 200)
    described_fields('discovery: every described field is sent', 'Discovery', r.json())
    for key in ('authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri',
                'revocation_endpoint', 'end_session_endpoint'):
        path = urlparse(r.json()[key]).path
        check('discovery %s is a described path' % key, path in SPEC['paths'], path)
    r = anyone.post(B + D)
    same('discovery: POST refused', 'get', D, r, 405)
    r = anyone.get(B + J)
    same('public keys', 'get', J, r, 200)
    item = SPEC['components']['schemas']['KeySet']['properties']['keys']['items']
    check('each key has the described fields', r.json()['keys'] and all(set(k) == set(item['properties']) for k in r.json()['keys']), r.text)
    same('public keys: POST refused', 'get', J, anyone.post(B + J), 405)

    # ------------------------------------------- authorize, nobody signed in
    A = '/oauth/authorize-idp'
    r, _ = authorize(anyone, web_id)
    same('signed out: sent to sign in', 'get', A, r, 302)
    check('... to /login, not to the app', r.headers['Location'].startswith('/login?redirect='), r.headers['Location'])
    for label, changes, error in (
            ('prompt=none signed out', {'prompt': 'none'}, 'login_required'),
            ('prompt=none with another value', {'prompt': 'none login'}, 'invalid_request'),
            ('max_age that is not a number', {'max_age': 'soon'}, 'invalid_request'),
            ('response_type=token', {'response_type': 'token'}, 'unsupported_response_type'),
            ('unknown scope', {'scope': 'openid everything'}, 'invalid_scope'),
            ('no openid scope', {'scope': 'email'}, 'invalid_scope'),
            ('no PKCE', {'code_challenge': None}, 'invalid_request'),
            ('plain PKCE', {'code_challenge_method': 'plain'}, 'invalid_request')):
        r, _ = authorize(anyone, web_id, **changes)
        same(label, 'get', A, r, 302)
        q = back(r)
        check('... error=%s with state' % error, q.get('error') == error and q.get('state') == 'st-' + RUN, q)
    r, _ = authorize(anyone, 'no-such-client')
    same('unknown client: a page, not a redirect', 'get', A, r, 400)
    r, _ = authorize(anyone, web_id, redirect_uri='https://elsewhere.example/cb')
    same('unregistered return address: a page, not a redirect', 'get', A, r, 400)

    # --------------------------------------------------- signed in: the code
    alice = session(); sign_in(alice, ALICE)
    r, verifier = authorize(alice, web_id)
    same('our own website: straight back', 'get', A, r, 302)
    code = back(r).get('code')
    check('... with code and state', code and back(r).get('state') == 'st-' + RUN, r.headers.get('Location'))

    T = '/oauth/token'
    grant = dict(grant_type='authorization_code', code=code, redirect_uri=CB, code_verifier=verifier)
    r = anyone.post(B + T, data=grant, auth=auth)
    same('code exchange', 'post', T, r, 200)
    tokens = r.json()
    described_fields('code exchange: every described field is sent', 'TokenResponse', tokens)
    check('access token lasts 900 seconds', tokens['expires_in'] == 900, tokens['expires_in'])
    id_claims = claims(tokens['id_token'])
    listed = SPEC['components']['schemas']['TokenResponse']['properties']['id_token']['description']
    listed = set(re.findall(r'\w+', listed.split('Claims:')[1]))
    extra = set(id_claims) - listed - {'nbf', 'jti'}
    check('ID token: every claim is listed', not extra and listed - set(id_claims) <= {'sid'}, (extra, listed - set(id_claims)))
    check('ID token: RS256 and the nonce sent', claims(tokens['id_token'], 0)['alg'] == 'RS256' and id_claims['nonce'] == 'no-' + RUN, id_claims)

    r = anyone.post(B + T, data=grant, auth=auth)
    same('code used twice', 'post', T, r, 400)
    check('... invalid_grant', r.json().get('error') == 'invalid_grant', r.text)

    r, verifier = authorize(alice, web_id)
    grant = dict(grant_type='authorization_code', code=back(r)['code'], redirect_uri=CB, code_verifier=verifier)
    tokens = anyone.post(B + T, data=grant, auth=auth).json()
    r = anyone.post(B + T, data=dict(grant_type='refresh_token', refresh_token=tokens['refresh_token']), auth=auth)
    same('refresh', 'post', T, r, 200)
    fresh = r.json()
    check('refresh: new refresh token, no ID token', fresh.get('refresh_token') not in (None, tokens['refresh_token']) and 'id_token' not in fresh, list(fresh))

    for label, data, error in (('no grant_type', {}, 'invalid_request'),
                               ('password grant', {'grant_type': 'password'}, 'unsupported_grant_type'),
                               ('unknown refresh token', {'grant_type': 'refresh_token', 'refresh_token': 'nope'}, 'invalid_grant')):
        r = anyone.post(B + T, data=data, auth=auth)
        same(label, 'post', T, r, 400)
        check('... ' + error, r.json().get('error') == error, r.text)
    r = anyone.post(B + T, data={'grant_type': 'refresh_token'}, auth=(web_id, 'wrong'))
    same('wrong secret', 'post', T, r, 401)
    check('... invalid_client with WWW-Authenticate', r.json().get('error') == 'invalid_client' and r.headers.get('WWW-Authenticate') == 'Basic realm="SIGNula"', (r.text, dict(r.headers)))
    same('token: GET refused', 'post', T, anyone.get(B + T), 405)

    # -------------------------------------------------------------- userinfo
    U = '/oauth/userinfo'
    bearer = {'Authorization': 'Bearer ' + fresh['access_token']}
    for method in ('get', 'post'):
        r = anyone.request(method, B + U, headers=bearer)
        same('userinfo ' + method, method, U, r, 200)
    check('userinfo: same person as the ID token', r.json()['sub'] == id_claims['sub'], (r.json(), id_claims['sub']))
    absent = set(SPEC['components']['schemas']['UserInfo']['properties']) - set(r.json())
    check('userinfo: all described fields but picture (none set)', absent <= {'picture'}, absent)
    r = anyone.get(B + U, headers={'Authorization': 'Bearer nonsense'})
    same('userinfo: bad token', 'get', U, r, 401)
    check('... invalid_token', r.json() == {'error': 'invalid_token'} and r.headers['WWW-Authenticate'] == 'Bearer error="invalid_token"', r.text)
    same('userinfo: PUT refused', 'get', U, anyone.put(B + U), 405)
    same('userinfo: bad token by POST', 'post', U, anyone.post(B + U, headers={'Authorization': 'Bearer nonsense'}), 401)
    same('userinfo: DELETE refused', 'post', U, anyone.delete(B + U), 405)

    # ---------------------------------------------------------------- revoke
    V = '/oauth/revoke'
    r = anyone.post(B + V, data={'token': fresh['refresh_token'], 'token_type_hint': 'refresh_token'}, auth=auth)
    same('revoke', 'post', V, r, 200)
    r = anyone.post(B + T, data={'grant_type': 'refresh_token', 'refresh_token': fresh['refresh_token']}, auth=auth)
    check('a revoked refresh token is invalid_grant', r.json().get('error') == 'invalid_grant', r.text)
    same('revoke: unknown token is still 200', 'post', V, anyone.post(B + V, data={'token': 'nope'}, auth=auth), 200)
    same('revoke: wrong secret', 'post', V, anyone.post(B + V, data={'token': 'x'}, auth=(web_id, 'wrong')), 401)
    same('revoke: GET refused', 'post', V, anyone.get(B + V), 405)

    # ----------------------------------------------- a phone app (no secret)
    r, verifier = authorize(alice, phone_id, redirect_uri=CB)
    check('a public app with an https return address is a website: straight back', back(r).get('code'), r.status_code)
    r = anyone.post(B + T, data=dict(grant_type='authorization_code', client_id=phone_id, code=back(r)['code'],
                                     redirect_uri=CB, code_verifier=verifier))
    same('public app: exchange with PKCE and no secret', 'post', T, r, 200)

    # ----------------------------------- somebody else's app: agree and errors
    bob = session(); sign_in(bob, BOB)
    r, _ = authorize(bob, other_id, prompt='none')
    check('prompt=none before agreeing: consent_required', back(r).get('error') == 'consent_required', r.headers.get('Location'))
    r, verifier = authorize(bob, other_id)
    same('agree page', 'get', A, r, 200)
    form = next(f for f in Forms(r.text).forms if 'csrf_token' in f)
    r = bob.post(B + A, data=dict(form, decision='deny'), allow_redirects=False)
    same('person says no', 'post', A, r, 302)
    check('... access_denied', back(r).get('error') == 'access_denied', r.headers.get('Location'))

    # ----------------------------------------------- prompt=login and max_age
    r, _ = authorize(alice, web_id, prompt='none', max_age='3600')
    check('prompt=none, signed in recently: a code', back(r).get('code'), r.headers.get('Location'))
    time.sleep(2)
    r, _ = authorize(alice, web_id, prompt='none', max_age='1')
    check('prompt=none, sign-in older than max_age: login_required', back(r).get('error') == 'login_required', r.headers.get('Location'))
    for label, extra in (('prompt=login', {'prompt': 'login'}), ('max_age=1', {'max_age': '1'})):
        time.sleep(2)  # older than max_age=1
        r, verifier = authorize(alice, web_id, **extra)
        where = r.headers.get('Location', '')
        check(label + ': asked to sign in again', where.startswith('/login?reauth=1&redirect='), where)
        before = int(time.time()) - 1
        target = sign_in(alice, ALICE, where[len('/login'):])
        r = alice.get(B + target if target.startswith('/') else target, allow_redirects=False)
        code = back(r).get('code')
        check(label + ': then a code', code, (target, r.status_code, r.headers.get('Location')))
        if code:
            got = anyone.post(B + T, data=dict(grant_type='authorization_code', code=code, redirect_uri=CB, code_verifier=verifier), auth=auth).json()
            check(label + ': auth_time is the new sign-in', claims(got['id_token'])['auth_time'] >= before, (claims(got['id_token'])['auth_time'], before))

    # -------------------------------------------------------------- sign out
    L = '/oauth/logout'
    same('logout page, nobody signed in', 'get', L, anyone.get(B + L), 200)
    same('logout: PUT refused', 'get', L, anyone.put(B + L), 405)
    same('logout: POST with a cookie answers a page', 'post', L,
         anyone.post(B + L, data={'state': 's'}, cookies={'SIGNULA_SESSION': 'none'}, allow_redirects=False), 200)
    r = session().post(B + L, data={'state': 's'}, allow_redirects=False)
    same('logout: cross-site post goes round to GET', 'post', L, r, 303)
    r = session().get(B + L, params={'client_id': web_id, 'post_logout_redirect_uri': 'https://app.example/bye', 'state': 's1'}, allow_redirects=False)
    same('logout: back to the registered address', 'get', L, r, 303)
    check('... with state', r.headers['Location'] == 'https://app.example/bye?state=s1', r.headers['Location'])
    r = bob.get(B + L)
    same('logout without a token hint asks first', 'get', L, r, 200)
    check('... "Sign out of SIGNula?"', 'Sign out of SIGNula?' in r.text, r.text[-300:])

    # The notice SIGNula sends to an app (delivery itself needs a public https host)
    token = php("echo LogoutService::logoutToken($argv[1], 'a-sub', 'a-sid');", web_id)
    head, body = claims(token, 0), claims(token)
    check('logout token: typ, event, sub, sid, no nonce',
          head['typ'] == 'logout+jwt' and 'http://schemas.openid.net/event/backchannel-logout' in body['events']
          and body['sub'] == 'a-sub' and body['sid'] == 'a-sid' and body['aud'] == web_id and 'nonce' not in body
          and body['exp'] - body['iat'] == 120, (head, body))
    hook = SPEC['webhooks']['backchannelLogout']['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema']
    with open(os.path.join(WEB, 'private_html', 'auth', 'LogoutService.php')) as f:
        sent = re.findall(r"self::post\(\$row\['backchannelLogoutURI'\], \['(\w+)'", f.read())
    check('logout notice: the described form field is the one sent', sent == list(hook['properties']), (sent, list(hook['properties'])))

    # ---------------------------------------------------------------- limits
    clear_limits()
    for path, key, data in ((T, 'oauth.rate_limit.token_per_ip', {'grant_type': 'refresh_token', 'refresh_token': 'x'}),
                            (V, 'oauth.rate_limit.revoke_per_ip', {'token': 'x'})):
        default = php("echo (int) getSetting($argv[1], 600);", key)
        setting(key, '1')
        anyone.post(B + path, data=data, auth=auth)
        r = anyone.post(B + path, data=data, auth=auth)
        same('limit reached on ' + path, 'post', path, r, 429)
        check('... rate_limited with Retry-After', r.json().get('error') == 'rate_limited' and r.headers.get('Retry-After') == '900', (r.text, r.headers.get('Retry-After')))
        setting(key, default)
    clear_limits()

    # ------------------------------------------------- the service switched off
    setting('oidc.enabled', '0')
    for method, path in (('get', D), ('post', T), ('get', U), ('post', U), ('post', V), ('get', A), ('get', L), ('post', L)):
        r = anyone.request(method, B + path, allow_redirects=False, cookies={'SIGNULA_SESSION': 'x'} if path == L else None)
        same('switched off: %s %s' % (method, path), method, path, r, 404)
    setting('oidc.enabled', '1')

    # Statuses the description names that this script cannot bring about: server
    # faults, and the page for a child whose parent has not allowed an app
    skipped = {(D, 'get', '500'), (J, 'get', '503'), (V, 'post', '500'), (A, 'get', '403'), (A, 'get', '404')}
    named = {(p, m, s) for p, item in SPEC['paths'].items() for m, op in item.items() for s in op['responses']}
    never = sorted(named - used - skipped)
    check('every other described status was seen', not never, never)

main()
print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
