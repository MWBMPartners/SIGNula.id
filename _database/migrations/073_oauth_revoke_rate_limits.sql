-- ============================================================================
-- SIGNula Database Migration 073
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🚦 Limits of their own for the OAuth revocation endpoint. Safe to run again.
-- ============================================================================
INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('oauth.rate_limit.revoke_per_ip', '600', 'integer', 'oauth', FALSE, 'Max /oauth/revoke requests per IP address per window'),
    ('oauth.rate_limit.revoke_per_client', '600', 'integer', 'oauth', FALSE, 'Max /oauth/revoke requests per client ID per window');

SELECT '✅ Migration 073_oauth_revoke_rate_limits.sql completed successfully' AS Result;
