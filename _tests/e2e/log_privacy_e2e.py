#!/usr/bin/env python3
"""
What is written to the logs (#186): real forms are posted over HTTP, faults are
forced along the way, then the log tables and log files are searched for what
was typed. Also the error log clear-out, and no browscap warning.

Needs, on a throwaway machine: a database holding every migration (DB_*
environment variables), ENCRYPTION_KEY, mysqldump (or MYSQLDUMP=path) and
Python "requests". It adds and removes a trigger. Never run it on a live copy.

Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
"""
import json, os, re, secrets, shutil, subprocess, sys, tempfile, time
from html.parser import HTMLParser
import requests

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
BASE = 'http://127.0.0.1:8297'
RUN = secrets.token_hex(3)
for name in ('http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'):
    os.environ.pop(name, None)

# Things somebody types or sends; none may appear in any log
EMAIL = 'quill%s@canary.example' % RUN
USER = 'quilluser%s' % RUN
NAME = 'Zebedee Quillfeather'
PASSWORD = 'Canary-Pass-%s-9!' % RUN
TOKEN = secrets.token_hex(24)
BEARER = 'canarybearer' + secrets.token_hex(12)
COOKIE = 'canarycookie' + secrets.token_hex(8)
APIKEY = 'canarykey' + secrets.token_hex(8)
BIRTH = '1987-04-23'
CODE = '839201'
SECRET = [EMAIL, EMAIL.replace('@', '%40'), USER, NAME, 'Quillfeather', PASSWORD, TOKEN, BEARER, COOKIE, APIKEY, BIRTH, CODE]

passed = failed = 0
def check(name, ok, info=''):
    global passed, failed
    if ok: passed += 1; print('ok  ', name)
    else: failed += 1; print('FAIL', name, str(info)[:900])

work = tempfile.mkdtemp(prefix='signula_log_e2e_')
sessions = os.path.join(work, 'sessions'); os.mkdir(sessions)
LOGS = os.path.join(WEB, '_private', 'logs')
router = os.path.join(work, 'router.php')
with open(router, 'w') as f:
    f.write(r"""<?php
$root = %s;
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (str_starts_with($path, '/api/')) { $_SERVER['SCRIPT_NAME'] = '/api/v1/index.php'; require $root . '/api/v1/index.php'; return true; }
if (is_dir($root . $path) && is_file($root . $path . '/index.php')) { require $root . $path . '/index.php'; return true; }
if (is_file($root . $path . '.php')) { require $root . $path . '.php'; return true; }
return false;
""" % json.dumps(WEB + '/public_html'))

def log_sizes():
    out = {}
    for base, _, names in os.walk(LOGS):
        for n in names:
            p = os.path.join(base, n); out[p] = os.path.getsize(p)
    return out
before = log_sizes()
server_log = os.path.join(work, 'server.log')
ERRORS = os.path.join(work, 'php-errors.log')
server = subprocess.Popen(
    ['php', '-d', 'sendmail_path=/bin/true', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'browscap=',
     '-d', 'error_log=' + ERRORS, '-d', 'session.save_path=' + sessions, '-S', '127.0.0.1:8297',
     '-t', WEB + '/public_html', router],
    stdout=open(server_log, 'w'), stderr=subprocess.STDOUT)

def mysql(sql):
    env = dict(os.environ, MYSQL_PWD=os.environ.get('DB_PASS', ''))
    binary = os.environ.get('MYSQL', os.environ.get('MYSQLDUMP', 'mysqldump').replace('mysqldump', 'mysql'))
    r = subprocess.run([binary, '-h', os.environ['DB_HOST'], '-P', os.environ.get('DB_PORT', '3306'), '-u', os.environ['DB_USER'],
                        '--batch', '--skip-column-names', '--raw', '--default-character-set=utf8mb4', os.environ['DB_NAME'], '-e', sql],
                       env=env, capture_output=True, text=True, errors='replace')
    if r.returncode != 0: raise RuntimeError(r.stderr)
    return r.stdout.strip()

def logged():
    """Every row of the log tables, and everything added to the log files"""
    text = []
    for table in ('tblErrorLog', 'tblActivityLog', 'tblAdminAuditLog', 'tblSecurityAlerts'):
        cols = mysql("SELECT GROUP_CONCAT(CONCAT('`', COLUMN_NAME, '`')) FROM information_schema.COLUMNS "
                     "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'" % table)
        text.append(mysql("SELECT CONCAT_WS(' | ', %s) FROM %s" % (cols, table)))
    for path, size in log_sizes().items():
        with open(path, 'rb') as f:
            f.seek(before.get(path, 0)); text.append(f.read().decode(errors='replace'))
    for path in (ERRORS,):
        if os.path.exists(path):
            with open(path, errors='replace') as f: text.append(f.read())
    return '\n'.join(text)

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
    s.headers.update({'User-Agent': 'Mozilla/5.0 log-e2e', 'Referer': BASE + '/from?email=%s&token=%s' % (EMAIL, TOKEN),
                      'Authorization': 'Bearer ' + BEARER, 'X-API-Key': APIKEY, 'X-Forwarded-For': '203.0.113.77'})
    s.cookies.set('canary', COOKIE)
    return s

QUERY = '?email=%s&token=%s&code=%s&dob=%s' % (EMAIL, TOKEN, CODE, BIRTH)
FIELDS = {'email': EMAIL, 'identifier': EMAIL, 'username': USER, 'password': PASSWORD, 'confirm_password': PASSWORD,
          'display_name': NAME, 'first_name': 'Zebedee', 'last_name': 'Quillfeather', 'token': TOKEN, 'code': CODE,
          'birth_date': BIRTH, 'agree_terms': 'on', 'subject': 'hello', 'message': NAME}

def submit(path, extra=None, wait=0):
    s = browser()
    page = s.get(BASE + path + QUERY, allow_redirects=False)
    forms = [f for f in Forms(page.text).forms if 'csrf_token' in f] or Forms(page.text).forms
    data = dict(forms[-1] if forms else {}, **FIELDS)
    data.update({k: v for k, v in (forms[-1] if forms else {}).items() if 'csrf' in k or k == 'action'})
    data.update(extra or {})
    time.sleep(wait)
    mysql('DELETE FROM tblRateLimits')
    return page, s.post(BASE + path + QUERY, data=data, allow_redirects=False)

try:
    time.sleep(0.5)
    mysql('DELETE FROM tblErrorLog'); mysql('DELETE FROM tblActivityLog'); mysql('DELETE FROM tblRateLimits')
    mysql('DELETE FROM tblSecurityAlerts')

    # ---- ordinary use: an account is made, sign-in fails and works, links are asked for
    page, r = submit('/register', wait=3.5)
    check('the sign-up form made an account', mysql("SELECT COUNT(*) FROM tblUsers WHERE email = '%s'" % EMAIL) == '1',
          (page.status_code, r.status_code, r.text[-600:]))
    mysql("UPDATE tblUsers SET emailVerified = 1, accountStatus = 'active' WHERE email = '%s'" % EMAIL)
    submit('/login', {'password': PASSWORD + 'wrong'})
    submit('/login')
    submit('/forgot-password')
    submit('/reset-password')
    submit('/resend-verification')
    for path, body in (('/api/v1/auth/login', {'email': EMAIL, 'password': PASSWORD + 'x'}),
                       ('/api/v1/auth/forgot-password', {'email': EMAIL}),
                       ('/api/v1/auth/reset-password', {'token': TOKEN, 'password': PASSWORD})):
        browser().post(BASE + path + QUERY, json=body)

    # ---- faults, with private values in the messages
    mysql("UPDATE tblEmailTemplates SET isActive = 0")
    submit('/forgot-password')
    mysql("UPDATE tblEmailTemplates SET isActive = 1")
    for table, column in (('tblActivityLog', 'description'), ('tblPasswordResetTokens', 'userID'),
                          ('tblUserSessions', 'userID')):
        mysql('DROP TRIGGER IF EXISTS log_e2e')
        if table == 'tblActivityLog':
            continue
        mysql("CREATE TRIGGER log_e2e BEFORE INSERT ON %s FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = "
              "'Duplicate entry ''%s'' for key ''k''; token=%s born %s'" % (table, NAME, TOKEN, BIRTH))
        submit('/forgot-password'); submit('/login')
        mysql('DROP TRIGGER log_e2e')
    mysql("CREATE TRIGGER log_e2e BEFORE INSERT ON tblUsers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = "
          "'refused %s password=%s'" % (EMAIL, PASSWORD))
    submit('/register', {'email': 'two' + EMAIL, 'username': 'two' + USER}, wait=3.5)
    mysql('DROP TRIGGER log_e2e')
    # arrays where text is expected: PHP warnings and type errors
    for path in ('/login', '/forgot-password', '/register'):
        browser().post(BASE + path + QUERY, data={'email[]': EMAIL, 'password[]': PASSWORD, 'identifier[]': EMAIL,
                                                  'username[]': USER, 'csrf_token[]': TOKEN})

    # ---- a security alert raised while the request holds private values
    alert = ('define("SIGNULA_INIT", true); $_SERVER["REQUEST_URI"] = "/reset-password?token=%s&email=%s"; '
             '$_SERVER["HTTP_USER_AGENT"] = "bot (%s)"; require "%s/_config/config.php"; '
             'var_dump(SecurityAlertManager::create("session_hijack", "low", "mail %s", ["email" => "%s"], null, "203.0.113.77"));'
             % (TOKEN, EMAIL, EMAIL, WEB, EMAIL, EMAIL))
    r = subprocess.run(['php', '-r', alert], capture_output=True, text=True)
    check('a security alert was stored', mysql('SELECT COUNT(*) FROM tblSecurityAlerts') != '0', r.stdout + r.stderr)

    # ---- what was written
    text = logged()
    errors = int(mysql('SELECT COUNT(*) FROM tblErrorLog'))
    activity = int(mysql('SELECT COUNT(*) FROM tblActivityLog'))
    check('faults and activity really were logged', errors > 0 and activity > 0, (errors, activity))
    for value in SECRET:
        at = text.find(value)
        check('not in any log: %s' % value[:18], at < 0, text[max(0, at - 300):at + 100])
    check('field names are kept', '"password":"[removed]"' in text.replace(' ', ''), text[:900])
    check('the error log shortens the address',
          mysql("SELECT COUNT(*) FROM tblErrorLog WHERE ipAddress NOT LIKE '%.0'") == '0')
    check('no browscap warning', 'get_browser' not in text)
    lines = []
    for path in log_sizes():
        if os.path.basename(path).startswith(('php_errors-', 'database_errors-')):
            with open(path, 'rb') as f:
                f.seek(before.get(path, 0)); lines += f.read().decode(errors='replace').splitlines()
    ours = [l for l in lines if l.startswith('[')]
    check('dated log files keep the date and time of each entry',
          ours and all(re.match(r'\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] |\[\d\d-\w{3}-\d{4} \d\d:\d\d:\d\d', l) for l in ours),
          [l for l in ours][:5])

    # ---- the clear-out: old rows go, rows from before the rule do not
    mysql('DELETE FROM tblErrorLog')
    mysql("UPDATE tblSettings SET settingValue = DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 500 DAY, '%Y-%m-%d %H:%i:%s') "
          "WHERE settingKey = 'logs.error.retention_from'")
    for label, days in (('before-rule', 600), ('old', 400), ('recent', 300)):
        mysql("INSERT INTO tblErrorLog (errorType, errorMessage, createdAt) VALUES ('%s', 'x', UTC_TIMESTAMP() - INTERVAL %d DAY)"
              % (label, days))
    def tidy():
        r = subprocess.run(['php', os.path.join(WEB, 'public_html', 'cron', 'maintenance.php')], capture_output=True, text=True)
        assert 'cleanup_error_log' not in r.stderr, r.stderr
        return mysql("SELECT GROUP_CONCAT(errorType ORDER BY errorType) FROM tblErrorLog WHERE errorType IN ('before-rule','old','recent')")
    check('cron deletes rows older than a year, written since the rule', tidy() == 'before-rule,recent', tidy())
    mysql("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'logs.error.retention_days'")
    check('0 days keeps everything', tidy() == 'before-rule,recent')
    mysql("UPDATE tblSettings SET settingValue = '365' WHERE settingKey = 'logs.error.retention_days'")
    mysql("UPDATE tblSettings SET settingValue = '' WHERE settingKey = 'logs.error.retention_from'")
    mysql("INSERT INTO tblErrorLog (errorType, errorMessage, createdAt) VALUES ('old', 'x', UTC_TIMESTAMP() - INTERVAL 400 DAY)")
    check('with no start date nothing is deleted', tidy() == 'before-rule,old,recent', tidy())
finally:
    server.terminate()
    try:
        mysql('DROP TRIGGER IF EXISTS log_e2e')
        mysql("UPDATE tblEmailTemplates SET isActive = 1")
    finally:
        if failed: print('logs kept in', work)
        else: shutil.rmtree(work, ignore_errors=True)

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
