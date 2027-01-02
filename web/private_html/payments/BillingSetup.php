<?php
/**
 * ============================================================================
 * 🧰 SIGNula - Is billing set up? (#220, step 10)
 * ============================================================================
 *
 * What /admin/payments/setup shows. Only what the server can see is called OK;
 * what it cannot know is left for a person to check. No key, secret or token is
 * ever part of what it returns. The one thing it changes is the block on real
 * payments (billing.test_mode_guard), which is changed nowhere else.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Payments
 * ============================================================================
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'ReadinessChecks.php';
foreach (['BillingMode', 'CheckoutTerms', 'Vat', 'StripeProvider', 'PayPalProvider', 'CoinbaseProvider'] as $class) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . $class . '.php';
}

final class BillingSetup
{
    private const OK = ReadinessChecks::OK;
    private const BLOCKER = ReadinessChecks::BLOCKER;
    private const CHECK = ReadinessChecks::CHECK;

    /** What updates 078 to 085 add, table => columns */
    private const COLUMNS = [
        'tblSubscriptions' => ['providerStopAsked', 'providerStopTriedAt', 'providerStopAttempts', 'providerStoppedAt',
            'providerCheckedAt', 'providerFinalReadAt', 'providerUnreadSince'],
        'tblProviderPlans' => ['providerPlanID'],
        'tblRenewalChoices' => ['choiceID', 'providerCheckedAt'],
        'tblPaymentRefunds' => ['requestKey', 'origin'],
        'tblInvoices' => ['creditsInvoiceID', 'refundID', 'voidedAt'],
        'tblPlanNotices' => ['noticeID'],
        'tblWithdrawals' => ['withdrawalID'],
        'tblPlanChanges' => ['changeID', 'openFor'],
    ];

    private const TEMPLATES = ['refund_issued', 'plan_confirmed', 'renewal_reminder', 'cooling_off', 'renewal_off',
        'plan_ended', 'withdrawal_received', 'plan_change'];

    private const PROVIDERS = [
        'stripe' => ['Cards (Stripe)', 'StripeProvider', 'payment.stripe.enabled'],
        'paypal' => ['PayPal', 'PayPalProvider', 'payment.paypal.enabled'],
        'coinbase' => ['Cryptocurrency', 'CoinbaseProvider', 'payment.crypto.enabled'],
    ];

    public const GUARD = 'billing.test_mode_guard';

    /** The one fault that allowing real payments puts right, so it does not stand in the way */
    private const BLOCKED = 'Real payments are blocked';

    /** How far apart two runs of the billing job may be */
    private const JOB_GAP = 10800;

    /** @return list<array{state:string, title:string, detail:string}> */
    public static function items(mysqli $conn): array
    {
        $on = array_filter(array_keys(self::PROVIDERS), static fn (string $p): bool => self::on($p));
        $checks = [
            'The database' => static fn (): array => [self::database(), ReadinessChecks::updates($conn)],
            'Ways to pay' => static fn (): array => [self::ways($on)],
        ];
        if (in_array('stripe', $on, true)) {
            $checks['Stripe keys'] = static fn (): array => [self::stripeKeys()];
            $checks['Messages from Stripe'] = static fn (): array => [self::stripeMessages()];
        }
        if (in_array('paypal', $on, true)) {
            $checks['PayPal keys'] = static fn (): array => [self::paypalKeys()];
            $checks['Messages from PayPal'] = static fn (): array => [self::paypalMessages()];
        }
        $checks += [
            'Real payments' => static fn (): array => self::realPayments($on),
            'The billing job' => static fn (): array => [self::billingJob()],
            'E-mail' => static fn (): array => self::email(),
            'Other scheduled jobs' => static fn (): array => [ReadinessChecks::job('maintenance'), ReadinessChecks::job('compliance')],
            'The seller' => static fn (): array => [self::seller()],
            'VAT' => static fn (): array => self::vat($on),
            'The plans' => static fn (): array => self::plans(),
            'The site address' => static fn (): array => [self::address($on)],
            'Things waiting for a person' => static fn (): array => [self::waiting()],
        ];

        $items = [];
        foreach ($checks as $title => $check) {
            try {
                array_push($items, ...$check());
            } catch (\Throwable $e) {
                app_log('[BillingSetup] ' . $title . ': ' . get_class($e) . ': ' . $e->getMessage());
                // A blocker: what could not be looked at may be wrong
                $items[] = self::item(self::BLOCKER, $title . ': could not be checked', 'See the error log.');
            }
        }

        return array_merge($items, self::onlyYou());
    }

    /**
     * Ask Stripe and PayPal what their webhook settings are. Only reads. Run
     * when an administrator asks, not on every load of the page
     *
     * @return list<array{state:string, title:string, detail:string}>
     */
    public static function ask(): array
    {
        $items = [];
        foreach (['stripe' => 'askStripe', 'paypal' => 'askPayPal'] as $provider => $method) {
            if (!self::on($provider)) {
                continue;
            }
            try {
                $items[] = self::$method();
            } catch (\Throwable $e) {
                app_log('[BillingSetup] asking ' . $provider . ': ' . get_class($e) . ': ' . $e->getMessage());
                $items[] = self::item(self::CHECK, self::PROVIDERS[$provider][0] . ' could not be asked', 'See the error log.');
            }
        }

        return $items ?: [self::item(self::CHECK, 'Nothing to ask', 'Neither cards nor PayPal is switched on.')];
    }

    private static function webhookURL(string $provider): string
    {
        return rtrim(self::text('app.url'), '/') . '/webhooks/' . $provider;
    }

    private static function askStripe(): array
    {
        $answer = StripeProvider::listWebhookEndpoints();
        if (!isset($answer['data']) || !is_array($answer['data'])) {
            return match ($answer['httpCode'] ?? 0) {
                401 => self::item(self::BLOCKER, 'Stripe did not accept the secret key', 'Copy it again from the Stripe Dashboard.'),
                403 => self::item(self::CHECK, 'This Stripe key may not read the webhook settings',
                    'Look at the webhook endpoint in the Stripe Dashboard yourself.'),
                default => self::item(self::CHECK, 'Stripe could not be asked', 'No usable answer. Try again, or see the error log.'),
            };
        }
        $url = self::webhookURL('stripe');
        $ours = array_values(array_filter($answer['data'],
            static fn (array $e): bool => rtrim((string) ($e['url'] ?? ''), '/') === $url));
        if ($ours === []) {
            return self::item(self::BLOCKER, 'Stripe has no webhook endpoint for this site',
                'Add one for ' . $url . ' with API version ' . StripeProvider::API_VERSION . ', in ' . self::stripeMode() . ' mode.');
        }
        // The one switched on, if there is more than one
        usort($ours, static fn (array $a, array $b): int => (($b['status'] ?? '') === 'enabled') <=> (($a['status'] ?? '') === 'enabled'));
        $endpoint = $ours[0];
        $wrong = [];
        if (($endpoint['status'] ?? '') !== 'enabled') {
            $wrong[] = 'It is switched off.';
        }
        if ((bool) ($endpoint['livemode'] ?? false) !== (self::stripeMode() === 'live')) {
            $wrong[] = 'It is not a ' . self::stripeMode() . ' mode endpoint.';
        }
        $version = $endpoint['api_version'] ?? null;
        if ($version !== StripeProvider::API_VERSION) {
            $wrong[] = 'Its API version is ' . (is_string($version) ? $version : "the account's default")
                . ', not ' . StripeProvider::API_VERSION . '.';
        }
        $sent = (array) ($endpoint['enabled_events'] ?? []);
        $missing = in_array('*', $sent, true) ? [] : array_diff(StripeProvider::WEBHOOK_EVENTS, $sent);
        if ($missing !== []) {
            $wrong[] = 'It does not send: ' . implode(', ', $missing) . '.';
        }

        return $wrong === []
            ? self::item(self::OK, 'Stripe\'s webhook endpoint is right', $url . ' is on, with the right version and messages.'
                . ' This does not show that the signing secret matches: a received message does.')
            : self::item(self::BLOCKER, 'Stripe\'s webhook endpoint needs attention', implode(' ', $wrong));
    }

    private static function askPayPal(): array
    {
        $id = self::text('payment.paypal.webhook_id');
        if ($id === '') {
            return self::item(self::CHECK, 'PayPal was not asked', 'There is no webhook id to ask about.');
        }
        $answer = PayPalProvider::readWebhook($id);
        if (!empty($answer['error'])) {
            return match (true) {
                in_array($answer['signInStatus'] ?? 0, [400, 401, 403], true),
                str_contains((string) ($answer['message'] ?? ''), 'credentials not configured')
                    => self::item(self::BLOCKER, 'PayPal did not accept the sign-in', 'Check the client id, secret and mode.'),
                ($answer['httpCode'] ?? 0) === 404
                    => self::item(self::BLOCKER, 'PayPal has no webhook with this id', 'Check payment.paypal.webhook_id and the mode.'),
                default => self::item(self::CHECK, 'PayPal could not be asked', 'No usable answer. Try again, or see the error log.'),
            };
        }
        $url = self::webhookURL('paypal');
        $wrong = [];
        if (rtrim((string) ($answer['url'] ?? ''), '/') !== $url) {
            $wrong[] = 'Its address is not ' . $url . '.';
        }
        $sent = array_column((array) ($answer['event_types'] ?? []), 'name');
        $missing = in_array('*', $sent, true) ? [] : array_diff(PayPalProvider::WEBHOOK_EVENTS, $sent);
        if ($missing !== []) {
            $wrong[] = 'It does not send: ' . implode(', ', $missing) . '.';
        }

        return $wrong === []
            ? self::item(self::OK, 'PayPal\'s webhook is right', $url . ' is listed with the needed messages.')
            : self::item(self::BLOCKER, 'PayPal\'s webhook needs attention', implode(' ', $wrong));
    }

    /**
     * Why real payments may not be allowed yet. Empty when they may
     *
     * @param list<array{state:string, title:string, detail:string}> $items from items()
     */
    public static function whyNotAllow(array $items): string
    {
        $fix = count(array_filter($items, static fn (array $i): bool
            => $i['state'] === self::BLOCKER && $i['title'] !== self::BLOCKED));
        if ($fix > 0) {
            return $fix . ' thing(s) marked "Must be fixed" come first.';
        }
        // With everything in test mode the live keys and webhook have not been looked at
        foreach (array_keys(self::PROVIDERS) as $provider) {
            if (self::on($provider) && BillingMode::isLive($provider)) {
                return '';
            }
        }

        return 'Change to live keys and live mode first, so that those are what is checked.';
    }

    /**
     * Allow real payments, or block them again. Blocking is always possible;
     * allowing looks at everything afresh and asks Stripe and PayPal too (their
     * answers are left in $asked). Returns why not, or ''
     *
     * @param list<array{state:string, title:string, detail:string}> $asked
     */
    public static function allowRealPayments(mysqli $conn, bool $allow, int $userID, array &$asked = []): string
    {
        if ($allow) {
            $asked = self::ask();
            $why = self::whyNotAllow(array_merge($asked, self::items($conn)));
            if ($why !== '') {
                return $why;
            }
        }
        $value = $allow ? '0' : '1';
        Database::query(
            "INSERT INTO tblSettings (settingKey, settingValue, settingType, settingCategory, isSensitive, updatedBy)
             VALUES (?, ?, 'boolean', 'billing', 0, ?)
             ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedBy = VALUES(updatedBy), updatedAt = NOW()",
            [self::GUARD, $value, $userID],
            'ssi'
        );
        setSetting(self::GUARD, $value);
        ActivityLogger::log($userID, $allow ? 'real_payments_allowed' : 'real_payments_blocked', 'payment', 'warning',
            $allow ? 'Real payments allowed' : 'Real payments blocked');

        return '';
    }

    private static function item(string $state, string $title, string $detail): array
    {
        return ReadinessChecks::item($state, $title, $detail);
    }

    private static function flag(string $key): bool
    {
        return filter_var(getSetting($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    private static function on(string $provider): bool
    {
        return self::flag(self::PROVIDERS[$provider][2]);
    }

    private static function text(string $key): string
    {
        return trim((string) getSetting($key, ''));
    }

    private static function database(): array
    {
        $missing = ReadinessChecks::missing(self::COLUMNS, self::TEMPLATES);
        if (self::text('payment.notices_since') === '') {
            $missing[] = 'setting payment.notices_since';
        }

        return $missing === []
            ? self::item(self::OK, 'Database holds what billing needs', 'The columns and e-mail templates of updates 078 to 085 are there.')
            : self::item(self::BLOCKER, 'Database is missing parts of billing',
                'Apply the database updates. One marked as applied may not have run. Missing: ' . implode(', ', $missing) . '.');
    }

    /** @param list<string> $on */
    private static function ways(array $on): array
    {
        $ready = $unfinished = $off = [];
        foreach (self::PROVIDERS as $provider => [$name, $class]) {
            if (!in_array($provider, $on, true)) {
                $off[] = $name;
            } elseif ($class::isEnabled()) {
                $ready[] = $name;
            } else {
                $unfinished[] = $name;
            }
        }
        $detail = 'Switched on and filled in: ' . (implode(', ', $ready) ?: 'none')
            . '. Switched off: ' . (implode(', ', $off) ?: 'none') . '.'
            . ($unfinished === [] ? '' : ' Switched on but not filled in: ' . implode(', ', $unfinished) . '.');

        return self::item($ready === [] || $unfinished !== [] ? self::BLOCKER : self::OK,
            $ready === [] ? 'No way to pay is ready' : 'Ways to pay', $detail);
    }

    private static function stripeMode(): string
    {
        return BillingMode::providerMode('stripe') === 'live' ? 'live' : 'test';
    }

    private static function stripeKeys(): array
    {
        $mode = self::stripeMode();
        $secret = self::text('payment.stripe.secret_key');
        $public = self::text('payment.stripe.publishable_key');
        $wrong = [];
        if ($secret === '') {
            $wrong[] = 'There is no secret key.';
        } elseif (!preg_match('/^(sk|rk)_' . $mode . '_/', $secret)) {
            $wrong[] = 'The secret key is not a ' . $mode . ' key (it should start sk_' . $mode . '_ or rk_' . $mode . '_).';
        }
        // The site does not use the publishable key today, so none is no fault
        if ($public !== '' && !str_starts_with($public, 'pk_' . $mode . '_')) {
            $wrong[] = 'The publishable key is not a ' . $mode . ' key (it should start pk_' . $mode . '_).';
        }

        return $wrong === []
            ? self::item(self::OK, 'Stripe keys match ' . $mode . ' mode', 'Only the start of each key is looked at here.')
            : self::item(self::BLOCKER, 'Stripe keys need attention', implode(' ', $wrong));
    }

    private static function paypalKeys(): array
    {
        $missing = [];
        foreach (['client_id' => 'client id', 'client_secret' => 'client secret', 'webhook_id' => 'webhook id'] as $key => $name) {
            if (self::text('payment.paypal.' . $key) === '') {
                $missing[] = $name;
            }
        }

        return $missing === []
            ? self::item(self::CHECK, 'PayPal keys are filled in', 'The site has not been tried against PayPal: test it in the sandbox first.')
            : self::item(self::BLOCKER, 'PayPal is not filled in', 'Missing: ' . implode(', ', $missing) . '.');
    }

    /** Verified messages received, and how many failed in the last 7 days */
    private static function failures(string $provider): int
    {
        return (int) Database::fetchOne("SELECT COUNT(*) AS n FROM tblInboundWebhooks
            WHERE provider = ? AND status = 'failed' AND createdAt >= NOW() - INTERVAL 7 DAY", [$provider], 's')['n'];
    }

    private static function failedWords(int $failed): string
    {
        return $failed === 0 ? '' : ' ' . $failed . ' message(s) failed or were refused in the last 7 days:'
            . ' look at the webhook log. Refused messages can mean a wrong secret.';
    }

    private static function stripeMessages(): array
    {
        if (self::text('payment.stripe.webhook_secret') === '') {
            return self::item(self::BLOCKER, 'Messages from Stripe cannot be checked', 'There is no webhook signing secret.');
        }
        $mode = self::stripeMode();
        $last = Database::fetchOne("SELECT createdAt, JSON_UNQUOTE(JSON_EXTRACT(payload, '$.api_version')) AS version
              FROM tblInboundWebhooks WHERE provider = 'stripe' AND verified = 1
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.livemode')) = ?
             ORDER BY webhookID DESC LIMIT 1", [$mode === 'live' ? 'true' : 'false'], 's');
        $failed = self::failures('stripe');
        if ($last === null) {
            return self::item(self::CHECK, 'No ' . $mode . ' message from Stripe yet',
                'None with a good signature has arrived. Make a test purchase, or send one from Stripe.'
                . self::failedWords($failed));
        }
        $right = $last['version'] === StripeProvider::API_VERSION;

        return self::item($right && $failed === 0 ? self::OK : self::CHECK, 'Messages from Stripe arrive',
            'Last ' . $mode . ' one with a good signature: ' . $last['createdAt'] . ', API version '
            . (is_string($last['version']) ? $last['version'] : 'not stated') . '.'
            . ($right ? '' : ' It should be ' . StripeProvider::API_VERSION . ': set that on the webhook endpoint.')
            . self::failedWords($failed));
    }

    private static function paypalMessages(): array
    {
        if (self::text('payment.paypal.webhook_id') === '') {
            return self::item(self::BLOCKER, 'Messages from PayPal cannot be checked', 'There is no webhook id.');
        }
        $last = Database::fetchOne("SELECT MAX(createdAt) AS at FROM tblInboundWebhooks
              WHERE provider = 'paypal' AND verified = 1")['at'] ?? null;

        return self::item(self::CHECK, $last === null ? 'No message from PayPal yet' : 'Messages from PayPal have arrived',
            ($last === null ? 'None that passed the check.' : 'Last one that passed the check: ' . $last
                . '. The log does not say whether it was sandbox or live.') . self::failedWords(self::failures('paypal')));
    }

    /** @param list<string> $on */
    private static function realPayments(array $on): array
    {
        $live = array_filter($on, static fn (string $p): bool => BillingMode::isLive($p));
        $names = implode(', ', array_map(static fn (string $p): string => self::PROVIDERS[$p][0], $live));
        $guard = BillingMode::guardOn();
        if ($live === []) {
            return [self::item(self::CHECK, 'No real money can be taken',
                'Every way to pay that is on is in test mode. Change to live keys and live mode when testing is done.'
                . ($guard ? '' : ' The block on real payments is off, so they would be taken as soon as you do:'
                    . ' switch the block on until then.'))];
        }

        return [$guard
            ? self::item(self::BLOCKER, self::BLOCKED,
                $names . ' would take real money, so new purchases are refused until you allow real payments here.')
            : self::item(self::OK, 'Real money can be taken', $names . ' can take real money, and real payments are allowed.')];
    }

    private static function billingJob(): array
    {
        $how = 'Schedule /cron/billing at least once an hour (the address is below).';
        if (self::text('payment.cron.secret_token') === '') {
            return self::item(self::BLOCKER, 'The billing job has no token', 'Set payment.cron.secret_token. ' . $how);
        }
        $last = CronRuns::lastRun('billing');
        if ($last === null) {
            return self::item(self::BLOCKER, 'The billing job has never run', $how);
        }
        $when = 'Last finished at ' . gmdate('Y-m-d H:i', $last) . ' UTC.';
        if (time() - $last > self::JOB_GAP) {
            return self::item(self::BLOCKER, 'The billing job has not run for over 3 hours', $when . ' ' . $how);
        }
        if ((CronRuns::lastRun('billing_clean') ?? 0) < $last) {
            return self::item(self::BLOCKER, 'A step of the billing job failed',
                $when . ' Something it should have done was not done. See the error log.');
        }
        $previous = CronRuns::previousRun('billing');

        return $previous === null || $last - $previous > self::JOB_GAP
            ? self::item(self::CHECK, 'The billing job has run once lately',
                $when . ' One run could have been made by hand: look again in an hour.')
            : self::item(self::OK, 'The billing job is running', $when);
    }

    private static function email(): array
    {
        $queue = ReadinessChecks::job('email_queue');
        $mail = ReadinessChecks::mail('Buyers could not be e-mailed.');
        $waiting = Database::fetchOne("SELECT MIN(createdAt) AS at FROM tblEmailQueue WHERE status = 'pending'")['at'] ?? null;
        $mail['detail'] .= $waiting === null ? ' Nothing is waiting to be sent.' : ' Oldest message waiting: ' . $waiting . '.';

        return [$queue, $mail];
    }

    private static function seller(): array
    {
        $stored = getSetting('payment.invoice.company_address', '');
        $address = (array) (is_array($stored) ? $stored : json_decode((string) $stored, true));
        $missing = [];
        if (self::text('payment.invoice.company_name') === '') {
            $missing[] = 'business name';
        }
        foreach (['line1' => 'address line 1', 'postcode' => 'postcode'] as $part => $name) {
            if (trim((string) ($address[$part] ?? '')) === '') {
                $missing[] = $name;
            }
        }
        if (filter_var(self::text('payment.invoice.contact_email'), FILTER_VALIDATE_EMAIL) === false) {
            $missing[] = 'contact e-mail address';
        }

        return $missing === []
            ? self::item(self::OK, 'The seller is named', 'Name, address and e-mail are set. Check they are right on /admin/payments/vat.')
            : self::item(self::BLOCKER, 'The seller is not fully named',
                'Set on /admin/payments/vat: ' . implode(', ', $missing) . '.');
    }

    /** @param list<string> $on */
    private static function vat(array $on): array
    {
        if (!self::flag('payment.tax_enabled')) {
            return [self::item(self::CHECK, 'VAT is off', 'No VAT is charged. Confirm with your accountant that this is right.')];
        }
        $missing = [];
        if (Vat::number() === '') {
            $missing[] = 'the VAT number';
        }
        // On, but not in effect: Vat::on() also needs a rate above 0 and up to 100
        if (Vat::number() !== '' && !Vat::on()) {
            $missing[] = 'a usable rate';
        }
        $foreign = array_column(Database::fetchAll("SELECT tierName FROM tblSubscriptionTiers
            WHERE isActive = 1 AND (monthlyPrice > 0 OR yearlyPrice > 0) AND currency <> 'GBP'"), 'tierName');
        if ($foreign !== []) {
            $missing[] = 'prices in pounds for: ' . implode(', ', $foreign);
        }
        $items = [$missing === []
            ? self::item(self::OK, 'VAT is set up', 'Number and rate are set, and paid plans are priced in pounds.')
            : self::item(self::BLOCKER, 'VAT is switched on but not complete',
                'Missing: ' . implode('; ', $missing) . '. See /admin/payments/vat.')];
        if (!Vat::inclusive()) {
            $items[] = self::item(self::CHECK, 'Prices are listed before VAT',
                'Prices shown to consumers must include VAT. This suits business buyers only.');
        }
        if (self::flag('billing.usage.enabled')) {
            $items[] = self::item(self::CHECK, 'Usage billing is on with VAT', 'VAT on usage invoices is not finished (#238). Switch usage billing off.');
        }
        if (array_intersect($on, ['paypal', 'coinbase']) !== []) {
            $items[] = self::item(self::CHECK, 'PayPal or cryptocurrency is on with VAT',
                'The buyer\'s address is not collected for these on VAT invoices (#239).');
        }

        return $items;
    }

    private static function plans(): array
    {
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';
        $paid = $small = $custom = $unset = [];
        foreach (Database::fetchAll('SELECT tierID, tierName, tierSlug, monthlyPrice, yearlyPrice, currency, isCustom
              FROM tblSubscriptionTiers WHERE isActive = 1 ORDER BY displayOrder') as $tier) {
            if (!Entitlements::hasLimits((int) $tier['tierID'], (string) $tier['tierSlug'])) {
                $unset[] = $tier['tierName'];
            }
            if ((int) $tier['isCustom'] === 1) {
                $custom[] = $tier['tierName'];
            } elseif ((float) $tier['monthlyPrice'] > 0 || (float) $tier['yearlyPrice'] > 0) {
                $paid[] = $tier['tierName'];
            }
            foreach (['monthlyPrice', 'yearlyPrice'] as $price) {
                if (CheckoutTerms::tooSmallToTake(Vat::price((float) $tier[$price]), $tier['currency'])) {
                    $small[] = $tier['tierName'];
                }
            }
        }
        $items = [match (true) {
            $paid === [] => self::item(self::BLOCKER, 'No paid plan is on sale', 'Switch one on at /admin/payments/tiers.'),
            $small !== [] => self::item(self::BLOCKER, 'A price is too small for a card payment',
                'Stripe would not take it: ' . implode(', ', array_unique($small)) . '.'),
            default => self::item(self::OK, 'Paid plans on sale', implode(', ', $paid) . '.'),
        }];
        $items[] = Entitlements::enforcing()
            ? self::item(self::OK, 'Plan limits are enforced', 'Paying buys what the price pages say.')
            : self::item(self::BLOCKER, 'Plan limits are only being watched',
                'Read the activity log (entitlement_would_deny), then set entitlements.log_only to false.');
        if ($unset !== []) {
            $items[] = self::item(self::BLOCKER, 'A plan on sale has no limits recorded',
                'It would be unlimited: ' . implode(', ', $unset) . '.');
        }
        if ($custom !== []) {
            $items[] = self::item(self::CHECK, 'Custom plans show on the public price page',
                'Switched on: ' . implode(', ', $custom) . '. Check everyone is meant to see them.');
        }

        return $items;
    }

    /** @param list<string> $on */
    private static function address(array $on): array
    {
        $url = rtrim(self::text('app.url'), '/');
        $addresses = [];
        foreach (array_intersect(['stripe', 'paypal'], $on) as $provider) {
            $addresses[] = self::PROVIDERS[$provider][0] . ' webhook: ' . $url . '/webhooks/' . $provider;
        }
        $addresses[] = 'Billing job: ' . $url . '/cron/billing, with the header "Authorization: Bearer" and the token';
        $detail = implode('. ', $addresses) . '.';

        return str_starts_with($url, 'https://')
            ? self::item(self::CHECK, 'The site address is "' . $url . '" (app.url)', 'Check that it is this site. ' . $detail)
            : self::item(self::BLOCKER, 'The site address (app.url) does not start https://', $detail);
    }

    private static function waiting(): array
    {
        $count = static fn (string $sql): int => (int) Database::fetchOne('SELECT COUNT(*) AS n FROM ' . $sql)['n'];
        $found = array_filter([
            'plan(s) where a stop is not confirmed, so money may still be taken' => $count(
                'tblSubscriptions WHERE providerStoppedAt IS NULL AND providerStopAttempts > 0'),
            'refund(s) with no answer yet' => $count("tblPaymentRefunds WHERE status = 'asked'"),
            'withdrawal(s) to refund by hand (/admin/payments/withdrawals)' => $count("tblWithdrawals WHERE refundState = 'manual'"),
            'payment(s) in the last 30 days that did not match a change of plan (see the log; refund if owed)' => $count(
                'tblPlanChanges WHERE problem IS NOT NULL AND checkedAt >= UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'log line(s) in the last 30 days for money taken with no plan given' => $count(
                "tblActivityLog WHERE activityType IN ('stripe_payment_without_period', 'paypal_subscription_no_plan',
                    'paypal_payment_without_renewal', 'payment_without_plan') AND createdAt >= NOW() - INTERVAL 30 DAY"),
        ]);
        $words = [];
        foreach ($found as $what => $n) {
            $words[] = $n . ' ' . $what;
        }

        return $words === []
            ? self::item(self::OK, 'Nothing is waiting for a person', 'No unconfirmed stop, open refund, withdrawal to do by hand or recent payment without a plan.')
            : self::item(self::CHECK, 'Things are waiting for a person', implode('; ', $words) . '.');
    }

    private static function onlyYou(): array
    {
        return array_map(static fn (array $p): array => self::item(self::CHECK, $p[0], $p[1]), [
            ['A lawyer has confirmed the wording', 'Checkout, terms, privacy, withdrawal and e-mail wording.'],
            ['A test purchase has been made in the sandbox', 'Buy, renew, change plan, cancel, refund and withdraw, with the provider\'s test keys.'],
            ['Stripe: Adaptive Pricing is off', 'Stripe Dashboard, Settings, Adaptive Pricing.'],
            ['Stripe: its own invoice and receipt e-mails are off', 'Stripe Dashboard, Settings, Customer emails. They do not mention VAT.'],
            ['What is said about each plan is true', 'Plan names and descriptions: this page cannot check them.'],
        ]);
    }
}
