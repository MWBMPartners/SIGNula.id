<?php
/**
 * 🧪 Every page that looks up who is signed in waits for the age check (#170).
 *
 * requireLogin(), Auth::requireAuth() and SessionManager::isLoggedIn() apply it
 * themselves. A page that asks another way must call
 * Auth::stopIfSignInHeld() (which also applies the e-mail confirmation rule,
 * #181) or Auth::requiresAgeCheck(), or be listed here with
 * the reason. Comments are ignored, so naming a function does not count.
 *
 * @package SIGNula\Tests\Unit\Compliance
 */

namespace SIGNula\Tests\Unit\Compliance;

use SIGNula\Tests\TestCase;

class AgeAccessGateTest extends TestCase
{
    /** Deliberately open while the check is due, or nothing to protect */
    private const OPEN = [
        // the check itself
        'age-check.php',
        // signing out
        'logout.php', 'oauth/logout.php', 'saml/slo.php',
        // legal pages, consent and getting a copy of one's data
        'SIGNula.com/legal/consent/index.php', 'SIGNula.com/legal/do-not-sell/index.php',
        'api/v1/consent/index.php', 'api/v1/export/index.php', 'api/v1/export-cloud/index.php',
        'api/v1/export-cloud/callback/google/index.php', 'api/v1/export-cloud/callback/microsoft/index.php',
        // public pages that only change what they show
        'index.php', 'SIGNula.com/blog/post.php', 'SIGNula.com/docs/oidc-quickstart.php',
        'SIGNula.com/docs/oidc-server.php',
        // they send a signed-in person on to a page that checks
        'forgot-password.php', 'reset-password.php', 'auth/passkey-login.php',
        'auth/passwordless-login.php', 'auth/passwordless-request.php',
        // a payment already taken must still be recorded; cancel only logs it
        'checkout/success.php', 'checkout/cancel.php',
        // these three load files that do not exist, so they cannot run
        'SIGNula.id/admin/blog-editor.php', 'SIGNula.id/support/my-tickets.php', 'SIGNula.id/support/ticket.php',
    ];

    private const ASKS_WHO = '/Auth::(isAuthenticated|getCurrentUserID|getCurrentUser)\b|(?<![>:\w])(isLoggedIn|getCurrentUser)\(|\$_SESSION\[[\'"]user_?[Ii][Dd][\'"]\]/';

    private const GATED = '/requireLogin\(|Auth::requireAuth\(|(->|::)isLoggedIn\(|stopIfSignInHeld\(|requiresAgeCheck\(/';

    public function testEveryPageThatAsksWhoIsSignedInIsGated(): void
    {
        $root = PROJECT_ROOT . '/web/public_html';
        $ungated = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                    $code .= $token[1];
                }
            }
            if (preg_match(self::ASKS_WHO, $code) === 1 && preg_match(self::GATED, $code) !== 1) {
                $ungated[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        $this->assertSame([], array_values(array_diff($ungated, self::OPEN)),
            'These ask who is signed in without the age check');
    }
}
