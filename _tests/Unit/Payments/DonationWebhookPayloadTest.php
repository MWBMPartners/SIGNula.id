<?php
/**
 * What Ko-fi and Patreon events would tell partners (#170).
 *
 * Read from the source: these events cannot be delivered at present
 * (WebhookManager::dispatch() asks for a column that does not exist), so there
 * is no sent payload to look at. This keeps personal details out of the event
 * data for whenever delivery is repaired.
 *
 * @package SIGNula\Tests\Unit\Payments
 */

declare(strict_types=1);

namespace SIGNula\Tests\Unit\Payments;

use SIGNula\Tests\TestCase;

class DonationWebhookPayloadTest extends TestCase
{
    public function testNoNameEmailMessageOrUserNumber(): void
    {
        $found = 0;
        foreach (['KofiProvider', 'PatreonProvider'] as $class) {
            $source = file_get_contents(dirname(__DIR__, 3) . '/web/private_html/payments/' . $class . '.php');
            preg_match_all("/WebhookManager::dispatch\('(payment\.[a-z_.]+)', \[(.*?)\]\);/s", $source, $calls, PREG_SET_ORDER);
            // Every call has a literal list, so none goes unread
            self::assertSame(substr_count($source, 'WebhookManager::dispatch('), count($calls), $class);
            foreach ($calls as [, $event, $data]) {
                self::assertDoesNotMatchRegularExpression(
                    "/'[a-z]*(name|email|message|userid)'\s*=>|\\\$(userID|email|fromName|fullName|patronEmail|message)\b/i",
                    $data,
                    $event
                );
                $found++;
            }
        }
        self::assertSame(7, $found);
    }
}
