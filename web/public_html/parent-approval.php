<?php
/**
 * ============================================================================
 * 👪 SIGNula - A parent's or guardian's page (#170)
 * ============================================================================
 *
 * Purpose: /parent-approval?token=... is the link e-mailed to a parent: approve
 *          or say no, get a new code, take approval back or undo that, and
 *          "never e-mail me again". Without a link it sends lost links again.
 *          No account or sign-in is needed.
 * PHP Version: 8.3+
 *
 * 🔒 Opening a link changes nothing: every change needs a button press (a POST
 *    with the form token), so that mail scanners cannot approve anything.
 *    The link token is in the address and works for years, so: no-referrer,
 *    no-store, nothing loaded from other sites, and the token and the parent's
 *    address are taken out of the request before anything can log it. (The web
 *    server's own access log still records the address.)
 *
 * @package    SIGNula
 * ============================================================================
 */

$token = $_POST['token'] ?? $_GET['token'] ?? '';
$token = is_string($token) ? $token : '';
$parentEmail = is_string($_POST['parent_email'] ?? null) ? $_POST['parent_email'] : '';
unset($_GET['token'], $_POST['token'], $_REQUEST['token'], $_POST['parent_email'], $_REQUEST['parent_email']);
// The error log keeps the address asked for, the query and the referring page
$_SERVER['REQUEST_URI'] = '/parent-approval';
unset($_SERVER['QUERY_STRING'], $_SERVER['REDIRECT_QUERY_STRING'], $_SERVER['HTTP_REFERER']);
$withLink = $token !== '';

// 🚀 Bootstrap the application
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'AgeGate.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'ParentApproval.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'AgeCleanup.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
if ($withLink) {
    // Nothing from anywhere else while the link is in the address
    header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

$token = preg_match('/^[0-9a-f]{64}\z/', $token) === 1 ? $token : '';
$ready = AgeRule::ready() && ParentApproval::ready();
$error = null;
$notice = null;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if (!SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $error = 'Your page had expired. Please press the button again.';
    } elseif ($action === 'lost_link' && !$withLink) {
        if (!CaptchaVerifier::verify()['success']) {
            $error = 'Please complete the security check and try again.';
        } else {
            $answer = ParentApproval::lostLink($parentEmail, AgeGate::browserKey(), getClientIP());
            if ($answer === 'sent') {
                $notice = 'If we hold an approval or a waiting request for that address, we have e-mailed new links '
                    . 'to it. Older links then stop working.';
            } else {
                $error = [
                    'invalid' => 'That does not look like an e-mail address we can use.',
                    'too_many' => 'Too many requests from here today. Please try again tomorrow.',
                ][$answer] ?? 'We cannot send that at the moment. Please try again later.';
            }
        }
    } elseif ($action === 'approve' && ($_POST['agree'] ?? null) !== 'yes') {
        $error = 'To approve, tick the box first.';
    } elseif ($action !== '') {
        $existing = ParentApproval::open($token)['existingAccount'] ?? false;
        $answer = match ($action) {
            'approve' => ParentApproval::approve($token),
            'allow_apps' => ParentApproval::setOtherApps($token, true),
            'stop_apps' => ParentApproval::setOtherApps($token, false),
            'decline' => ParentApproval::decline($token),
            'block' => ParentApproval::block($token),
            'new_code' => ParentApproval::newCode($token),
            'withdraw' => ParentApproval::withdraw($token),
            'undo' => ParentApproval::undo($token),
            default => 'gone',
        };
        // The box on the approval form, unticked unless the parent ticks it
        if ($answer === 'ok' && $action === 'approve' && ($_POST['other_apps'] ?? null) === 'yes') {
            ParentApproval::setOtherApps($token, true);
        }
        if ($answer === 'ok') {
            $notice = match ($action) {
                'approve' => $existing
                    ? 'Thank you. The child can now use their account.'
                    : 'Thank you. We are e-mailing you a code to give to the child.',
                'decline' => 'You said no. Nothing more is needed.',
                'block' => 'We will send no more requests to this address for ' . AgeCleanup::BLOCK_YEARS
                    . ' years. Approvals you already gave stay until you take them back.',
                'new_code' => 'We are e-mailing you a new code. The old one no longer works.',
                'withdraw' => 'You have taken your approval back.',
                'undo' => 'Your approval is in place again.',
                'allow_apps' => 'The child may now use websites and apps run by other companies.',
                'stop_apps' => 'The child may no longer use websites and apps run by other companies.',
            };
        } else {
            $error = [
                'gone' => 'There is nothing left for that button to do.',
                'limit' => 'This address already has ' . ParentApproval::APPROVALS_PER_ADDRESS
                    . ' approvals, which is the most allowed.',
                'same_address' => 'The child\'s account uses this same e-mail address. A child needs an address of '
                    . 'their own.',
                'not_needed' => 'The child is now old enough to agree for themselves, so there is nothing to take back.',
                'too_many' => 'That has been done several times today. Please try again tomorrow.',
            ][$answer] ?? 'That did not work. Please try again later.';
        }
    }
}

$state = $ready && $token !== '' ? ParentApproval::open($token) : null;
$csrfToken = SecurityUtils::generateCSRFToken();
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

// 🏢 Who runs the service, from the site's own settings
$company = (string) (getSetting('payment.invoice.company_name') ?: 'MWBM Partners Ltd (t/a MWservices)');
$support = (string) (getSetting('support.email_address') ?: 'support@signula.id');
$undoDays = max(1, (int) getSetting('compliance.age_gate.close_days', 14));

/** One button in its own form, so that only pressing it does anything */
$button = static function (string $action, string $label, string $class) use ($h, $csrfToken, $token): void {
    echo '<form method="POST" action="/parent-approval" class="mb-2">'
        . '<input type="hidden" name="csrf_token" value="' . $h($csrfToken) . '">'
        . '<input type="hidden" name="token" value="' . $h($token) . '">'
        . '<input type="hidden" name="action" value="' . $h($action) . '">'
        . '<button type="submit" class="btn ' . $h($class) . ' btn-block">' . $h($label) . '</button></form>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Parent or guardian approval - SIGNula</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <style>.btn-block{display:block;width:100%}.auth-card h2{font-size:1.1rem;margin-top:1.5rem}</style>
    <?php echo $ready && !$withLink ? CaptchaVerifier::getRequiredScripts() : ''; ?>
</head>
<body>
<div class="auth-layout">
    <main class="auth-container">
        <div class="auth-card">
            <div class="auth-card-header">
                <h1>Parent or guardian approval</h1>
            </div>

            <?php if ($error !== null): ?>
                <div class="alert alert-danger" role="alert"><?php echo $h($error); ?></div>
            <?php endif; ?>
            <?php if ($notice !== null): ?>
                <div class="alert alert-success" role="status"><?php echo $h($notice); ?></div>
            <?php endif; ?>

            <?php if (!$ready): ?>
                <p>This page is not available at the moment. Please try again later.</p>

            <?php elseif ($state !== null): ?>
                <?php if ($state['status'] === 'pending'): ?>
                    <p>A child gave this e-mail address as their parent's or guardian's, because they need your approval
                        to have a SIGNula account. Nothing happens unless you press a button.</p>
                    <form method="POST" action="/parent-approval" class="mb-3">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                        <input type="hidden" name="token" value="<?php echo $h($token); ?>">
                        <input type="hidden" name="action" value="approve">
                        <p><label><input type="checkbox" name="agree" value="yes" required>
                            I am this child's parent or guardian, I am 18 or over, and I agree to the child having a
                            SIGNula account.</label></p>
                        <?php if (ParentApproval::otherAppsReady()): ?>
                            <p><label><input type="checkbox" name="other_apps" value="yes">
                                Also let them use it with websites and apps run by other companies (optional; you can
                                change this later with this link).</label></p>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary btn-block">I approve</button>
                    </form>
                    <?php
                    $button('decline', 'No, I do not approve', 'btn-secondary');
                    $button('block', 'Never e-mail me again', 'btn-link');
                    ?>
                <?php elseif ($state['status'] === 'approved' || $state['status'] === 'redeemed'): ?>
                    <p>You approved. The child has not created their account yet: they need the code we e-mailed you.
                        A code works once, for <?php echo (int) ParentApproval::DAYS; ?> days. If it has been lost, or the
                        child closed the page before finishing, get a new one.</p>
                    <?php
                    $button('new_code', 'E-mail me a new code', 'btn-primary');
                    $button('withdraw', 'Take my approval back', 'btn-secondary');
                    $button('block', 'Never e-mail me again', 'btn-link');
                    ?>
                <?php elseif ($state['status'] === 'used'): ?>
                    <p>You approved, and the child has an account. If you take your approval back, the account stops
                        working at once and is signed out. You can undo that for <?php echo (int) $undoDays; ?> days.</p>
                    <?php
                    $button('withdraw', 'Take my approval back', 'btn-secondary');
                    $button('block', 'Never e-mail me again', 'btn-link');
                    ?>
                <?php else: ?>
                    <p>You have taken your approval back.</p>
                    <?php if ($state['canUndo']): ?>
                        <p>If that was a mistake, you can undo it.</p>
                        <?php $button('undo', 'Undo: approve again', 'btn-primary'); ?>
                    <?php else: ?>
                        <p>The time for undoing it has passed.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (ParentApproval::otherAppsReady()
                    && in_array($state['status'], ['approved', 'redeemed', 'used'], true)): ?>
                    <h2>Websites and apps run by other companies</h2>
                    <?php if ($state['otherApps']): ?>
                        <p>You allow the child to use their account with them.</p>
                        <?php $button('stop_apps', 'Stop other companies\' apps', 'btn-secondary'); ?>
                    <?php else: ?>
                        <p>The child cannot use their account with them. SIGNula's own websites and apps work.</p>
                        <?php $button('allow_apps', 'Allow other companies\' apps', 'btn-secondary'); ?>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="mt-3"><a href="/parent-approval">Send me my links again</a></p>

            <?php elseif ($withLink): ?>
                <p>This link does not work now. It may have run out, been answered already, or been replaced by a newer
                    one in a later e-mail.</p>
                <p><a href="/parent-approval">Send me my links again</a></p>

            <?php else: ?>
                <p>Lost the link we e-mailed you? Type your e-mail address and we will send new ones.</p>
                <form method="POST" action="/parent-approval" id="lostLinkForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                    <input type="hidden" name="action" value="lost_link">
                    <div class="form-group mb-3">
                        <label for="parent_email" class="form-label">Your e-mail address</label>
                        <input type="email" class="form-control" id="parent_email" name="parent_email" required autocomplete="off">
                    </div>
                    <?php echo CaptchaVerifier::renderWidget('lostLinkForm'); ?>
                    <button type="submit" class="btn btn-primary btn-block">Send my links</button>
                </form>
            <?php endif; ?>

            <h2>Who this is</h2>
            <p>SIGNula is a sign-in service: one account that lets a person sign in to websites and apps. It is run by
                <?php echo $h($company); ?>. Contact: <a href="mailto:<?php echo $h($support); ?>"><?php echo $h($support); ?></a>.</p>

            <h2>What approving means</h2>
            <p>The child may have a SIGNula account and use it to sign in to SIGNula's own websites and apps. Websites
                and apps run by other companies work only if you allow it. A website or app they sign in to is told an
                identifier for them and can be given details from the account, such as their first name and e-mail
                address. While they are under 18, SIGNula does not give it their surname or photo. You can take your
                approval back, or change your choice about other companies, with your link until the child is old
                enough to agree for themselves.</p>

            <h2>What we hold, and for how long</h2>
            <ul>
                <li>Your e-mail address, encrypted, and a one-way fingerprint of it, used for limits and for "never
                    e-mail me again".</li>
                <li>Fingerprints of your link and the code, not the link or code themselves.</li>
                <li>Two dates: 31 December of the year the child turns 18, and of the year they can agree for
                    themselves. These show the year the child was born.</li>
                <li>Nothing else about the child. Once there is an account, the record of your approval is tied to
                    it.</li>
                <li>The messages we send you, which contain your address, link and code, until shortly after they
                    are sent (at most <?php echo (int) AgeCleanup::UNSENT_DAYS; ?> days if they cannot be sent).</li>
                <li>If you choose "never e-mail me again", the fingerprint of your address, for
                    <?php echo (int) AgeCleanup::BLOCK_YEARS; ?> years.</li>
                <li>Counts of requests, kept against a scrambled form of the browser and network address.</li>
            </ul>
            <p>A request nobody answers runs out after <?php echo (int) ParentApproval::DAYS; ?> days, and so does a
                code. We keep the record of an approval so that you can take it back, and delete it once the child is
                old enough to agree for themselves or the account is deleted. Records that were refused or ran out
                are deleted too. To see or delete data, you can also use our
                <a href="/legal/data-request">data request form</a>.</p>
        </div>
    </main>
</div>
</body>
</html>
