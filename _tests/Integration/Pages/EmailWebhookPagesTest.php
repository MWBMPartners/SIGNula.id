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

    public function testValuesOfTheWrongShapeAreIgnoredNotAServerError(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->setting('email.sendgrid.webhook_public_key',
            preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']));
        $body = (string) json_encode([['event' => 'delivered', 'sg_message_id' => ['a']], 'not an event']);
        openssl_sign('1700000000' . $body, $signature, $key, OPENSSL_ALGO_SHA256);

        $this->assertSame(200, $this->send('sendgrid', $body, [
            'X-Twilio-Email-Event-Webhook-Timestamp: 1700000000',
            'X-Twilio-Email-Event-Webhook-Signature: ' . base64_encode($signature)]));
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
