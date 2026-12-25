<?php
/**
 * 🧪 Nothing creates an account without the age rule (#170).
 *
 * Reads the source: every place under web/ that inserts into tblUsers is listed
 * here, and each must ask AgeGate::forNewAccount() before it inserts. A new one
 * fails this test until it asks too.
 *
 * @package SIGNula\Tests\Unit\Compliance
 */

namespace SIGNula\Tests\Unit\Compliance;

use SIGNula\Tests\TestCase;

class AccountCreationGateTest extends TestCase
{
    /** file => number of inserts */
    private const WITH_GATE = [
        'private_html/auth/Auth.php' => 1,
        'public_html/oauth/callback.php' => 1,
    ];

    /** The web installer makes the first administrator, before anybody can sign up */
    private const INSTALLER = ['public_html/install/index.php' => 2];

    private const INSERT = '/\b(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO\s+`?tblUsers\b|->insert\(\s*[\'"]tblUsers[\'"]/i';

    public function testEveryInsertIntoUsersAsksTheAgeRuleFirst(): void
    {
        $web = PROJECT_ROOT . DIRECTORY_SEPARATOR . 'web';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $count = preg_match_all(self::INSERT, (string) file_get_contents($file->getPathname()));
            if ($count > 0) {
                $found[str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($web) + 1))] = $count;
            }
        }
        ksort($found);
        $expected = self::WITH_GATE + self::INSTALLER;
        ksort($expected);

        $this->assertSame($expected, $found, 'A new place creates accounts: it must ask AgeGate::forNewAccount()');

        foreach (array_keys(self::WITH_GATE) as $path) {
            $source = (string) file_get_contents($web . '/' . $path);
            preg_match(self::INSERT, $source, $m, PREG_OFFSET_CAPTURE);
            $asked = strpos($source, '$age = AgeGate::forNewAccount();');
            $this->assertNotFalse($asked, $path);
            $this->assertLessThan($m[0][1], $asked, $path);
            $this->assertMatchesRegularExpression('/\$age === null\)/', $source, $path);
            $this->assertStringContainsString('SET ageStatus = ?, childUntil = ?', $source, $path);
        }
    }
}
