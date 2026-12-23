-- ============================================================================
-- SIGNula Database Migration 056
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🚦 Separate, higher limits for the OAuth token endpoint. Safe to run again.
-- ============================================================================
INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('oauth.rate_limit.window_seconds', '900', 'integer', 'oauth', FALSE, 'Rate-limit window (seconds) for /oauth/token'),
    ('oauth.rate_limit.token_per_ip', '600', 'integer', 'oauth', FALSE, 'Max /oauth/token requests per IP address per window'),
    ('oauth.rate_limit.token_per_client', '600', 'integer', 'oauth', FALSE, 'Max /oauth/token requests per client ID per window');

SELECT '✅ Migration 056_oauth_token_rate_limits.sql completed successfully' AS Result;
