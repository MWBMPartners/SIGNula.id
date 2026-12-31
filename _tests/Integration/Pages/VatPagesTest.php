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
            $this->assertStringContainsString('£799.99', $page, $path);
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
}
