<?php
/**
 * Partner Registration
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @version    1.0.0
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'SessionManager.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'ActivityLogger.php';

$db = Database::getInstance();
$sessionManager = new SessionManager($db);

// A partner always has an owner, so only a signed-in person can create one
if (!$sessionManager->isLoggedIn()) {
    header('Location: /login?redirect=' . urlencode('/partners/register.php'));
    exit;
}

$userID = (int) $sessionManager->getUserID();
$userInfo = $sessionManager->getUserInfo();
$emailVerified = !empty($userInfo['emailVerified']);

$postString = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';

$error = '';
$success = '';
$form = [
    'company_name' => '',
    'contact_name' => trim(($userInfo['firstName'] ?? '') . ' ' . ($userInfo['lastName'] ?? '')),
    'email'        => (string) ($userInfo['email'] ?? ''),
    'website'      => '',
    'description'  => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($form) as $field) {
        $form[$field] = $postString($field);
    }
    $website = $form['website'];

    if (!SecurityUtils::verifyCSRFToken($postString('csrf_token'))) {
        http_response_code(403);
        $error = 'Your form has expired. Please try again.';
    } elseif (!$emailVerified) {
        $error = 'Please confirm your email address before applying.';
    } elseif ($form['company_name'] === '' || $form['contact_name'] === '' || $form['email'] === '') {
        $error = 'Please fill in all required fields';
    } elseif (mb_strlen($form['company_name']) > 255 || mb_strlen($form['contact_name']) > 255
        || mb_strlen($form['email']) > 255 || mb_strlen($website) > 255
        || mb_strlen($form['description']) > 5000) {
        $error = 'One of the fields is too long';
    } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email address';
    } elseif ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL)
        || !preg_match('#^https?://#i', $website))) {
        $error = 'The website must be a full http or https address';
    } else {
        try {
            $db->begin_transaction();

            // Locks the person's row, so that two clicks make one application
            $stmt = $db->prepare('SELECT userID FROM tblUsers WHERE userID = ? FOR UPDATE');
            $stmt->bind_param('i', $userID);
            $stmt->execute();
            $stmt->get_result();

            $stmt = $db->prepare("
                SELECT p.partnerID FROM tblPartnerTeamMembers m
                JOIN tblPartners p ON p.partnerID = m.partnerID
                WHERE m.userID = ? AND m.isRootAdmin = 1 AND p.status = 'pending'
            ");
            $stmt->bind_param('i', $userID);
            $stmt->execute();
            $hasPending = $stmt->get_result()->num_rows > 0;

            $stmt = $db->prepare('SELECT partnerID FROM tblPartners WHERE partnerEmail = ?');
            $stmt->bind_param('s', $form['email']);
            $stmt->execute();
            $emailUsed = $stmt->get_result()->num_rows > 0;

            if ($hasPending) {
                $error = 'You already have an application waiting for approval.';
            } elseif ($emailUsed) {
                $error = 'A partner with this email already exists';
            } else {
                $stmt = $db->prepare("
                    INSERT INTO tblPartners
                        (partnerName, partnerEmail, contactName, companyWebsite, directoryDescription,
                         accountTier, status)
                    VALUES (?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), 'free', 'pending')
                ");
                $stmt->bind_param('sssss', $form['company_name'], $form['email'], $form['contact_name'],
                    $website, $form['description']);
                $stmt->execute();
                $partnerID = (int) $stmt->insert_id;

                $stmt = $db->prepare("
                    INSERT INTO tblPartnerTeamMembers (partnerID, userID, role, isRootAdmin, status, joinedAt)
                    VALUES (?, ?, 'root-admin', 1, 'active', NOW())
                ");
                $stmt->bind_param('ii', $partnerID, $userID);
                $stmt->execute();

                $success = 'Registration successful! Your application is pending admin approval.';
            }

            $db->commit();

            if ($success !== '') {
                ActivityLogger::log($userID, 'partner_application_submitted', 'organization', 'info',
                    'Partner application submitted', ['partnerID' => $partnerID]);
            }
        } catch (mysqli_sql_exception $e) {
            $db->rollback();
            app_log('partner register: ' . $e->getMessage());
            $success = '';
            $error = 'Registration failed. Please try again.';
        }
    }
}

$csrfToken = SecurityUtils::generateCSRFToken();
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Partner Registration - SIGNula</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous">
    <style>
        body { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; }
        .register-card { max-width: 600px; margin: 50px auto; border-radius: 15px; box-shadow: 0 10px 40px rgba(0,0,0,0.3); }
    </style>
</head>
<body>
    <div class="container">
        <div class="card register-card">
            <div class="card-body p-5">
                <h2 class="text-center mb-4"><i class="fas fa-handshake me-2 text-primary"></i>Partner Registration</h2>
                <p class="text-center text-muted mb-4">Join the SIGNula partner program to access our authentication API</p>

                <?php if ($error): ?>
                    <div class="alert alert-danger"><i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="alert alert-success"><i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success); ?></div>
                    <div class="text-center mt-4">
                        <a href="dashboard.php" class="btn btn-primary">Go to Dashboard</a>
                    </div>
                <?php else: ?>
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrfToken); ?>">
                        <div class="mb-3">
                            <label class="form-label">Company Name <span class="text-danger">*</span></label>
                            <input type="text" name="company_name" class="form-control" maxlength="255" value="<?php echo $h($form['company_name']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Contact Name <span class="text-danger">*</span></label>
                            <input type="text" name="contact_name" class="form-control" maxlength="255" value="<?php echo $h($form['contact_name']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email <span class="text-danger">*</span></label>
                            <input type="email" name="email" class="form-control" maxlength="255" value="<?php echo $h($form['email']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Website</label>
                            <input type="url" name="website" class="form-control" maxlength="255" value="<?php echo $h($form['website']); ?>" placeholder="https://example.com">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea name="description" class="form-control" rows="3" placeholder="Tell us about your use case..." maxlength="5000"><?php echo $h($form['description']); ?></textarea>
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary btn-lg">
                                <i class="fas fa-paper-plane me-2"></i>Submit Application
                            </button>
                        </div>
                    </form>
                <?php endif; ?>

                <div class="text-center mt-4">
                    <small class="text-muted">Already registered? <a href="dashboard.php">Go to your dashboard</a></small>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
