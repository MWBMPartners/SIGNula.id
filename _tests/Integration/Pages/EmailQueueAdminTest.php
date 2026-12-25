<?php
/**
 * 🧪 #192: the admin queue actions and the dashboard figures.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class EmailQueueAdminTest extends PageTestCase
{
    private function action(array $fields): array
    {
        // The endpoint takes JSON
        $response = $this->http('POST', '/admin/api/email-queue-actions', json_encode($fields),
            ['Content-Type: application/json']);

        return json_decode($response['body'], true) ?? ['success' => false, 'message' => $response['body']];
    }

    private function queued(string $status): int
    {
        return $this->insertRecord('tblEmailQueue', [
            'recipientEmail' => 'a@example.org', 'subject' => 's', 'bodyHTML' => 'h', 'bodyText' => 't',
            'fromEmail' => 'noreply@example.org', 'status' => $status, 'attemptCount' => 3,
        ]);
    }

    private function row(int $id): array
    {
        return $this->sql('SELECT * FROM tblEmailQueue WHERE emailID = ?', [$id])[0];
    }

    public function testRetryCancelAndDashboard(): void
    {
        $this->sql('DELETE FROM tblEmailQueue');
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);

        // The figures with nothing sent today
        $page = $this->http('GET', '/admin/email-dashboard');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('Clicks Today', $page['body']);
        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Deprecated|Warning)\b.*on line/', $page['body']);

        $failed = $this->queued('failed');
        $pending = $this->queued('pending');

        $retry = $this->action(['action' => 'retry_failed']);
        $this->assertTrue($retry['success'], $retry['message']);
        $this->assertSame(1, $retry['data']['requeued']);
        $this->assertSame(['pending', 0], [$this->row($failed)['status'], (int) $this->row($failed)['attemptCount']]);

        $cancel = $this->action(['action' => 'cancel_email', 'queue_id' => $pending]);
        $this->assertTrue($cancel['success'], $cancel['message']);
        $this->assertSame('cancelled', $this->row($pending)['status']);

        $this->sql('DELETE FROM tblEmailQueue');
    }
}
