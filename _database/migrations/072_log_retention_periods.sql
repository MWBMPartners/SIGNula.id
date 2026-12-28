-- ============================================================================
-- 072: how long activity and security logs are kept (#186)
--
-- cron/maintenance.php deletes rows older than these, for good. They match the
-- privacy page and pricing page. A value that is missing, not a number or shorter than the
-- privacy page states deletes nothing. Platinum and Enterprise are sold as
-- unlimited: empty keeps everything until a number of years is set. Safe to run twice.
-- ============================================================================

INSERT IGNORE INTO `tblSettings`
    (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `isSensitive`, `description`)
VALUES
    ('logs.activity.retention_days_free', '30', 'integer', 'system', FALSE, 'Days activity log rows are kept on the Free plan (30 or more)'),
    ('logs.activity.retention_days_basic', '90', 'integer', 'system', FALSE, 'Days activity log rows are kept on the Basic plan (90 or more)'),
    ('logs.activity.retention_years_premium', '1', 'integer', 'system', FALSE, 'Years activity log rows are kept on Premium, plans not named and rows with no person'),
    ('logs.activity.retention_years_pro', '2', 'integer', 'system', FALSE, 'Years activity log rows are kept on Pro and Business (2 or more)'),
    ('logs.activity.retention_years_enterprise', '', 'string', 'system', FALSE, 'Years activity log rows are kept on Platinum and Enterprise; empty keeps them'),
    ('logs.security.retention_years', '7', 'integer', 'system', FALSE, 'Years security log rows and security alerts are kept (7 or more)');

SELECT '✅ Migration 072_log_retention_periods.sql completed successfully' AS Result;
