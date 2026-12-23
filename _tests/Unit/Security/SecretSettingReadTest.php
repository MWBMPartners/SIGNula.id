<?php
/**
 * 🧪 A secret setting is decrypted once
 *
 * getSetting() already returns secret settings decrypted. Decrypting the result
 * again fails, which left email sending and the payment providers unusable.
 *
 * @package SIGNula\Tests\Unit\Security
 */

namespace SIGNula\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

requireSource('private_html/security/SecurityUtils.php');

final class SecretSettingReadTest extends TestCase
{
    protected function setUp(): void
    {
        clearTestSettings();
    }

    protected function tearDown(): void
    {
        clearTestSettings();
    }

    public function testNoCodeDecryptsWhatGetSettingReturned(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            PROJECT_ROOT . '/web', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            preg_match_all('/(\$\w+)\s*=\s*(?:\(string\)\s*)?getSetting\(/', $code, $assigned);
            $arguments = array_map(static fn ($v) => preg_quote($v, '/') . '\b', array_unique($assigned[1]));
            $arguments[] = 'getSetting\(';
            if (preg_match('/SecurityUtils::decrypt\(\s*(?:\(string\)\s*)?(?:' . implode('|', $arguments) . ')/', $code)) {
                $found[] = substr($file->getPathname(), strlen(PROJECT_ROOT) + 1);
            }
        }

        sort($found);
        $this->assertSame([], $found);
    }

    /** @return array<string, array{string, array<string,string>}> */
    public static function emailProviders(): array
    {
        return [
            'SMTP' => ['SMTPEmailProvider', ['email.smtp.host' => 'smtp.example.test', 'email.smtp.port' => '587',
                'email.smtp.username' => 'u', 'email.smtp.password' => 'p', 'email.smtp.from_email' => 'a@example.test']],
            'Microsoft Graph' => ['MicrosoftGraphEmailProvider', ['email.microsoft.tenant_id' => 't',
                'email.microsoft.client_id' => 'c', 'email.microsoft.client_secret' => 's',
                'email.microsoft.from_email' => 'a@example.test']],
            'Mailgun' => ['MailgunEmailProvider', ['email.mailgun.api_key' => 'k', 'email.mailgun.domain' => 'd',
                'email.mailgun.from_email' => 'a@example.test']],
            'Postmark' => ['PostmarkEmailProvider', ['email.postmark.api_token' => 'k',
                'email.postmark.from_email' => 'a@example.test']],
            'Amazon SES' => ['AmazonSESEmailProvider', ['email.ses.access_key' => 'a', 'email.ses.secret_key' => 's',
                'email.ses.from_email' => 'a@example.test']],
            'SendGrid' => ['SendGridEmailProvider', ['email.sendgrid.api_key' => 'k',
                'email.sendgrid.from_email' => 'a@example.test']],
            'Gmail' => ['GmailAPIEmailProvider', ['email.gmail.from_email' => 'a@example.test',
                'email.gmail.service_account_json' => '{"private_key":"k","client_email":"s@example.test"}']],
        ];
    }

    #[DataProvider('emailProviders')]
    public function testAnEmailProviderAcceptsItsSecret(string $class, array $settings): void
    {
        requireSource("private_html/email/providers/{$class}.php");
        foreach ($settings as $key => $value) {
            setTestSetting($key, $value);
        }

        $this->assertTrue((new $class())->isConfigured());
    }
}
