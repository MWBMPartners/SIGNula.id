<?php
/**
 * Accept Team Invitation
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @version    1.0.0
 */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'SessionManager.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'AccessControl.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_backend' . DIRECTORY_SEPARATOR . 'ActivityLogger.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';

$db = Database::getInstance();
$sessionManager = new SessionManager($db);
$accessControl = new AccessControl($db, $sessionManager);

$token = $_GET['token'] ?? '';
$message = '';
$success = false;
$invitation = null;

// Validate token
if ($token) {
    $stmt = $db->prepare("
        SELECT i.*, p.partnerName AS companyName, p.isActive AS partnerIsActive, p.status AS partnerStatus
        FROM tblTeamInvitations i
        JOIN tblPartners p ON i.partnerID = p.partnerID
        WHERE i.invitationToken = ? AND i.status = 'pending'
    ");
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $invitation = $stmt->get_result()->fetch_assoc();

    if (!$invitation) {
        $message = 'This invitation is invalid or has already been used.';
    } elseif (strtotime($invitation['expiresAt']) < time()) {
        $message = 'This invitation has expired. Please request a new invitation from your team administrator.';
        $invitation = null; // no button, and the accept step below does nothing
    } elseif (empty($invitation['partnerIsActive']) || $invitation['partnerStatus'] !== 'active') {
        $message = 'This organization is not active, so the invitation cannot be accepted.';
        $invitation = null;
    }
}

// Handle acceptance
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accept']) && $invitation) {
    // 🛡️ Verify CSRF token
    if (!SecurityUtils::verifyCSRFToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $message = 'Invalid or expired security token. Please refresh and try again.';
    } else {
    // Must be logged in
    if (!$sessionManager->isLoggedIn()) {
        header('Location: /login?redirect=' . urlencode($_SERVER['REQUEST_URI']));
        exit;
    }

    $userID = $sessionManager->getUserID();
    $userInfo = $sessionManager->getUserInfo();

    // The address must be proven to be theirs (#179)
    if (empty($userInfo['emailVerified'])) {
        $message = 'Please confirm your email address first, then open the invitation link again.';
    } elseif (strtolower($userInfo['email']) !== strtolower($invitation['email'])) {
        $message = 'This invitation was sent to ' . htmlspecialchars($invitation['email']) . ' but you are logged in as ' . htmlspecialchars($userInfo['email']) . '. Please log in with the correct account.';
    } else {
        try {
            // Check if already a member
            $stmt = $db->prepare("
                SELECT memberID, status FROM tblPartnerTeamMembers
                WHERE partnerID = ? AND userID = ?
            ");
            $stmt->bind_param('ii', $invitation['partnerID'], $userID);
            $stmt->execute();

            // One row per person and organization: somebody removed earlier gets it back
            $member = $stmt->get_result()->fetch_assoc();

            if ($member && $member['status'] === 'active') {
                throw new Exception('You are already a member of this organization.');
            }
            if ($member && $member['status'] === 'suspended') {
                throw new Exception('Your membership of this organization is suspended. Please contact your administrator.');
            }

            // The plan's team limit, locked so two people cannot take the last
            // place. The invitation stays valid for another try
            Database::beginTransaction();
            Entitlements::lockPartner((int) $invitation['partnerID']);
            if (Entitlements::refusal((int) $invitation['partnerID'], Entitlements::TEAM) !== null) {
                Database::commit();
                throw new Exception('This team is full. Ask the person who invited you.');
            }

            // Add team member
            if ($member) {
                $stmt = $db->prepare("
                    UPDATE tblPartnerTeamMembers
                    SET role = ?, isRootAdmin = FALSE, permissions = NULL, status = 'active',
                        invitedBy = ?, joinedAt = NOW()
                    WHERE memberID = ?
                ");
                $stmt->bind_param('sii', $invitation['role'], $invitation['invitedBy'], $member['memberID']);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO tblPartnerTeamMembers
                    (partnerID, userID, role, status, invitedBy, joinedAt)
                    VALUES (?, ?, ?, 'active', ?, NOW())
                ");
                $stmt->bind_param('iisi',
                    $invitation['partnerID'],
                    $userID,
                    $invitation['role'],
                    $invitation['invitedBy']
                );
            }

            if (!$stmt->execute()) {
                throw new Exception('Failed to add you to the team. Please try again or contact support.');
            }

            // Mark invitation as accepted
            $stmt = $db->prepare("
                UPDATE tblTeamInvitations
                SET status = 'accepted', acceptedAt = NOW(), acceptedBy = ?
                WHERE invitationID = ?
            ");
            $stmt->bind_param('ii', $userID, $invitation['invitationID']);
            $stmt->execute();
            Database::commit();

            // Log activity
            $accessControl->logAdminAction('accept_invitation', 'partner', $invitation['partnerID'], [
                'userID' => $userID,
                'email' => $userInfo['email'],
                'role' => $invitation['role']
            ]);

            ActivityLogger::log(
                $userID,
                'team_invitation_accepted',
                'admin',
                'info',
                'User accepted team invitation',
                ['partnerID' => $invitation['partnerID'], 'role' => $invitation['role']]
            );

            $success = true;
            $message = 'Welcome to ' . htmlspecialchars($invitation['companyName']) . '! You have been added as a ' . htmlspecialchars($invitation['role']) . '.';

            // Redirect to partner dashboard after 3 seconds
            header("Refresh: 3; url=/partners/dashboard.php?partner=" . $invitation['partnerID']);
        } catch (mysqli_sql_exception $e) {
            Database::rollback();
            // Database text is for the log, not for the person
            app_log('accept-invite: ' . $e->getMessage());
            $message = 'Failed to add you to the team. Please try again or contact support.';
        } catch (Exception $e) {
            if (Database::inTransaction()) {
                Database::rollback();
            }
            $message = $e->getMessage();
        }
    }
    } // end CSRF else
}

// 🛡️ Generate CSRF token for forms
$csrfToken = SecurityUtils::generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accept Team Invitation - SIGNula</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous">
    <style>
        body {
            background: linear-gradient(135deg, #667eea, #764ba2);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .invite-card {
            max-width: 600px;
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.3);
        }
        .invite-header {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
            padding: 2rem;
            border-radius: 15px 15px 0 0;
            text-align: center;
        }
        .invite-icon {
            width: 80px;
            height: 80px;
            background: rgba(255,255,255,0.2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
        }
        .role-badge {
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-weight: 600;
            background: rgba(255,255,255,0.2);
            display: inline-block;
            margin-top: 0.5rem;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="invite-card">
            <?php if ($invitation && !$success): ?>
            <!-- Valid Invitation -->
            <div class="invite-header">
                <div class="invite-icon">
                    <i class="fas fa-envelope-open fa-3x"></i>
                </div>
                <h2>You're Invited!</h2>
                <p class="mb-0">Join <strong><?php echo htmlspecialchars($invitation['companyName']); ?></strong> on SIGNula</p>
                <span class="role-badge"><?php echo strtoupper($invitation['role']); ?></span>
            </div>

            <div class="card-body p-4">
                <?php if ($message): ?>
                <div class="alert alert-<?php echo $success ? 'success' : 'warning'; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
                <?php endif; ?>

                <div class="mb-4">
                    <h5><i class="fas fa-info-circle text-primary me-2"></i>Invitation Details</h5>
                    <ul class="list-unstyled ms-4">
                        <li class="mb-2">
                            <strong>Organization:</strong>
                            <?php echo htmlspecialchars($invitation['companyName']); ?>
                        </li>
                        <li class="mb-2">
                            <strong>Role:</strong>
                            <?php echo ucfirst($invitation['role']); ?>
                        </li>
                        <li class="mb-2">
                            <strong>Email:</strong>
                            <?php echo htmlspecialchars($invitation['email']); ?>
                        </li>
                        <li class="mb-2">
                            <strong>Expires:</strong>
                            <?php echo date('F j, Y g:i A', strtotime($invitation['expiresAt'])); ?>
                        </li>
                    </ul>
                </div>

                <div class="alert alert-info">
                    <small>
                        <i class="fas fa-shield-alt me-1"></i>
                        By accepting this invitation, you'll gain access to <?php echo htmlspecialchars($invitation['companyName']); ?>'s resources based on your assigned role.
                    </small>
                </div>

                <?php if ($sessionManager->isLoggedIn()): ?>
                    <?php
                    $userInfo = $sessionManager->getUserInfo();
                    if (strtolower($userInfo['email']) === strtolower($invitation['email'])):
                    ?>
                    <!-- Logged in with correct account -->
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <div class="d-grid gap-2">
                            <button type="submit" name="accept" class="btn btn-primary btn-lg">
                                <i class="fas fa-check me-2"></i>Accept Invitation
                            </button>
                            <a href="/partners/dashboard.php" class="btn btn-outline-secondary">
                                Maybe Later
                            </a>
                        </div>
                    </form>
                    <?php else: ?>
                    <!-- Wrong account -->
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        This invitation is for <strong><?php echo htmlspecialchars($invitation['email']); ?></strong>,
                        but you're logged in as <strong><?php echo htmlspecialchars($userInfo['email']); ?></strong>.
                    </div>
                    <div class="d-grid gap-2">
                        <a href="<?php echo htmlspecialchars(SecurityUtils::logoutUrl($_SERVER['REQUEST_URI']), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">
                            <i class="fas fa-sign-out-alt me-2"></i>Log Out & Sign In With Correct Account
                        </a>
                    </div>
                    <?php endif; ?>
                <?php else: ?>
                    <!-- Not logged in -->
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        You need to sign in with a SIGNula account to accept this invitation.
                    </div>
                    <div class="d-grid gap-2">
                        <a href="/login?redirect=<?php echo urlencode($_SERVER['REQUEST_URI']); ?>" class="btn btn-primary btn-lg">
                            <i class="fas fa-sign-in-alt me-2"></i>Sign In to Accept
                        </a>
                        <a href="/register" class="btn btn-outline-primary">
                            <i class="fas fa-user-plus me-2"></i>Create Account
                        </a>
                        <small class="text-muted text-center">New here? Once your account is ready, open the invitation link again.</small>
                    </div>
                <?php endif; ?>
            </div>

            <?php elseif ($success): ?>
            <!-- Invitation Accepted -->
            <div class="invite-header">
                <div class="invite-icon">
                    <i class="fas fa-check-circle fa-3x"></i>
                </div>
                <h2>Welcome Aboard!</h2>
            </div>

            <div class="card-body p-4 text-center">
                <div class="alert alert-success">
                    <i class="fas fa-check-circle me-2"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>

                <p class="text-muted">Redirecting you to your dashboard...</p>

                <div class="spinner-border text-primary mt-3" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
            </div>

            <?php else: ?>
            <!-- Invalid/Expired Invitation -->
            <div class="invite-header">
                <div class="invite-icon">
                    <i class="fas fa-exclamation-triangle fa-3x"></i>
                </div>
                <h2>Invalid Invitation</h2>
            </div>

            <div class="card-body p-4">
                <div class="alert alert-danger">
                    <i class="fas fa-times-circle me-2"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>

                <div class="d-grid gap-2">
                    <a href="/partners/dashboard.php" class="btn btn-primary">
                        <i class="fas fa-home me-2"></i>Go to Dashboard
                    </a>
                    <a href="mailto:support@signula.id" class="btn btn-outline-secondary">
                        <i class="fas fa-envelope me-2"></i>Contact Support
                    </a>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="text-center mt-4">
            <a href="https://signula.com" class="text-white text-decoration-none">
                <small>&copy; 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.</small>
            </a>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" integrity="sha384-C6RzsynM9kWDrMNeT87bh95OGNyZPhcTNXj1NW7RuBCsyN/o0jlpcV8Qyq46cDfL" crossorigin="anonymous"></script>
</body>
</html>
