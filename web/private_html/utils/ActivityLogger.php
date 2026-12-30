<?php
/**
 * ============================================================================
 * 📝 SIGNula - Activity Logger
 * ============================================================================
 *
 * Purpose: Log user and system activities for audit and debugging
 * PHP Version: 8.3+
 *
 * @package    SIGNula
 * @subpackage Utils
 * @version    1.0.0
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

/**
 * 📊 Activity Logger Class
 *
 * Logs all user and system activities to database for audit trail.
 */
class ActivityLogger
{
    /**
     * 📝 Log Activity
     *
     * @param int|null $userID User ID (null for system events)
     * @param string $activityType Activity type
     * @param string $category Activity category
     * @param string $severity Severity level
     * @param string $description Activity description
     * @param array $metadata Additional metadata
     * @param int|null $sessionID Session ID
     * @return bool Success status
     */
    public static function log(
        ?int $userID,
        string $activityType,
        string $category = 'other',
        string $severity = 'info',
        string $description = '',
        array $metadata = [],
        ?int $sessionID = null
    ): bool {
        try {
            // Get session ID from current session if not provided
            if ($sessionID === null && isset($_SESSION['session_id'])) {
                $sessionID = $_SESSION['session_id'];
            }

            // The column takes info, notice, warning, error or critical; alert
            // levels are translated so the entry is not refused
            $severity = ['low' => 'notice', 'medium' => 'warning', 'high' => 'error'][$severity] ?? $severity;

            // Get request information
            $requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
            // LogScrubber decides what is kept (#186). The IP address stays
            // whole here: sign-in alerts and lock-outs compare it.
            $requestURL = LogScrubber::url(getCurrentURL());
            $requestHeaders = LogScrubber::headers($_SERVER);

            $query = "
                INSERT INTO tblActivityLog (
                    userID, sessionID, activityType, activityCategory,
                    severity, description, metadata,
                    ipAddress, userAgent, requestMethod, requestURL,
                    requestHeaders, success, createdAt
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE, NOW())
            ";

            Database::query($query, [
                $userID,
                $sessionID,
                $activityType,
                $category,
                $severity,
                LogScrubber::text($description),
                json_encode(LogScrubber::data($metadata), JSON_UNESCAPED_UNICODE),
                getClientIP(),
                LogScrubber::userAgent(getUserAgent()),
                $requestMethod,
                $requestURL,
                json_encode($requestHeaders, JSON_UNESCAPED_UNICODE)
            ], 'iissssssssss');

            return true;

        } catch (Exception $e) {
            app_log("Activity logging failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * 📝 Log something the signed-in person did for a partner organisation
     *
     * The partner APIs call this on an instance, after their change is saved.
     *
     * @param string $activityType Activity type
     * @param string $description Activity description
     * @param array $metadata Additional metadata
     * @return bool Success status
     */
    public function logActivity(string $activityType, string $description, array $metadata = []): bool
    {
        $userID = class_exists('Auth') ? Auth::getCurrentUserID() : null;

        return self::log($userID, $activityType, 'organization', 'info', $description, $metadata);
    }
}

// ✅ ActivityLogger loaded successfully
