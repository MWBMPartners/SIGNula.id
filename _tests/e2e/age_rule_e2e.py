#!/usr/bin/env python3
"""
Turning the age rule (#170) on and off, as an owner would: the admin page
/admin/age-rule, the scheduled jobs, and every message read from a mailbox that
the real queue sender (_scripts/process_email_queue.php) delivered to.

An adult, somebody under 13, a UK 13 year old, a German 14 year old whose parent
approves and then takes it back, and an account made before the rule.

Needs, all on a throwaway machine:
  * a database holding every migration, reachable through the DB_* environment
    variables, and ENCRYPTION_KEY;
  * openssl and Python "requests".
It starts the servers it needs and stops them. It changes settings and empties
the e-mail queue and rate limits. Never run it on a live copy.
"""
import datetime, email, json, os, re, secrets, shutil, subprocess, sys, tempfile, time
from email import policy
from html.parser import HTMLParser
import requests

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
BASE = 'http://127.0.0.1:8298'
RUN = secrets.token_hex(3)
PASSWORD = 'Correct-Horse-Battery-9!'
TOKEN = secrets.token_hex(16)
SWITCH = 'compliance.age_gate.enabled'
for name in ('http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'):
    os.environ.pop(name, None)

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:600])

# ------------------------------------------------------------------- servers
work = tempfile.mkdtemp(prefix='signula_rule_e2e_')
sessions, mailbox = os.path.join(work, 'sessions'), os.path.join(work, 'mailbox')
os.mkdir(sessions); os.mkdir(mailbox)
CERT, KEY, BOTH = (os.path.join(work, n) for n in ('cert.pem', 'key.pem', 'both.pem'))
subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-keyout', KEY, '-out', CERT,
                '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost'], check=True, capture_output=True)
with open(BOTH, 'w') as f:
    f.write(open(CERT).read() + open(KEY).read())
port_file = os.path.join(work, 'port')
mail_server = subprocess.Popen(['php', os.path.join(ROOT, '_tests', 'Fixtures', 'smtp_standin.php'), BOTH, port_file,
                                os.path.join(work, 'delivered'), mailbox], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

router = os.path.join(work, 'router.php')
with open(router, 'w') as f:
    f.write(r"""<?php
// Stands in for SIGNula's clean-URL rules
$root = %s;
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (is_dir($root . $path) && is_file($root . $path . '/index.php')) { require $root . $path . '/index.php'; return true; }
if (is_file($root . $path . '.php')) { require $root . $path . '.php'; return true; }
return false;
""" % json.dumps(WEB + '/public_html'))
server_log, ERRORS = os.path.join(work, 'server.log'), os.path.join(work, 'php-errors.log')
server = subprocess.Popen(
    ['php', '-d', 'sendmail_path=/bin/true', '-d', 'display_errors=0', '-d', 'log_errors=1',
     '-d', 'error_log=' + ERRORS, '-d', 'session.save_path=' + sessions, '-S', '127.0.0.1:8298',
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

def sql(query, *args):
    php("Database::query($argv[1], array_slice($argv, 2), str_repeat('s', $argc - 2)); echo 'ok';", query, *args)

def rows(query, *args):
    return json.loads(php("echo json_encode(Database::fetchAll($argv[1], array_slice($argv, 2), "
                          "str_repeat('s', $argc - 2)));", query, *args))

def setting(key, value):
    sql('INSERT INTO tblSettings (settingCategory, settingKey, settingValue) VALUES (?, ?, ?) '
        'ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)', key.split('.')[0], key, value)

def switch():
    found = rows('SELECT settingValue FROM tblSettings WHERE settingKey = ?', SWITCH)
    return found[0]['settingValue'] if found else None

def reset_limits():
    sql('DELETE FROM tblRateLimits')

class Forms(HTMLParser):
    def __init__(self, text):
        super().__init__(); self.forms = []; self.cur = None; self.feed(text)
    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form': self.cur = {'action': a.get('action', '')}; self.forms.append(self.cur)
        elif self.cur is not None and tag == 'input' and a.get('name'):
            if a.get('type') not in ('checkbox', 'radio') or 'checked' in a:
                self.cur[a['name']] = a.get('value', '')

def form_with(page, field, value=None):
    for f in Forms(page.text).forms:
        if field in f and (value is None or f[field] == value):
            return dict(f)
    raise RuntimeError('no form with %s=%s: %s %s' % (field, value, page.status_code, page.text[-800:]))

def browser():
    s = requests.Session(); s.trust_env = False
    s.headers['User-Agent'] = 'Mozilla/5.0 (X11; Linux x86_64) rule-e2e'
    return s

def get(s, path):
    return s.get(BASE + path, allow_redirects=False)

def post(s, path, data):
    data = {k: v for k, v in data.items() if k != 'action' or v not in ('', '/register', '/login', '/age-check')}
    return s.post(BASE + path, data=data, allow_redirects=False)

today = datetime.date.today()
def born(years):
    d = today - datetime.timedelta(days=200)
    return '%04d-%02d-%02d' % (d.year - years, d.month, min(d.day, 28))

def age_check(s, birth, country=None):
    """Fill in both steps and return the reply to "yes" """
    first = post(s, '/age-check', dict(form_with(get(s, '/age-check'), 'birth_date'), birth_date=birth))
    data = dict(Forms(first.text).forms[0], answer='yes')
    if country is not None:
        data['country'] = country
    return post(s, '/age-check', data)

def register(s, name):
    reset_limits()
    form = form_with(get(s, '/register'), 'password')
    time.sleep(3.5)  # the sign-up form refuses instant posts
    form.update(email=name + '@form.example', username=name, password=PASSWORD, confirm_password=PASSWORD, agree_terms='on')
    return post(s, '/register', form)

def usable(name):
    sql("UPDATE tblUsers SET accountStatus = 'active', emailVerified = 1 WHERE username = ?", name)

def sign_in(name):
    reset_limits()
    s = browser()
    form = form_with(get(s, '/login'), 'password')
    time.sleep(3.5)
    r = post(s, '/login', dict(form, identifier=name + '@form.example', password=PASSWORD))
    assert r.status_code == 302 and 'login' not in r.headers['Location'], (r.status_code, r.headers, r.text[-500:])
    return s

def account(name):
    found = rows('SELECT userID, ageStatus, childUntil, parentUntil, deletionReason, deletionScheduledFor '
                 'FROM tblUsers WHERE username = ?', name)
    return found[0] if found else None

def cli(path, *php_options):
    env = dict(os.environ, ENVIRONMENT='development')
    return subprocess.run(['php', *php_options, os.path.join(WEB, path)], env=env, capture_output=True, text=True)

def send_queue():
    return cli('_scripts/process_email_queue.php', '-d', 'openssl.cafile=' + CERT)

def mail(to):
    """Send what is waiting with the real sender, then read what arrived for `to`"""
    sent = send_queue()
    assert sent.returncode == 0, (sent.returncode, sent.stdout[-800:], sent.stderr[-800:])
    found = []
    for name in sorted(os.listdir(mailbox)):
        with open(os.path.join(mailbox, name), 'rb') as f:
            m = email.message_from_binary_file(f, policy=policy.default)
        if to in str(m['To']):
            found.append(m.get_body(preferencelist=('plain',)).get_content())
    return found

def admin_page(s):
    return get(s, '/admin/age-rule')

def press(s, action, **extra):
    page = admin_page(s)
    form = {'csrf_token': re.search(r'name="csrf_token" value="([^"]+)"', page.text).group(1), 'action': action}
    form.update(extra)
    return s.post(BASE + '/admin/age-rule', data=form, allow_redirects=False)

def states(page):
    return dict((title.strip(), state) for state, title in
                re.findall(r'data-state="(\w+)">\s*<span[^>]*>[^<]*</span>\s*<strong>(.*?)</strong>', page.text, re.S))

def approve(parent, parent_email, agree=True):
    link = re.search(r'token=([0-9a-f]{64})', mail(parent_email)[-1]).group(1)
    page = parent.get(BASE + '/parent-approval?token=' + link, allow_redirects=False)
    form = form_with(page, 'csrf_token')
    for f in Forms(page.text).forms:
        if f.get('action') == 'approve':
            form = dict(f)
    return link, parent.post(BASE + '/parent-approval', data=dict(form, agree='yes'), allow_redirects=False)

def parent_press(parent, link, action):
    page = parent.get(BASE + '/parent-approval?token=' + link, allow_redirects=False)
    form = next(dict(f) for f in Forms(page.text).forms if f.get('action') == action)
    return parent.post(BASE + '/parent-approval', data=form, allow_redirects=False)

try:
    for _ in range(100):
        if os.path.exists(port_file): break
        time.sleep(0.1)
    time.sleep(1)

    # -------------------------------------------- a database as deploying leaves it
    sql("DELETE FROM tblSettings WHERE settingKey LIKE 'cron.last_run.%' OR settingKey LIKE 'email.smtp.%'")
    sql("DELETE FROM tblSettings WHERE settingKey IN ('email.provider', 'compliance.cron.secret_token')")
    sql('DELETE FROM tblEmailQueue')
    sql('DELETE FROM tblSettings WHERE settingKey = ?', SWITCH)  # new code, database not updated
    for key, value in {'captcha.enabled': '0', 'url.base': BASE}.items():
        setting(key, value)

    admin, old = 'boss' + RUN, 'old' + RUN
    register(browser(), admin); usable(admin)
    sql('UPDATE tblUsers SET isSuperAdmin = 1 WHERE username = ?', admin)
    register(browser(), old); usable(old)
    check('with no setting at all the rule is off: sign-up asks no age', account(old) and account(old)['ageStatus'] is None, account(old))

    # -------------------------------------------------------------- who may use it
    r = admin_page(browser())
    check('signed out: sent to sign in', r.status_code == 302 and 'login' in r.headers['Location'], (r.status_code, r.headers))
    member = sign_in(old)
    check('an ordinary account is refused', admin_page(member).status_code == 403)
    r = member.post(BASE + '/admin/age-rule', data={'action': 'on', 'confirmed': 'yes'}, allow_redirects=False)
    check('...and cannot post either', r.status_code == 403 and switch() is None, (r.status_code, switch()))

    boss = sign_in(admin)
    r = admin_page(boss)
    s = states(r)
    check('the page says OFF, and lists what stops it',
          r.status_code == 200 and '<strong>OFF</strong>' in r.text and r.headers.get('Cache-Control') == 'no-store'
          and s.get('No mail provider is set up') == 'blocker'
          and [t for t in s if t.startswith('Never run: ')] and len([t for t in s if t.startswith('Never run: ')]) == 3, s)
    check('...what it cannot know is never shown as passed',
          s.get('Which apps are yours') == 'check' and s.get('SAML services and what they receive') == 'check'
          and s.get('Legal points') == 'check' and s.get('Address used in parents&#039; e-mails') == 'check', s)
    r = press(boss, 'on', confirmed='yes')
    check('turning it on is refused while something is missing', 'Not turned on' in r.text and switch() is None, switch())
    setting(SWITCH, '0')

    # the generic settings editor is not a way round the page
    token = re.search(r'name="csrf_token" value="([^"]+)"', admin_page(boss).text).group(1)
    sid = rows('SELECT settingID FROM tblSettings WHERE settingKey = ?', SWITCH)[0]['settingID']
    for body in ({'action': 'update_setting', 'settingID': sid, 'settingValue': '1'},
                 {'action': 'delete_setting', 'settingID': sid},
                 {'action': 'create_setting', 'key': SWITCH.upper(), 'value': '1', 'type': 'boolean',
                  'category': 'privacy'}):
        r = boss.post(BASE + '/admin/api/settings-actions', json=dict(body, csrf_token=token), allow_redirects=False)
        check('the settings editor refuses %s of the switch' % body['action'],
              'its own page' in r.text and switch() == '0', (r.status_code, r.text[:300], switch()))

    # ------------------------------------------------------------ get ready
    for key, value in {'host': 'localhost', 'port': open(port_file).read().strip(), 'encryption': 'ssl', 'username': 'u',
                       'password': 'p', 'from_email': 'noreply@example.org', 'timeout': '10'}.items():
        setting('email.smtp.' + key, value)
    setting('email.provider', 'smtp')
    setting('compliance.cron.secret_token', TOKEN)
    # load.sh-style test databases have the migrations run but not recorded
    php("require_once %s; $c = Database::getConnection(); $p = DatabaseUpdates::pending($c);"
        "if ($p) { DatabaseUpdates::markApplied($c, end($p), 'e2e'); } echo 'ok';" % json.dumps(WEB + '/_backend/DatabaseUpdates.php'))
    php("OAuthClientManager::registerClient(null, $argv[1], 'confidential', ['https://rp.example/cb'], ['openid']);"
        "SamlServiceProviderManager::registerServiceProvider(null, 'https://sp' . $argv[2] . '.example/m', 'SP ' . $argv[2],"
        " ['https://sp' . $argv[2] . '.example/acs']); echo 'ok';", 'App ' + RUN, RUN)
    sql('DELETE FROM tblEmailQueue')
    r = send_queue()
    check('the queue sender runs', r.returncode == 0, (r.returncode, r.stdout[-600:], r.stderr[-600:]))
    r = cli('public_html/cron/maintenance.php')
    check('the tidy-up job runs', 'age_rule' not in r.stderr, (r.returncode, r.stdout[-600:], r.stderr[-600:]))
    r = browser().get(BASE + '/cron/compliance?token=' + TOKEN)
    check('the privacy job runs', r.status_code == 200, (r.status_code, r.text[:400]))
    s = states(admin_page(boss))
    check('with the jobs run and a provider set up, nothing blocks', 'blocker' not in s.values()
          and len([t for t in s if t.startswith('Running: ')]) == 3
          and [t for t in s if t.lower() == 'mail provider filled in: smtp'], s)
    r = admin_page(boss)
    check('the apps and SAML services are named with their mark', 'App ' + RUN in r.text and 'SP ' + RUN in r.text
          and 'Not marked: ' in r.text, r.text[-1500:])
    sql("UPDATE tblSettings SET settingValue = '2020-01-01 00:00:00' WHERE settingKey = 'cron.last_run.maintenance'")
    s = states(admin_page(boss))
    check('a job that stopped running blocks again',
          s.get('Not run recently: Tidy-up (cron/maintenance.php)') == 'blocker', s)
    cli('public_html/cron/maintenance.php')

    r = boss.post(BASE + '/admin/age-rule', data={'action': 'on', 'confirmed': 'yes', 'csrf_token': 'wrong'}, allow_redirects=False)
    check('a forged post changes nothing', 'security token' in r.text and switch() == '0')
    r = press(boss, 'on')
    check('without ticking "I have checked" it stays off', 'Tick the box' in r.text and switch() == '0', switch())
    r = press(boss, 'on', confirmed='yes')
    check('turned on', 'The age rule is now on.' in r.text and '<strong>ON</strong>' in r.text and switch() == '1',
          (switch(), r.text[-600:]))
    logged = rows("SELECT action, adminLevel FROM tblAdminAuditLog WHERE action = 'age_rule_on'")
    check('...and written down with who did it', logged and logged[-1]['adminLevel'] == 'super-admin'
          and rows("SELECT userID FROM tblActivityLog WHERE activityType = 'age_rule_on'"), logged)

    r = admin_page(boss)
    check('the administrator is asked their own age once', r.status_code == 302 and r.headers['Location'].startswith('/age-check'), r.headers)
    age_check(boss, born(45))
    check('...and then gets back in', admin_page(boss).status_code == 200)

    # ------------------------------------------------------------------ the rule
    a = browser()
    check('sign-up asks the age first', get(a, '/register').headers.get('Location') == '/age-check')
    age_check(a, born(30)); register(a, 'ad' + RUN)
    check('an adult', account('ad' + RUN)['ageStatus'] == 'adult', account('ad' + RUN))

    k = browser()
    r = age_check(k, born(10), 'GB')
    check('under 13: refused', 'cannot create an account' in r.text and get(k, '/register').headers.get('Location') == '/age-check')

    u = browser()
    age_check(u, born(13), 'GB'); register(u, 'uk' + RUN)
    check('a UK 13 year old needs no parent', account('uk' + RUN) and account('uk' + RUN)['ageStatus'] == 'child'
          and account('uk' + RUN)['parentUntil'] is None, account('uk' + RUN))

    mum = 'mum%s@family.example' % RUN
    g = browser()
    r = age_check(g, born(14), 'DE')
    check('a German 14 year old needs a parent', 'name="parent_email"' in r.text and get(g, '/register').headers.get('Location') == '/age-check')
    r = post(g, '/age-check', dict(form_with(r, 'parent_email'), parent_email=mum))
    check('the request reaches the parent\'s mailbox', len(mail(mum)) == 1, mail(mum))
    parent = browser()
    link, r = approve(parent, mum)
    messages = mail(mum)
    check('approval sends the code', 'code to give to the child' in r.text and len(messages) == 2, r.text[-600:])
    code = re.search(r'^([A-Z2-9]{10})\s*$', messages[-1], re.M).group(1)
    g = browser()
    r = age_check(g, born(14), 'DE')
    r = post(g, '/age-check', dict(form_with(r, 'parent_code'), parent_code=code))
    check('the code leads to sign-up', r.headers.get('Location') == '/register', (r.status_code, r.headers, r.text[-600:]))
    register(g, 'de' + RUN); usable('de' + RUN)
    child = account('de' + RUN)
    check('an approved child account', child and child['ageStatus'] == 'child' and child['parentUntil'], child)
    messages = mail(mum)
    check('the parent is told it now exists', len(messages) == 3 and 'now been created' in messages[-1], messages[-1:])
    newer = re.search(r'token=([0-9a-f]{64})', messages[-1]).group(1)
    r = parent_press(parent, newer, 'withdraw')
    check('withdrawal', account('de' + RUN)['ageStatus'] == 'withdrawn', (account('de' + RUN), r.text[-600:]))
    check('...confirmed by e-mail', len(mail(mum)) == 4)

    # ------------------------------------------------------------ made before
    m = sign_in(old)
    r = get(m, '/settings/privacy')
    r2 = get(m, '/dashboard')
    check('an account made before the rule is asked on its next page',
          r2.status_code == 302 and '/age-check' in r2.headers['Location'], (r.status_code, r2.status_code, r2.headers))
    age_check(m, born(40))
    check('...answers, and carries on', account(old)['ageStatus'] == 'adult' and get(m, '/register').headers.get('Location', '').find('/age-check') < 0,
          account(old))

    # ------------------------------------------------------------------- off
    young = 'wait' + RUN
    setting(SWITCH, '0'); register(browser(), young); usable(young); setting(SWITCH, '1')
    w = sign_in(young)
    age_check(w, born(14), 'DE')
    check('an existing 14 year old waits, with a deletion date',
          account(young)['ageStatus'] == 'waiting_parent' and account(young)['deletionScheduledFor'], account(young))
    r = admin_page(boss)
    check('the page says how many have a deletion date', re.search(r'<strong>1</strong> account\(s\) have a deletion date', r.text), r.text[-900:])
    r = press(boss, 'off')
    check('turned off', 'The age rule is now off.' in r.text and switch() == '0'
          and rows("SELECT auditID FROM tblAdminAuditLog WHERE action = 'age_rule_off'"), switch())
    n = browser()
    check('sign-up asks no age again', get(n, '/register').status_code == 200)
    register(n, 'after' + RUN)
    check('...and records none', account('after' + RUN)['ageStatus'] is None, account('after' + RUN))
    check('the waiting account is no longer held', get(w, '/dashboard').headers.get('Location', '').find('/age-check') < 0,
          get(w, '/dashboard').headers)
    after = account(young)
    check('...but keeps its answer and its deletion date (the go-live guide says so)',
          after['ageStatus'] == 'waiting_parent' and after['deletionScheduledFor'], after)

    with open(server_log) as f:
        log = f.read() + (open(ERRORS).read() if os.path.exists(ERRORS) else '')
    check('no PHP fatal error or warning from the admin page', 'Fatal error' not in log
          and not re.search(r'(Warning|Notice|Deprecated):[^\n]*(age-rule|AgeRuleSwitch|CronRuns)', log), log[-900:])
finally:
    server.terminate(); server.wait()
    mail_server.terminate(); mail_server.wait()
    setting(SWITCH, '0')
    shutil.rmtree(work, ignore_errors=True)

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
