-- ============================================================================
-- SIGNula Database Migration 063
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🚪 App logout (OpenID Connect RP-Initiated and Back-Channel Logout):
--   * which sign-in session each authorisation code and refresh token belongs to
--   * the "sid" each app was given for a session
--   * each app's back-channel address and after-sign-out addresses
--   * logout messages waiting to be delivered (retried by cron)
-- Every step is skipped when already done, so this is safe to run again.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `tblOAuthSessions` (
    `sid` CHAR(32) NOT NULL PRIMARY KEY COMMENT 'Session ID as one app knows it (ID token claim)',
    `userSessionID` BIGINT UNSIGNED NOT NULL COMMENT 'tblUserSessions.sessionID',
    `userID` BIGINT UNSIGNED NOT NULL,
    `clientID` BIGINT UNSIGNED NOT NULL,
    `sub` VARCHAR(255) NOT NULL COMMENT 'Subject the app knows the person by',
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `endedAt` DATETIME NULL,
    UNIQUE KEY `uq_session_client` (`userSessionID`, `clientID`),
    KEY `idx_user` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Per-app session identifiers';

CREATE TABLE IF NOT EXISTS `tblOAuthClientLogoutUris` (
    `logoutUriID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `clientID` BIGINT UNSIGNED NOT NULL,
    `redirectURI` VARCHAR(500) NOT NULL COMMENT 'post_logout_redirect_uri, matched exactly',
    KEY `idx_client` (`clientID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Registered after-sign-out addresses';

CREATE TABLE IF NOT EXISTS `tblOAuthLogoutDeliveries` (
    `deliveryID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `clientID` BIGINT UNSIGNED NOT NULL,
    `userID` BIGINT UNSIGNED NOT NULL,
    `sub` VARCHAR(255) NOT NULL,
    `sid` CHAR(32) NULL COMMENT 'NULL means every session of this subject',
    `reason` VARCHAR(40) NOT NULL,
    `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `nextAttemptAt` DATETIME NOT NULL,
    `deliveredAt` DATETIME NULL,
    `failedAt` DATETIME NULL COMMENT 'Given up',
    `lastError` VARCHAR(255) NULL,
    `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_due` (`deliveredAt`, `failedAt`, `nextAttemptAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Back-channel logout queue';

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOAuthClients' AND COLUMN_NAME = 'backchannelLogoutURI') = 0,
    'ALTER TABLE `tblOAuthClients` ADD COLUMN `backchannelLogoutURI` VARCHAR(500) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOAuthAuthCodes' AND COLUMN_NAME = 'userSessionID') = 0,
    'ALTER TABLE `tblOAuthAuthCodes` ADD COLUMN `userSessionID` BIGINT UNSIGNED NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblRefreshTokens' AND COLUMN_NAME = 'userSessionID') = 0,
    'ALTER TABLE `tblRefreshTokens` ADD COLUMN `userSessionID` BIGINT UNSIGNED NULL, ADD INDEX `idx_userSessionID` (`userSessionID`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`) VALUES
('oidc.logout.revoke_offline_access', '0', 'boolean', 'oauth', 0, 'Signing out of one session also revokes offline_access refresh tokens (the standard says it should not)'),
('oidc.logout.hint_max_age', '2592000', 'integer', 'oauth', 0, 'How long after expiry an ID token is still accepted as a sign-out hint (seconds)');

SELECT '✅ Migration 063_app_logout.sql completed successfully' AS Result;
