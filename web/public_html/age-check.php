<?php
/**
 * ============================================================================
 * 🎂 SIGNula - Date of birth, asked before a new account (#170)
 * ============================================================================
 *
 * Purpose: /age-check, asked before an e-mail address or a name
 * PHP Version: 8.3+
 *
 * 🔒 The date of birth and country are used for this request only. They must
 *    never reach the database, the session, a log, an error report or a URL.
 *    That is why they are taken out of $_POST before anything else is loaded
 *    (ErrorLogger records $_POST).
 *
 * Deliberately says nothing about which ages may have an account.
 *
 * @package    SIGNula
 * ============================================================================
 */

$birthDate = is_string($_POST['birth_date'] ?? null) ? $_POST['birth_date'] : '';
$country = is_string($_POST['country'] ?? null) ? $_POST['country'] : '';
unset($_POST['birth_date'], $_POST['country'], $_REQUEST['birth_date'], $_REQUEST['country']);

// 🚀 Bootstrap the application
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once ROOT_DIR . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'auth'
    . DIRECTORY_SEPARATOR . 'AgeGate.php';

// 🔙 Where to go back to afterwards, and the provider to start again with
$returnTo = sanitizeRedirectUrl($_GET['redirect'] ?? null, '');
$provider = $_GET['provider'] ?? '';
$provider = in_array($provider, ['google', 'microsoft', 'facebook', 'apple', 'oidc', 'lastpass'], true) ? $provider : '';

$next = $provider !== ''
    ? '/oauth/authorize?provider=' . $provider . '&purpose=signin'
        . ($returnTo !== '' ? '&redirect=' . urlencode($returnTo) : '')
    : '/register' . ($returnTo !== '' ? '?redirect=' . urlencode($returnTo) : '');

// redirect() returns once output has started, so each one is followed by exit
if (Auth::isAuthenticated()) {
    redirect($returnTo !== '' ? $returnTo : '/dashboard');
    exit;
}
if (!AgeRule::isOn()) {
    redirect($next);
    exit;
}

header('Cache-Control: no-store');

$error = null;
// date | confirm | refused | needs-parent | unavailable
$view = 'date';
$shownDate = '';
$askCountry = false;

if (!AgeRule::ready()) {
    $view = 'unavailable';
} elseif (AgeGate::isBlocked()) {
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

                if ($result['outcome'] === AgeRule::ACCOUNT) {
                    AgeGate::grant($result['childUntil']);
                    redirect($next);
                    exit;
                }
                if ($result['outcome'] === AgeRule::REFUSED) {
                    AgeGate::block();
                    $view = 'refused';
                } else {
                    AgeGate::clear();
                    $view = 'needs-parent';
                }
            }
        } catch (InvalidArgumentException $e) {
            $error = 'Please enter a real date of birth.';
        }
    }
}

$backToApp = $view === 'refused' && $returnTo !== '' ? AgeGate::backToApp($returnTo) : null;
$action = '/age-check?' . http_build_query(array_filter(['provider' => $provider, 'redirect' => $returnTo]));
$csrfToken = SecurityUtils::generateCSRFToken();
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - SIGNula</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
<div class="auth-layout">
    <main class="auth-container">
        <div class="auth-card">
            <div class="auth-card-header">
                <h1>Create Account</h1>
            </div>

            <?php if ($error !== null): ?>
                <div class="alert alert-danger" role="alert"><?php echo $h($error); ?></div>
            <?php endif; ?>

            <?php if ($view === 'date'): ?>
                <form method="POST" action="<?php echo $h($action); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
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

            <?php elseif ($view === 'needs-parent'): ?>
                <p>You need a parent's or guardian's approval for an account. That is not available yet, so we have not created one.</p>

            <?php else: ?>
                <p><?php echo $h(AgeGate::UNAVAILABLE_MESSAGE); ?></p>
            <?php endif; ?>

            <?php if ($backToApp !== null): ?>
                <a href="<?php echo $h($backToApp); ?>" class="btn btn-primary btn-block">Back to the app</a>
            <?php endif; ?>
        </div>

        <div class="text-center" style="color: white;">
            Already have an account?
            <a href="/login<?php echo $returnTo !== '' ? $h('?redirect=' . urlencode($returnTo)) : ''; ?>" style="color: white; font-weight: 600;">Sign in</a>
        </div>
    </main>
</div>
</body>
</html>
