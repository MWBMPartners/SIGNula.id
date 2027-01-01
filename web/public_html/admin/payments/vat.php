<?php
/**
 * ============================================================================
 * 🧾 SIGNula - VAT settings (#234)
 * ============================================================================
 *
 * Whether VAT is charged, and whether the listed prices include it. These
 * settings are changed here only (the general settings page refuses them), so
 * that VAT can never be switched on half set up.
 *
 * Who may use it: an active SIGNula global administrator
 * (tblUsers.isSuperAdmin). Every change is a POST with a CSRF token, and is
 * logged. Plain forms; works without JavaScript.
 *
 * URL: /admin/payments/vat
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Admin
 * ============================================================================
 */

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'Vat.php';

header('Cache-Control: no-store');

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$postString = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';

Auth::requireAuth('/admin/payments/vat');
$userID = (int) Auth::getCurrentUserID();
if (Database::fetchOne("SELECT 1 AS ok FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
    [$userID], 'i') === null) {
    http_response_code(403);
    die('Access denied: only a SIGNula global administrator can change the VAT settings.');
}

$stored = static function (string $key, string $default = ''): string {
    $row = Database::fetchOne('SELECT settingValue FROM tblSettings WHERE settingKey = ?', [$key], 's');
    return $row === null ? $default : (string) $row['settingValue'];
};
$address = (array) json_decode($stored('payment.invoice.company_address', '{}'), true);
$form = [
    'on' => filter_var($stored('payment.tax_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
    'rate' => $stored('payment.tax_rate', '20.00'),
    'number' => $stored('payment.invoice.vat_number'),
    'listing' => $stored('payment.price_listing', 'inclusive'),
    'company' => $stored('payment.invoice.company_name'),
    'email' => $stored('payment.invoice.contact_email'),
];
foreach (['line1', 'line2', 'city', 'postcode', 'country'] as $part) {
    $form[$part] = (string) ($address[$part] ?? '');
}

$message = null; // [type, text]
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($form) as $field) {
        $form[$field] = $postString($field);
    }
    $form['on'] = $form['on'] === '1';
    $form['number'] = strtoupper(str_replace(' ', '', $form['number']));
    $form['listing'] = $form['listing'] === 'exclusive' ? 'exclusive' : 'inclusive';

    $problems = [];
    if (!SecurityUtils::verifyCSRFToken($postString('csrf_token'))) {
        $problems[] = 'Invalid or expired security token. Please try again.';
    } else {
        $rate = filter_var($form['rate'], FILTER_VALIDATE_FLOAT);
        if ($rate === false || $rate <= 0 || $rate > 100) {
            $problems[] = 'The VAT rate must be more than 0 and no more than 100.';
        }
        if ($form['email'] !== '' && filter_var($form['email'], FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'Enter a valid contact e-mail address, or leave it empty.';
        }
        if ($form['number'] !== '' && !preg_match('/^GB(\d{9}|\d{12})$/', $form['number'])) {
            $problems[] = 'A UK VAT number is GB followed by 9 or 12 digits.';
        }
        if ($form['on']) {
            if ($form['number'] === '') {
                $problems[] = 'Enter the VAT registration number.';
            }
            if ($form['company'] === '' || $form['line1'] === '' || $form['postcode'] === '') {
                $problems[] = 'Enter the business name, first address line and postcode: they go on every VAT invoice.';
            }
            $foreign = Database::fetchAll("SELECT tierName, currency FROM tblSubscriptionTiers
                WHERE isActive = 1 AND (monthlyPrice > 0 OR yearlyPrice > 0) AND currency <> 'GBP'");
            if ($foreign !== []) {
                $problems[] = 'These plans are not priced in pounds, and VAT can only be shown in pounds: '
                    . implode(', ', array_map(static fn (array $t): string => $t['tierName'] . ' (' . $t['currency'] . ')', $foreign)) . '.';
            }
            if ($postString('registered') !== 'yes') {
                $problems[] = 'Tick the box to say the business is registered for VAT.';
            }
        }
    }

    if ($problems !== []) {
        $message = ['danger', 'Nothing was changed. ' . implode(' ', $problems)];
    } else {
        try {
            $values = [
                'payment.tax_enabled' => $form['on'] ? '1' : '0',
                'payment.tax_rate' => number_format((float) $form['rate'], 2, '.', ''),
                'payment.price_listing' => $form['listing'],
                'payment.invoice.vat_number' => $form['number'],
                'payment.invoice.company_name' => $form['company'],
                'payment.invoice.contact_email' => $form['email'],
                'payment.invoice.company_address' => json_encode((object) array_filter([
                    'line1' => $form['line1'], 'line2' => $form['line2'], 'city' => $form['city'],
                    'postcode' => $form['postcode'], 'country' => $form['country'],
                ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
            $before = [];
            foreach ($values as $key => $value) {
                $before[$key] = $stored($key);
            }
            Database::beginTransaction();
            foreach ($values as $key => $value) {
                Database::query("INSERT INTO tblSettings (settingKey, settingValue, settingCategory, updatedBy)
                    VALUES (?, ?, 'payment', ?)
                    ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedBy = VALUES(updatedBy)",
                    [$key, $value, $userID], 'ssi');
            }
            Database::commit();
            ActivityLogger::log($userID, 'vat_settings_changed', 'admin', 'warning', 'VAT settings changed',
                ['before' => $before, 'after' => $values]);
            $message = ['success', 'Saved.'];
        } catch (\Throwable $ex) {
            Database::rollback();
            app_log('[SIGNula] /admin/payments/vat: ' . $ex->getMessage());
            $message = ['danger', 'That did not work. Nothing was changed. See the error log.'];
        }
    }
}

$pounds = static fn (string $amount): string => '£' . number_format((float) $amount, 2);
$price = Vat::price(10.00);
$vat = Vat::split((float) $price);
$note = Vat::note(10.00, 'GBP');
$subscribers = (int) Database::fetchOne("SELECT COUNT(*) AS n FROM tblSubscriptions
    WHERE subscriptionStatus IN ('active', 'trial', 'past_due', 'paused') AND amount > 0")['n'];
$csrfToken = SecurityUtils::generateCSRFToken();
$text = static function (string $name, string $label) use (&$form, $e): void {
    echo '<div class="mb-3"><label class="form-label" for="' . $name . '">' . $e($label) . '</label>'
        . '<input class="form-control" type="text" id="' . $name . '" name="' . $name . '" value="' . $e($form[$name]) . '"></div>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>VAT | SIGNula Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
</head>
<body class="bg-light">
<main class="container py-4">
    <p><a href="/admin/payments/">&larr; Payments</a></p>
    <h1>VAT</h1>

    <?php if ($message !== null): ?>
        <div class="alert alert-<?php echo $e($message[0]); ?>" role="alert"><?php echo $e($message[1]); ?></div>
    <?php endif; ?>

    <p class="lead">VAT is <strong><?php echo Vat::on() ? 'being charged' : 'not being charged'; ?></strong>.</p>
    <div class="card mb-3"><div class="card-body">
        <p class="mb-1">With the saved settings, a plan listed at £10.00 a month:</p>
        <ul class="mb-0">
            <li>the price pages show: £10.00<?php echo $note === '' ? '' : ' ' . $e($note); ?></li>
            <li>the buyer pays: <?php echo $e($pounds($price)); ?></li>
            <li>VAT within that: <?php echo $e($pounds($vat['taxAmount'])); ?></li>
            <li>you keep, before provider fees: <?php echo $e($pounds($vat['net'])); ?></li>
        </ul>
    </div></div>
    <p><strong><?php echo $subscribers; ?></strong> current paid subscription(s) keep the price agreed when they were
       bought. Changing these settings does not change what they are charged; while VAT is on, it is counted
       within that price.</p>

    <form method="POST" action="/admin/payments/vat">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrfToken); ?>">
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="on" value="1" id="on"<?php echo $form['on'] ? ' checked' : ''; ?>>
            <label class="form-check-label" for="on">Charge VAT</label>
        </div>
        <?php $text('rate', 'VAT rate (%)'); $text('number', 'VAT registration number'); ?>
        <div class="mb-3">
            <label class="form-label" for="listing">Listed plan prices</label>
            <select class="form-select" id="listing" name="listing">
                <option value="inclusive"<?php echo $form['listing'] === 'exclusive' ? '' : ' selected'; ?>>include VAT</option>
                <option value="exclusive"<?php echo $form['listing'] === 'exclusive' ? ' selected' : ''; ?>>are before VAT, which is added</option>
            </select>
            <div class="form-text text-danger">Prices shown to consumers (not only businesses) must include VAT. Adding VAT
                on top is only suitable where buyers are businesses.</div>
        </div>
        <?php
        $text('company', 'Business name');
        $text('email', 'Contact e-mail (shown to customers; they write here to withdraw)');
        $text('line1', 'Address line 1');
        $text('line2', 'Address line 2');
        $text('city', 'Town or city');
        $text('postcode', 'Postcode');
        $text('country', 'Country');
        ?>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="registered" value="yes" id="registered">
            <label class="form-check-label" for="registered">This business is registered for VAT</label>
        </div>
        <button class="btn btn-primary" type="submit">Save</button>
    </form>
</main>
</body>
</html>
