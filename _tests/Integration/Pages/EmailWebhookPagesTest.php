<?php
/**
 * 🧪 E-mail provider event addresses: what is accepted, and which message it touches.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class EmailWebhookPagesTest extends PageTestCase
{
    private const KEYS = ['email.sendgrid.webhook_public_key', 'email.mailgun.webhook_signing_key',
        'email.postmark.webhook_password'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            $this->setting($key, '');
        }
    }

    private function send(string $provider, string $body, array $headers = []): int
    {
        return $this->http('POST', "/webhooks/email?provider={$provider}", $body,
            array_merge(['Content-Type: application/json'], $headers))['status'];
    }

    private function queued(string $messageID): int
    {
        return (int) $this->insertRecord('tblEmailQueue', [
            'recipientEmail' => 'someone@example.com', 'subject' => 's', 'bodyText' => 'b', 'fromEmail' => 'from@example.com',
            'status' => 'pending', 'providerMessageID' => $messageID,
        ]);
    }

    private function queueStatus(int $emailID): string
    {
        return (string) $this->value("SELECT status FROM tblEmailQueue WHERE emailID = ?", [$emailID]);
    }

    public function testNothingIsAcceptedWithoutAKey(): void
    {
        $this->assertSame(403, $this->send('sendgrid', '[]'));
        $this->assertSame(403, $this->send('mailgun', '{}'));
        $this->assertSame(403, $this->http('POST', '/webhooks/email?provider=postmark', '{}',
            ['Content-Type: application/json', 'User-Agent: Postmark'])['status']);
        $this->assertSame(403, $this->send('amazon_ses', '{"SignatureVersion":"1","Signature":"x"}'));
        $this->assertSame(403, $this->send('other', '{}'));
    }

    public function testAMessageIsMatchedExactly(): void
    {
        $this->setting('email.postmark.webhook_password', 'a-long-password');
        $auth = ['Authorization: Basic ' . base64_encode('hooks:a-long-password')];
        $emailID = $this->queued('id-' . bin2hex(random_bytes(8)));
        $mine = (string) $this->value("SELECT providerMessageID FROM tblEmailQueue WHERE emailID = ?", [$emailID]);

        $this->assertSame(403, $this->send('postmark', '{}', ['Authorization: Basic ' . base64_encode('hooks:wrong')]));
        foreach (['%', 'id-', '', substr($mine, 0, -1) . '_'] as $other) {
            $body = (string) json_encode(['RecordType' => 'Delivery', 'MessageID' => $other]);
            $this->assertSame(200, $this->send('postmark', $body, $auth));
            $this->assertSame('pending', $this->queueStatus($emailID), "'{$other}' matched");
        }
        $this->assertSame(200, $this->send('postmark',
            (string) json_encode(['RecordType' => 'Delivery', 'MessageID' => $mine]), $auth));
        $this->assertSame('sent', $this->queueStatus($emailID));
    }

    public function testAFailureSaysNothingAboutTheDatabase(): void
    {
        $this->setting('email.postmark.webhook_password', 'a-long-password');
        $this->sql('RENAME TABLE tblEmailQueue TO tblEmailQueue_away');
        try {
            $reply = $this->http('POST', '/webhooks/email?provider=postmark',
                (string) json_encode(['RecordType' => 'Delivery', 'MessageID' => 'x']), ['Content-Type: application/json',
                    'Authorization: Basic ' . base64_encode('hooks:a-long-password')]);
        } finally {
            $this->sql('RENAME TABLE tblEmailQueue_away TO tblEmailQueue');
        }

        $this->assertSame(500, $reply['status']);
        $this->assertStringContainsString('Internal server error', $reply['body']);
        $this->assertStringNotContainsStringIgnoringCase('tblEmail', $reply['body']);
    }

    public function testAPostmarkSpamComplaintStopsFurtherMail(): void
    {
        $this->setting('email.postmark.webhook_password', 'a-long-password');
        $emailID = $this->queued($id = 'pm-' . bin2hex(random_bytes(8)));
        $to = 'complaint_' . bin2hex(random_bytes(6)) . '@example.com';
        $this->sql('UPDATE tblEmailQueue SET recipientEmail = ? WHERE emailID = ?', [$to, $emailID]);

        $this->assertSame(200, $this->send('postmark',
            (string) json_encode(['RecordType' => 'SpamComplaint', 'MessageID' => $id]),
            ['Authorization: Basic ' . base64_encode('hooks:a-long-password')]));

        $this->assertSame(1, (int) $this->value(
            "SELECT COUNT(*) FROM tblEmailTrackingEvents WHERE emailID = ? AND eventType = 'complaint'", [$emailID]));
    }

    /** Every place the handler reads in an event, taken from its own source */
    private function readPaths(): array
    {
        $source = (string) file_get_contents(self::$web . '/private_html/email/EmailWebhookHandler.php');
        preg_match_all('/self::text\(\$(?:event|eventData|message|this->data), ([^)]+)\)/', $source, $found);
        $this->assertDoesNotMatchRegularExpression('/\$(?:event|eventData|message|this->data)\[\'(?!event-data\')/',
            $source, 'an event value is read without text()');

        return array_values(array_unique(array_map(
            static fn (string $list): string => str_replace(["'", ' '], '', $list), $found[1])));
    }

    /** $event with the value at $path, or at each step on the way to it, replaced by wrong shapes */
    private function misshapen(array $event, array $paths): array
    {
        $all = [];
        foreach ($paths as $path) {
            $keys = explode(',', $path);
            for ($depth = 1; $depth <= count($keys); $depth++) {
                foreach ([['a'], ['a' => 'b'], [], true, 7, 1.5, null, 'text', str_repeat('x', 70000)] as $wrong) {
                    $copy = $event;
                    $at = &$copy;
                    foreach (array_slice($keys, 0, $depth) as $key) {
                        if (!is_array($at)) {
                            $at = [];
                        }
                        $at = &$at[$key];
                    }
                    $at = $wrong;
                    unset($at);
                    $all["{$path} at {$depth}: " . substr((string) json_encode($wrong), 0, 20)] = $copy;
                }
            }
        }

        return $all;
    }

    public function testNoShapeOfAnyEventValueIsAServerError(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->setting('email.sendgrid.webhook_public_key',
            preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']));
        $this->setting('email.postmark.webhook_password', 'a-long-password');
        $this->setting('email.mailgun.webhook_signing_key', 'mg-key');

        $id = 'shape-' . bin2hex(random_bytes(8));
        $emailID = $this->queued($id);
        $this->sql('UPDATE tblEmailQueue SET trackingToken = ? WHERE emailID = ?',
            [bin2hex(random_bytes(16)), $emailID]);

        $paths = $this->readPaths();
        foreach (['reason', 'type', 'ip', 'url', 'useragent', 'feedback-type', 'bounce,bouncedRecipients,0,diagnosticCode'] as $known) {
            $this->assertContains($known, $paths);
        }

        $sendgrid = function (array $events) use ($key): array {
            $body = (string) json_encode($events);
            openssl_sign('1700000000' . $body, $signature, $key, OPENSSL_ALGO_SHA256);
            return ['sendgrid', $body, ['X-Twilio-Email-Event-Webhook-Timestamp: 1700000000',
                'X-Twilio-Email-Event-Webhook-Signature: ' . base64_encode($signature)]];
        };
        $time = '1700000000';
        $mailgun = static fn (array $event): array => ['mailgun', (string) json_encode(['event-data' => $event,
            'signature' => ['timestamp' => $time, 'token' => 't',
                'signature' => hash_hmac('sha256', $time . 't', 'mg-key')]]), []];
        $postmark = static fn (array $event): array => ['postmark', (string) json_encode($event),
            ['Authorization: Basic ' . base64_encode('hooks:a-long-password')]];

        foreach (['bounce', 'open', 'click', 'spamreport', 'unsubscribe', 'delivered'] as $type) {
            $event = ['event' => $type, 'sg_message_id' => $id, 'email' => 'x@example.com'];
            foreach (array_chunk($this->misshapen($event, $paths), 100, true) as $chunk) {
                [$provider, $body, $headers] = $sendgrid(array_values($chunk));
                $this->assertSame(200, $this->send($provider, $body, $headers),
                    "sendgrid {$type}: " . implode('; ', array_keys($chunk)));
            }
        }

        $others = [
            'mailgun' => [$mailgun, ['bounce', 'opened', 'clicked', 'complained', 'unsubscribed'],
                static fn (string $type) => ['event' => $type, 'message' => ['headers' => ['message-id' => $id]]]],
            'postmark' => [$postmark, ['Bounce', 'Open', 'Click', 'SpamComplaint', 'SubscriptionChange'],
                static fn (string $type) => ['RecordType' => $type, 'MessageID' => $id]],
        ];
        foreach ($others as $name => [$request, $types, $base]) {
            foreach ($types as $type) {
                foreach ($this->misshapen($base($type), $paths) as $what => $event) {
                    [$provider, $body, $headers] = $request($event);
                    $this->assertSame(200, $this->send($provider, $body, $headers), "{$name} {$type} {$what}");
                }
            }
        }

        // Amazon's messages are refused until their signature is checked
        $this->assertSame(403, $this->send('amazon_ses', '{"Message":["a"]}'));
    }

    public function testSendGridIsCheckedWithItsKeyPair(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        $this->setting('email.sendgrid.webhook_public_key', $public);

        $id = 'sg-' . bin2hex(random_bytes(8));
        $emailID = $this->queued($id);
        $body = (string) json_encode([['event' => 'delivered', 'sg_message_id' => $id . '.filter0001.1.0']]);
        openssl_sign('1700000000' . $body, $signature, $key, OPENSSL_ALGO_SHA256);
        $headers = ['X-Twilio-Email-Event-Webhook-Timestamp: 1700000000',
            'X-Twilio-Email-Event-Webhook-Signature: ' . base64_encode($signature)];

        $this->assertSame(403, $this->send('sendgrid', $body . ' ', $headers));
        $this->assertSame('pending', $this->queueStatus($emailID));
        $this->assertSame(200, $this->send('sendgrid', $body, $headers));
        $this->assertSame('sent', $this->queueStatus($emailID));
    }
}
