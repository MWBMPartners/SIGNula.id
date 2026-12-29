#!/usr/bin/env python3
"""
Adding, using and removing a passkey in a real browser.

Needs, all on a throwaway machine: a database holding every migration, reachable
through the DB_* environment variables, ENCRYPTION_KEY, and Node with
Playwright and its Chromium (NODE_PATH is found with "npm root -g"). Set
BOOTSTRAP_DIR to Bootstrap's "dist" folder if the machine cannot reach
cdn.jsdelivr.net. It starts its own PHP server, adds a user and changes (then
restores) two settings. Never run it on a live copy.
"""
import json, os, secrets, socket, subprocess, sys, tempfile, time

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')
PASSWORD = 'Correct-Horse-Battery-9!'
EMAIL = 'passkey_%s@example.com' % secrets.token_hex(3)

BOOT = ("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='cli';"
        "require %s;" % json.dumps(WEB + '/_config/config.php'))

# What the browser test asks for between steps (argv[1] is the e-mail address)
ACCOUNT = BOOT + r"""
[$do, $email] = [$argv[2], $argv[1]];
set_exception_handler(static function (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); });
$id = (int) (Database::fetchOne('SELECT userID FROM tblUsers WHERE email = ?', [$email], 's')['userID'] ?? 0);
$set = static fn (string $sql) => Database::query($sql, [$id], 'i');
$setting = static fn (string $k, string $v) => Database::query(
    "INSERT INTO tblSettings (settingKey, settingValue, settingCategory) VALUES (?, ?, 'e2e')
     ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)", [$k, $v], 'ss');
match ($do) {
    'clear-limits' => Database::query('DELETE FROM tblRateLimits'),
    'signed-in-long-ago' => $set("UPDATE tblUserSessions SET createdAt = NOW() - INTERVAL 1 HOUR WHERE userID = ?"),
    'suspend' => $set("UPDATE tblUsers SET accountStatus = 'suspended' WHERE userID = ?"),
    'restore' => $set("UPDATE tblUsers SET accountStatus = 'active' WHERE userID = ?"),
    'mfa' => $set("INSERT INTO tblUserMFA (userID, mfaType, mfaEnabled, isVerified) VALUES (?, 'totp', 1, 1)"),
    'no-mfa' => $set("DELETE FROM tblUserMFA WHERE userID = ?"),
    'unconfirmed' => [$set("UPDATE tblUsers SET emailVerified = 0 WHERE userID = ?"),
        $setting('email_verification.required', '1'), $setting('email_verification.allow_login_unverified', '0')],
    'confirmed' => [$set("UPDATE tblUsers SET emailVerified = 1 WHERE userID = ?"),
        $setting('email_verification.allow_login_unverified', '1')],
};
"""


def php(code, *args):
    r = subprocess.run(['php', '-d', 'sendmail_path=/bin/true', '-r', code, '--', *args], capture_output=True, text=True)
    if r.returncode != 0:
        raise RuntimeError(r.stdout[-1500:] + r.stderr[-800:])
    return r.stdout.strip()


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


port = free_port()
base = 'http://localhost:%d' % port
work = tempfile.mkdtemp(prefix='signula_passkey_e2e_')
script = os.path.join(work, 'account.php')
open(script, 'w').write('<?php\n' + ACCOUNT)

save = BOOT + r"""
$keys = ['site.url', 'auth.webauthn.rp_id', 'email_verification.required', 'email_verification.allow_login_unverified'];
if ($argv[1] === 'set') {
    $before = [];
    foreach ($keys as $k) {
        $before[$k] = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$k], 's')['settingValue'] ?? null;
    }
    echo json_encode($before);
    $new = ['site.url' => $argv[2], 'auth.webauthn.rp_id' => 'localhost'];
} else {
    $new = json_decode($argv[2], true);
}
foreach ($new as $k => $v) {
    $v === null ? Database::query('DELETE FROM tblSettings WHERE settingKey = ?', [$k], 's')
        : Database::query("INSERT INTO tblSettings (settingKey, settingValue, settingCategory) VALUES (?, ?, 'e2e')
            ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)", [$k, $v], 'ss');
}
"""
before = php(save, 'set', base)
php(BOOT + r"""
Database::query("INSERT INTO tblUsers (userUUID, email, username, passwordHash, displayName, accountStatus, emailVerified)
    VALUES (UUID(), ?, ?, ?, 'Passkey Test', 'active', 1)",
    [$argv[1], strstr($argv[1], '@', true), SecurityUtils::hashPassword($argv[2])], 'sss');
""", EMAIL, PASSWORD)

env = dict(os.environ, ENVIRONMENT='development', SIGNULA_TEST_WEB=WEB)
server = subprocess.Popen(['php', '-d', 'sendmail_path=/bin/true', '-S', '127.0.0.1:%d' % port,
                           os.path.join(ROOT, '_tests', 'Fixtures', 'page_router.php')],
                          cwd=WEB + '/public_html', env=env,
                          stdout=open(os.path.join(work, 'server.log'), 'w'), stderr=subprocess.STDOUT)
try:
    time.sleep(1)
    modules = subprocess.run(['npm', 'root', '-g'], capture_output=True, text=True).stdout.strip()
    result = subprocess.run(['node', os.path.join(ROOT, '_tests', 'e2e', 'passkey_browser.js')], timeout=600,
                            env=dict(env, NODE_PATH=modules, BASE=base, EMAIL=EMAIL, PASSWORD=PASSWORD,
                                     ACCOUNT='php %s %s' % (script, EMAIL)))
finally:
    server.terminate()
    php(save, 'restore', before)
print('server log: ' + work + '/server.log')
sys.exit(result.returncode)
