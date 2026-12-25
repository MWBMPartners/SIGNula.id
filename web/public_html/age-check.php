<?php
/**
 * ============================================================================
 * 🎂 SIGNula - Date of birth, asked for the age rule (#170)
 * ============================================================================
 *
 * Purpose: /age-check, asked before an e-mail address or a name on a new
 *          account, and once of each existing account after it signs in
 * PHP Version: 8.3+
 *
 * 🔒 The date of birth and country are used for this request only. They must
 *    never reach the database, the session, a log, an error report or a URL.
 *    That is why they are taken out of $_POST before anything else is loaded
 *    (ErrorLogger records $_POST). A parent's address and code are taken out
 *    the same way.
 *
 * Where a parent is needed, this page also asks them (ParentApproval::ask())
 * and, for somebody with no account yet, takes their code.
 *
 * Deliberately says nothing about which ages may have an account.
 *
 * @package    SIGNula
 * ============================================================================
 */

$birthDate = is_string($_POST['birth_date'] ?? null) ? $_POST['birth_date'] : '';
$country = is_string($_POST['country'] ?? null) ? $_POST['country'] : '';
$parentEmail = is_string($_POST['parent_email'] ?? null) ? $_POST['parent_email'] : '';
$parentCode = is_string($_POST['parent_code'] ?? null) ? $_POST['parent_code'] : '';
unset($_POST['birth_date'], $_POST['country'], $_POST['parent_email'], $_POST['parent_code'],
    $_REQUEST['birth_date'], $_REQUEST['country'], $_REQUEST['parent_email'], $_REQUEST['parent_code']);

// 🚀 Bootstrap the application
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'AgeGate.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'ParentApproval.php';

// 🔙 Where to go back to afterwards, and the provider to start again with
$returnTo = sanitizeRedirectUrl($_GET['redirect'] ?? null, '');
$provider = $_GET['provider'] ?? '';
$provider = in_array($provider, ['google', 'microsoft', 'facebook', 'apple', 'oidc', 'lastpass'], true) ? $provider : '';

$next = $provider !== ''
    ? '/oauth/authorize?provider=' . $provider . '&purpose=signin'
        . ($returnTo !== '' ? '&redirect=' . urlencode($returnTo) : '')
    : '/register' . ($returnTo !== '' ? '?redirect=' . urlencode($returnTo) : '');

// redirect() returns once output has started, so each one is followed by exit
$userID = Auth::getCurrentUserID();
$existing = $userID !== null;
$ageStatus = null;
if ($existing) {
    // Only an account that still owes an answer stays here
    $onwards = $returnTo !== '' ? $returnTo : '/dashboard';
    if (!AgeRule::isDue($userID)) {
        redirect($onwards);
        exit;
    }
    $ageStatus = Database::fetchOne("SELECT ageStatus FROM tblUsers WHERE userID = ?", [$userID], 'i')['ageStatus'] ?? null;
    if ($ageStatus === 'refused' || $ageStatus === 'withdrawn') {
        Auth::logout();
        redirect('/login');
        exit;
    }
} elseif (!AgeRule::isOn()) {
    redirect($next);
    exit;
}

header('Cache-Control: no-store');

$error = null;
$notice = null;
// date | confirm | refused | needs-parent | unavailable
// and for an existing account: waiting | closed | review
$view = 'date';
$shownDate = '';
$askCountry = false;

// A step about a parent (asking one, or their code), not about the date
$step = is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
$step = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($step, ['ask', 'code'], true) ? $step : '';
$parentReady = AgeRule::ready() && ParentApproval::ready();
// Only for somebody whose own answer, in this browser, needs a parent
$pending = $existing ? null : AgeGate::parentPending();

if (!AgeRule::ready()) {
    $view = 'unavailable';
} elseif ($step !== '' && ($ageStatus === 'waiting_parent' || ($pending !== null && !AgeGate::isBlocked()))) {
    $view = $existing ? 'waiting' : 'needs-parent';
    if (!SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $error = 'Your page had expired. Please try again.';
    } elseif (!$parentReady) {
        $error = 'This is not available at the moment. Please try again later.';
    } elseif ($step === 'ask') {
        $captcha = CaptchaVerifier::verify();
        if (!$captcha['success']) {
            $error = 'Please complete the security check and try again.';
        } else {
            $answer = ParentApproval::ask(
                $parentEmail,
                AgeGate::browserKey(),
                getClientIP(),
                $userID,
                $pending['childUntil'] ?? null,
                $pending['parentUntil'] ?? null
            );
            if ($answer === 'sent') {
                $notice = 'If that address can be sent a message, one is on its way. The request lapses after '
                    . ParentApproval::DAYS . ' days.' . ($existing
                        ? ' Your account opens when they approve.'
                        : ' When they approve, they are e-mailed a code. Type it below.');
            } else {
                $error = [
                    'invalid' => 'That does not look like an e-mail address we can use.',
                    'same_address' => 'That is your own address. Please give your parent\'s or guardian\'s.',
                    'too_many' => 'Too many requests from here today. Please try again tomorrow.',
                ][$answer] ?? 'We cannot send that at the moment. Please try again later.';
            }
        }
    } elseif (!$existing) {
        $taken = ParentApproval::redeem($parentCode, AgeGate::browserKey(), getClientIP());
        if ($taken['result'] === 'ok') {
            // The later of this child's own dates and the code's
            AgeGate::grantWithApproval(
                $taken['ticket'],
                max((string) $pending['childUntil'], (string) $taken['childUntil']) ?: null,
                max((string) $pending['parentUntil'], (string) $taken['parentUntil']) ?: null
            );
            redirect($next);
            exit;
        }
        $error = [
            'wrong' => 'That code does not work. It may have run out or been used already. Your parent or guardian '
                . 'can send a new one from the page linked in their e-mail.',
            'too_many' => 'Too many tries. Please try again in an hour.',
        ][$taken['result']] ?? 'We cannot check the code at the moment. Please try again later.';
    }
} elseif ($ageStatus === 'waiting_parent') {
    // Asked already: the date is not asked a second time
    $view = 'waiting';
} elseif (!$existing && AgeGate::isBlocked()) {
    // The 24-hour hold is on new sign-ups only
    $view = 'refused';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $answer = is_string($_POST['answer'] ?? null) ? $_POST['answer'] : '';

    if (!SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $error = 'Your page had expired. Please enter your date of birth again.';
    } elseif ($answer !== 'change') {
        $today = new DateTimeImmutable('today');
        try {
            $askCountry = AgeRule::countryMatters($birthDate, $today);
            $countryGiven = isset(AgeRule::COUNTRIES[$country]);

            if ($answer !== 'yes' || ($askCountry && !$countryGiven)) {
                $view = 'confirm';
                $shownDate = (new DateTimeImmutable($birthDate))->format('j F Y');
                if ($answer === 'yes') {
                    $error = 'Please choose where you live.';
                }
            } else {
                $result = AgeRule::decide($birthDate, $askCountry ? $country : AgeRule::ELSEWHERE, $today);

                if ($existing) {
                    $view = AgeGate::answerForAccount($userID, $result);
                    if ($view === 'account') {
                        redirect($onwards);
                        exit;
                    }
                    if ($view === 'closed') {
                        AgeGate::block();
                    }
                } elseif ($result['outcome'] === AgeRule::ACCOUNT) {
                    AgeGate::grant($result['childUntil']);
                    redirect($next);
                    exit;
                } elseif ($result['outcome'] === AgeRule::REFUSED) {
                    AgeGate::block();
                    $view = 'refused';
                } else {
                    AgeGate::needsParent($result['childUntil'], $result['parentUntil']);
                    $view = 'needs-parent';
                }
            }
        } catch (InvalidArgumentException $e) {
            $error = 'Please enter a real date of birth.';
        }
    }
}

// A code step posted after the half hour ran out: start again, and say so
if ($step !== '' && $view === 'date') {
    $error = 'Your page had expired. Please enter your date of birth again.';
}

$deleteOn = $view === 'waiting'
    ? Database::fetchOne(
        "SELECT deletionScheduledFor AS d FROM tblUsers WHERE userID = ?",
        [$userID],
        'i'
    )['d'] ?? null
    : null;
$askParent = in_array($view, ['needs-parent', 'waiting'], true) && $parentReady;
$backToApp = in_array($view, ['refused', 'needs-parent', 'waiting', 'closed'], true) && $returnTo !== ''
    ? AgeGate::backToApp($returnTo) : null;
$action = '/age-check?' . http_build_query(array_filter(['provider' => $provider, 'redirect' => $returnTo]));
// (not after closing: that would start a session again for nothing)
$csrfToken = $view === 'closed' ? '' : SecurityUtils::generateCSRFToken();
$heading = $existing ? 'Your date of birth' : 'Create Account';
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $h($heading); ?> - SIGNula</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link rel="stylesheet" href="/assets/css/main.css">
    <?php echo $askParent ? CaptchaVerifier::getRequiredScripts() : ''; ?>
</head>
<body>
<div class="auth-layout">
    <main class="auth-container">
        <div class="auth-card">
            <div class="auth-card-header">
                <h1><?php echo $h($heading); ?></h1>
            </div>

            <?php if ($error !== null): ?>
                <div class="alert alert-danger" role="alert"><?php echo $h($error); ?></div>
            <?php endif; ?>
            <?php if ($notice !== null): ?>
                <div class="alert alert-success" role="status"><?php echo $h($notice); ?></div>
            <?php endif; ?>

            <?php if ($view === 'date'): ?>
                <form method="POST" action="<?php echo $h($action); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                    <?php if ($existing): ?>
                        <p>We now ask everybody once. We check the date and do not keep it.</p>
                    <?php endif; ?>
                    <div class="form-group mb-3">
                        <label for="birth_date" class="form-label">Your date of birth</label>
                        <input type="date" class="form-control" id="birth_date" name="birth_date" required autocomplete="off">
                    </div>
                    <button type="submit" class="btn btn-primary btn-block btn-lg">Continue</button>
                </form>

            <?php elseif ($view === 'confirm'): ?>
                <form method="POST" action="<?php echo $h($action); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                    <input type="hidden" name="birth_date" value="<?php echo $h($birthDate); ?>">
                    <p>You entered <strong><?php echo $h($shownDate); ?></strong>. Is that right?</p>
                    <?php if ($existing): ?>
                        <p>Please check it: your answer decides whether your account can stay open.</p>
                    <?php endif; ?>
                    <?php if ($askCountry): ?>
                        <div class="form-group mb-3">
                            <label for="country" class="form-label">Where do you live?</label>
                            <select class="form-control" id="country" name="country">
                                <option value="">Choose...</option>
                                <?php foreach (AgeRule::COUNTRIES as $code => $name): ?>
                                    <option value="<?php echo $h($code); ?>"><?php echo $h($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <button type="submit" name="answer" value="yes" class="btn btn-primary btn-block btn-lg">Yes, that is right</button>
                    <button type="submit" name="answer" value="change" class="btn btn-link btn-block">No, change it</button>
                </form>

            <?php elseif ($view === 'refused'): ?>
                <p>Sorry, we cannot create an account for you.</p>

            <?php elseif ($view === 'needs-parent' || $view === 'waiting'): ?>
                <?php if ($view === 'waiting'): ?>
                    <p>Your account needs a parent's or guardian's approval, and cannot be used until they give it.</p>
                    <?php if ($deleteOn !== null): ?>
                        <p>If none is given, the account is deleted on <strong><?php
                            echo $h(date('j F Y', strtotime($deleteOn))); ?></strong>.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p>You need a parent's or guardian's approval for an account. We have not created one.</p>
                <?php endif; ?>

                <?php if ($askParent): ?>
                    <form method="POST" action="<?php echo $h($action); ?>" id="parentAskForm">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                        <input type="hidden" name="step" value="ask">
                        <div class="form-group mb-3">
                            <label for="parent_email" class="form-label">Your parent's or guardian's e-mail address</label>
                            <input type="email" class="form-control" id="parent_email" name="parent_email" required autocomplete="off">
                            <small class="text-muted">We send them a link. It does not say your name.</small>
                        </div>
                        <?php echo CaptchaVerifier::renderWidget('parentAskForm'); ?>
                        <button type="submit" class="btn btn-primary btn-block btn-lg">Ask them</button>
                    </form>
                    <?php if ($view === 'needs-parent'): ?>
                        <form method="POST" action="<?php echo $h($action); ?>" class="mt-4">
                            <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                            <input type="hidden" name="step" value="code">
                            <div class="form-group mb-3">
                                <label for="parent_code" class="form-label">Code from your parent or guardian</label>
                                <input type="text" class="form-control" id="parent_code" name="parent_code" required autocomplete="off" autocapitalize="characters">
                                <small class="text-muted">You can close this page and come back with the code later.</small>
                            </div>
                            <button type="submit" class="btn btn-secondary btn-block">Use the code</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <p>Asking for approval is not available at the moment. Please try again later.</p>
                <?php endif; ?>

                <?php if ($view === 'waiting'): ?>
                    <p class="mt-3">You can sign out, get a copy of your data or delete the account. If you typed your date of birth wrongly, please contact support.</p>
                    <a href="/settings/privacy" class="btn btn-secondary btn-block">Get my data or delete my account</a>
                <?php endif; ?>

            <?php elseif ($view === 'closed'): ?>
                <p>Sorry, we cannot keep your account open. You have been signed out, and the account will be deleted.</p>
                <p>If you typed your date of birth wrongly, we can put it right: we have e-mailed you how.</p>

            <?php elseif ($view === 'review'): ?>
                <p>This answer needs checking by a person, so nothing has been changed. The site's administrators have been told.</p>
                <p>If you typed the date wrongly, <a href="<?php echo $h($action); ?>">enter it again</a>.</p>

            <?php else: ?>
                <p><?php echo $h(AgeGate::UNAVAILABLE_MESSAGE); ?></p>
            <?php endif; ?>

            <?php if ($backToApp !== null): ?>
                <a href="<?php echo $h($backToApp); ?>" class="btn btn-primary btn-block">Back to the app</a>
            <?php endif; ?>
        </div>

        <div class="text-center" style="color: white;">
            <?php if ($existing && $view !== 'closed'): ?>
                <a href="<?php echo $h(SecurityUtils::logoutUrl()); ?>" style="color: white; font-weight: 600;">Sign out</a>
            <?php elseif (!$existing): ?>
                Already have an account?
                <a href="/login<?php echo $returnTo !== '' ? $h('?redirect=' . urlencode($returnTo)) : ''; ?>" style="color: white; font-weight: 600;">Sign in</a>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>
