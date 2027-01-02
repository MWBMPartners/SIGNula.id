<?php
/**
 * ============================================================================
 * 🧪 What the price pages say about VAT (#234)
 * ============================================================================
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class VatPagesTest extends PageTestCase
{
    protected function vat(bool $on, string $listing = 'inclusive'): void
    {
        $this->setting('payment.tax_enabled', $on ? '1' : '0');
        $this->setting('payment.tax_rate', '20.00');
        $this->setting('payment.invoice.vat_number', 'GB123456789');
        $this->setting('payment.price_listing', $listing);
    }

    /** The words a visitor reads */
    protected function read(string $path): string
    {
        $answer = $this->http('GET', $path);
        $this->assertSame(200, $answer['status'], $path);
        $body = preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $answer['body']);

        return preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($body, ENT_QUOTES)));
    }

    public function testThePriceListsSayWhatTheSettingsSay(): void
    {
        foreach (['/pricing', '/SIGNula.com/pricing'] as $path) {
            $this->vat(false, 'exclusive');
            $page = $this->read($path);
            $this->assertStringContainsString('£9.99', $page, $path);
            $this->assertStringContainsString('£499.99', $page, $path); // Pro, the dearest on sale
            $this->assertStringNotContainsString('VAT', $page, $path);

            $this->vat(true);
            $page = $this->read($path);
            $this->assertStringContainsString('including VAT', $page, $path);
            $this->assertStringNotContainsString('£11.99', $page, $path);

            $this->vat(true, 'exclusive');
            $page = $this->read($path);
            $this->assertStringContainsString('+ VAT (£11.99 including VAT)', $page, $path);
            $this->assertStringContainsString('+ VAT (£119.99 including VAT)', $page, $path);
        }
    }

    public function testTheTermsSayWhatTheSettingsSay(): void
    {
        foreach ([[false, 'inclusive', 'We do not currently add VAT'], [true, 'inclusive', 'Our prices include VAT'],
            [true, 'exclusive', 'Our prices are shown before VAT']] as [$on, $listing, $words]) {
            $this->vat($on, $listing);
            $page = $this->read('/SIGNula.com/legal/terms');
            $this->assertStringContainsString($words, $page);
            $this->assertStringContainsString('pounds sterling (GBP)', $page);
            $this->assertStringContainsString('Withdraw from contract here', $page);
            $this->assertStringNotContainsString('non-refundable', $page);
            $this->assertStringNotContainsString('[Address]', $page);
        }
    }

    /** The website's price page takes its prices from the plans */
    public function testAChangedPlanPriceShowsOnBothPriceLists(): void
    {
        $this->sql("UPDATE tblSubscriptionTiers SET monthlyPrice = 12.34 WHERE tierSlug = 'basic'");
        try {
            foreach (['/pricing', '/SIGNula.com/pricing'] as $path) {
                $this->assertStringContainsString('£12.34', $this->read($path), $path);
            }
        } finally {
            $this->sql("UPDATE tblSubscriptionTiers SET monthlyPrice = 9.99 WHERE tierSlug = 'basic'");
        }
    }

    public function testTheBillingPageShowsTheVatWithinEachPayment(): void
    {
        $user = $this->user()['userID'];
        $payment = $this->insertRecord('tblPayments', ['userID' => $user, 'amount' => '9.99', 'netAmount' => '8.32',
            'taxAmount' => '1.67', 'taxRate' => '20.00', 'currency' => 'GBP', 'paymentMethod' => 'stripe',
            'paymentProvider' => 'stripe', 'status' => 'completed', 'transactionID' => 'vat-' . bin2hex(random_bytes(4)),
            'invoiceNumber' => 'SIG-TEST-1', 'ipAddress' => '127.0.0.1']);
        $invoice = $this->insertRecord('tblInvoices', ['invoiceNumber' => 'SIG-TEST-1', 'paymentID' => $payment,
            'userID' => $user, 'billedToName' => 'A Buyer', 'billedToEmail' => 'buyer@example.com', 'subtotal' => '8.32',
            'total' => '9.99', 'lineItems' => '[]', 'status' => 'paid']);
        try {
            $this->login($user);
            $this->assertStringContainsString('£9.99 includes £1.67 VAT', $this->read('/settings/billing'));
            $this->assertStringContainsString("/invoices/view/?id={$invoice}\"", $this->http('GET', '/settings/billing')['body']);
        } finally {
            $this->sql('DELETE FROM tblInvoices WHERE invoiceID = ?', [$invoice]);
            $this->sql('DELETE FROM tblPayments WHERE paymentID = ?', [$payment]);
        }
    }

    private const KEYS = ['payment.tax_enabled', 'payment.tax_rate', 'payment.price_listing', 'payment.invoice.vat_number',
        'payment.invoice.company_name', 'payment.invoice.company_address'];

    private function save(array $form): string
    {
        $page = $this->http('GET', '/admin/payments/vat');
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $token);
        $answer = $this->post('/admin/payments/vat', $form + ['csrf_token' => $token[1] ?? '', 'on' => '1', 'rate' => '20',
            'number' => 'gb 123 4567 89', 'listing' => 'inclusive', 'company' => 'Seller Ltd', 'line1' => '1 High Street',
            'postcode' => 'LS1 1AA', 'registered' => 'yes']);

        return preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($answer['body'], ENT_QUOTES)));
    }

    private function values(): array
    {
        return array_map(fn (string $key) => $this->value('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key]), self::KEYS);
    }

    public function testOnlyAGlobalAdministratorUsesTheVatPageAndAHalfSetUpIsRefused(): void
    {
        $this->vat(false);
        $this->setting('payment.invoice.company_name', 'Seller Ltd');
        $this->setting('payment.invoice.company_address', '{}');
        $this->login($this->user()['userID']);
        $this->assertSame(403, $this->http('GET', '/admin/payments/vat')['status']);

        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $before = $this->values();
        foreach (['no number' => ['number' => ''], 'a wrong number' => ['number' => 'GB12'], 'no address' => ['line1' => ''],
            'no rate' => ['rate' => '0'], 'not said to be registered' => ['registered' => ''],
            'a bad token' => ['csrf_token' => 'nope']] as $case => $wrong) {
            $this->assertStringContainsString('Nothing was changed', $this->save($wrong), $case);
            $this->assertSame($before, $this->values(), $case);
        }
        $this->sql("UPDATE tblSubscriptionTiers SET currency = 'USD' WHERE tierSlug = 'basic'");
        try {
            $this->assertStringContainsString('not priced in pounds', $this->save([]));
            $this->assertSame($before, $this->values());
        } finally {
            $this->sql("UPDATE tblSubscriptionTiers SET currency = 'GBP' WHERE tierSlug = 'basic'");
        }

        $page = $this->save(['listing' => 'exclusive']);
        $this->assertStringContainsString('Saved.', $page);
        $this->assertStringContainsString('VAT is being charged', $page);
        $this->assertStringContainsString('the buyer pays: £12.00 VAT within that: £2.00 you keep, before provider fees: £10.00', $page);
        $this->assertSame(['1', '20.00', 'exclusive', 'GB123456789', 'Seller Ltd', '{"line1":"1 High Street","postcode":"LS1 1AA"}'],
            $this->values());

        $this->assertStringContainsString('VAT is not being charged', $this->save(['on' => '', 'registered' => '', 'number' => '']));
    }

    public function testTheGeneralSettingsPageRefusesTheVatSettings(): void
    {
        $this->vat(false);
        $this->login($this->user(['isSuperAdmin' => 1])['userID']);
        $before = $this->values();
        $ask = function (array $form): string {
            $form['csrf_token'] = $this->http('GET', '/__csrf')['body'];
            $answer = $this->http('POST', '/admin/api/settings-actions.php', json_encode($form), ['Content-Type: application/json']);
            $said = json_decode($answer['body'], true);
            $this->assertFalse($said['success'] ?? true, $answer['body']);

            return (string) $said['message'];
        };
        foreach (['payment.tax_enabled', 'payment.price_listing', 'payment.invoice.vat_number'] as $key) {
            $id = (string) $this->value('SELECT settingID FROM tblSettings WHERE settingKey = ?', [$key]);
            $this->assertStringContainsString('VAT page', $ask(['action' => 'update_setting', 'settingID' => $id, 'value' => '1']), $key);
            $this->assertStringContainsString('VAT page', $ask(['action' => 'delete_setting', 'settingID' => $id]), $key);
        }
        $this->assertStringContainsString('VAT page', $ask(['action' => 'create_setting', 'key' => 'Payment.Tax_Enabled',
            'value' => '1', 'type' => 'string', 'category' => 'payment']));
        $this->assertSame($before, $this->values());
    }
}
