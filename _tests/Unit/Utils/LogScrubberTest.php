<?php
/**
 * 🧼 What may be written to a log (#186)
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Unit\Utils
 */

namespace SIGNula\Tests\Unit\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LogScrubberTest extends TestCase
{
    public static function privateText(): array
    {
        return [
            'e-mail'          => ['No such user jane.doe+x@example.co.uk here', 'jane.doe'],
            'encoded e-mail'  => ['GET /u/jane%40example.com failed', 'jane%40example'],
            'SQL duplicate'   => ["Duplicate entry 'Jane Smith' for key 'tblUsers.uq_name'", 'Jane Smith'],
            'SQL value'       => ["Incorrect datetime value: 'Jane Smith' for column 'x'", 'Jane'],
            'bearer'          => ['sent Bearer abcdEFGH12345678 to it', 'abcdEFGH12345678'],
            'cookie line'     => ["Cookie: PHPSESSID=q1w2e3r4; theme=dark", 'q1w2e3r4'],
            'query'           => ['GET https://x.test/reset?token=s3cretvalue&page=2 failed', 's3cretvalue'],
            'name=value'      => ['failed with password=Hunter2! set', 'Hunter2'],
            'json-like'       => ['reply {"access_token":"ya29abc"}', 'ya29abc'],
            'jwt'             => ['bad eyJhbGciOi.eyJzdWIiOi.sig-nat_ure', 'eyJhbGciOi'],
            'hex token'       => ['link ' . str_repeat('ab12', 16) . ' expired', 'ab12ab12'],
            'base64 token'    => ['key sk_live_51HxYzAbCdEfGh12345678 refused', '51HxYz'],
            'date of birth'   => ['born 1984-03-07 rejected', '1984-03-07'],
            'other date'      => ['born 07/03/1984 rejected', '07/03/1984'],
            'code'            => ['code 482913 did not match', '482913'],
            'phone'           => ['could not text +44 7700 900123', '7700'],
        ];
    }

    #[DataProvider('privateText')]
    public function testTextDropsPrivateValues(string $in, string $gone): void
    {
        $this->assertStringNotContainsString($gone, \LogScrubber::text($in, true));
    }

    public function testTextKeepsWhatFindsAFault(): void
    {
        $text = "Table 'signula.tblEmailQueue' doesn't exist at SamlServiceProviderManager.php line 312 (error 1146, userID=42)";
        $this->assertSame($text, \LogScrubber::text($text, true));
    }

    public function testInvalidTextDoesNotVanishOrLeak(): void
    {
        $out = \LogScrubber::text("bad \xff byte for jane@example.com", true);
        $this->assertStringNotContainsString('jane@', $out);
        $this->assertStringContainsString('byte', $out);
    }

    public function testAddressesAreShortenedOnlyWhenAsked(): void
    {
        $this->assertSame('203.0.113.0', \LogScrubber::ip('203.0.113.77'));
        $this->assertSame('2001:db8:1234::', \LogScrubber::ip('2001:db8:1234:5678:9abc:def0:1:2'));
        $this->assertSame('from 203.0.113.0 and 2001:db8:1::', \LogScrubber::text('from 203.0.113.77 and 2001:db8:1:2::9', true));
        $this->assertSame('from 203.0.113.77', \LogScrubber::text('from 203.0.113.77'));
    }

    public function testUrlKeepsPathAndFieldNames(): void
    {
        $out = \LogScrubber::url('https://u:pw@id.test/invite/0f9a8b7c6d5e4f3a2b1c0d9e/jane@example.com?token=abc123&action=go&jane@example.com=1#frag');
        foreach (['u:pw', '0f9a8b', 'jane@', 'abc123', 'frag'] as $gone) {
            $this->assertStringNotContainsString($gone, $out);
        }
        $this->assertStringContainsString('https://id.test/invite/', $out);
        $this->assertStringContainsString('token=[removed]', $out);
        $this->assertStringContainsString('action=go', $out);
    }

    public function testRequestKeepsNamesNotValues(): void
    {
        $data = \LogScrubber::requestData(
            ['page' => '2', 'q' => 'Jane'],
            ['display_name' => 'Jane Smith', 'action' => 'save', 'items' => ['Jane']],
            ['avatar' => ['name' => 'jane.jpg']]
        );
        $this->assertSame(['page' => '2', 'q' => '[removed]'], $data['GET']);
        $this->assertSame(['display_name' => '[removed]', 'action' => 'save', 'items' => '[removed]'], $data['POST']);
        $this->assertSame(['avatar'], $data['FILES']);
    }

    public function testHeadersKeepNamesAndASafeFewValues(): void
    {
        $headers = \LogScrubber::headers([
            'HTTP_AUTHORIZATION' => 'Bearer abc', 'HTTP_COOKIE' => 'a=b', 'HTTP_X_API_KEY' => 'k',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.77', 'HTTP_REFERER' => 'https://id.test/p?email=j@x.io',
            'HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'ua',
        ]);
        foreach (['AUTHORIZATION', 'COOKIE', 'X-API-KEY', 'X-FORWARDED-FOR'] as $name) {
            $this->assertSame('[removed]', $headers[$name], $name);
        }
        $this->assertSame('https://id.test/p?email=[removed]', $headers['REFERER']);
        $this->assertSame('text/html', $headers['ACCEPT']);
        $this->assertArrayNotHasKey('USER-AGENT', $headers);
    }

    public function testDetailsAreCleanedByKeyName(): void
    {
        $out = \LogScrubber::data([
            'email' => 'j@x.io', 'patronEmail' => 'j@x.io', 'username' => 'jane', 'fullName' => 'Jane Smith',
            'code' => 123456, 'dob' => '1984-03-07', 'note' => 'mail j@x.io',
            'email_id' => 7, 'emailSent' => true, 'tokenID' => 9, 'providerName' => 'SendGrid',
            'ip' => '203.0.113.77', 'nested' => ['password' => 'Hunter2'],
        ]);
        foreach (['j@x.io', 'jane', 'Jane', '123456', '1984', 'Hunter2'] as $gone) {
            $this->assertStringNotContainsString($gone, json_encode($out), $gone);
        }
        $this->assertSame(7, $out['email_id']);
        $this->assertTrue($out['emailSent']);
        $this->assertSame(9, $out['tokenID']);
        $this->assertSame('SendGrid', $out['providerName']);
        $this->assertSame('203.0.113.77', $out['ip']);
        // The admin audit trail keeps the names of things, not addresses
        $this->assertSame(
            ['name' => 'Payroll processing', 'note' => 'ask [email]'],
            \LogScrubber::data(['name' => 'Payroll processing', 'note' => 'ask j@x.io'], false, false)
        );
    }

    public function testUserAgentIsLeftAsSent(): void
    {
        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
        $this->assertSame($ua, \LogScrubber::userAgent($ua));
        $this->assertStringNotContainsString('j@x.io', \LogScrubber::userAgent('bot (j@x.io)'));
    }
}
