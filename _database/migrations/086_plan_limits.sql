-- ============================================================================
-- SIGNula Database Migration 086
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🎟️ Plan limits. Adds rows and switches things on or off; deletes nothing.
-- Safe to run again. Runs on MySQL 8 and MariaDB.
--
--   * apps.max and team.members rows for every plan (existing rows are kept)
--   * API speed rows for the plan names that had none
--   * catalogue entries for features nothing provides are switched off
--   * Free, Basic, Premium and Pro stay on sale; Enterprise is "Contact us"
--   * limits are watched (logged) but not enforced: entitlements.log_only is
--     left as it is, and the owner switches it off
-- ============================================================================

INSERT IGNORE INTO `tblFeatureCatalog`
    (`featureKey`, `featureName`, `featureDescription`, `valueType`, `unitLabel`, `category`, `tierClass`, `isActive`, `sortOrder`)
VALUES
    ('team.members', 'Team members', 'People on a partner team, the owner included', 'limit', 'members', 'api', 'table_stakes', 1, 65);

UPDATE `tblFeatureCatalog` SET `isActive` = 0 WHERE `featureKey` IN (
    'oauth.link_providers', 'mau.included', 'api.rate_limit', 'api.calls_month', 'logs.retention_days',
    'webhooks.max_endpoints', 'support.level', 'branding.custom', 'branding.remove_badge', 'orgs.enabled',
    'orgs.max', 'orgs.seats', 'authz.rbac', 'sso.enterprise_connections', 'scim.enabled', 'compliance.pack',
    'logs.siem_stream', 'mfa.adaptive', 'sla.level', 'branding.whitelabel', 'data.residency', 'legal.custom',
    'support.dedicated');

-- valueLimit NULL here means unlimited
INSERT INTO `tblPlanFeatures` (`planScope`, `planID`, `featureID`, `valueLimit`, `isUnlimited`, `effectiveFrom`)
SELECT 'global', t.tierID, c.featureID, v.n, v.n IS NULL, '2026-01-01'
  FROM (          SELECT 'free' AS slug, 'apps.max' AS feature, 2 AS n
        UNION ALL SELECT 'basic',      'apps.max',     5
        UNION ALL SELECT 'premium',    'apps.max',     10
        UNION ALL SELECT 'pro',        'apps.max',     20
        UNION ALL SELECT 'starter',    'apps.max',     5
        UNION ALL SELECT 'business',   'apps.max',     100
        UNION ALL SELECT 'platinum',   'apps.max',     NULL
        UNION ALL SELECT 'enterprise', 'apps.max',     NULL
        UNION ALL SELECT 'free',       'team.members', 5
        UNION ALL SELECT 'basic',      'team.members', 10
        UNION ALL SELECT 'premium',    'team.members', 25
        UNION ALL SELECT 'pro',        'team.members', 50
        UNION ALL SELECT 'starter',    'team.members', 10
        UNION ALL SELECT 'business',   'team.members', 200
        UNION ALL SELECT 'platinum',   'team.members', 200
        UNION ALL SELECT 'enterprise', 'team.members', NULL) v
  JOIN `tblSubscriptionTiers` t ON t.tierSlug = v.slug
  JOIN `tblFeatureCatalog` c ON c.featureKey = v.feature
 WHERE NOT EXISTS (SELECT 1 FROM `tblPlanFeatures` p
                    WHERE p.planScope = 'global' AND p.planID = t.tierID AND p.featureID = c.featureID);

INSERT INTO `tblRateLimitConfig`
    (`identifierType`, `endpoint`, `tier`, `requestsPerHour`, `requestsPerMinute`, `burstLimit`, `burstWindow`, `description`)
SELECT 'api_key', 'global', v.tier, v.perHour, v.perMinute, v.burst, 10, 'API keys, by plan'
  FROM (          SELECT 'pro' AS tier, 75000 AS perHour, 3000 AS perMinute, 750 AS burst
        UNION ALL SELECT 'starter',  10000,  500,  200
        UNION ALL SELECT 'business', 75000,  3000, 750
        UNION ALL SELECT 'platinum', 100000, 5000, 1000) v
 WHERE NOT EXISTS (SELECT 1 FROM `tblRateLimitConfig` r
                    WHERE r.identifierType = 'api_key' AND r.endpoint = 'global' AND r.tier = v.tier);

-- Once only, so that running this again does not undo what the owner has since
-- switched: the marker is written last
UPDATE `tblSubscriptionTiers` SET `isActive` = 0
 WHERE `tierSlug` IN ('starter', 'business', 'platinum', 'enterprise')
   AND NOT EXISTS (SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'billing.plan_limits_applied');

UPDATE `tblSubscriptionTiers`
   SET `tierDescription` = CASE `tierSlug` WHEN 'premium' THEN 'For growing organisations'
                                           ELSE 'For larger teams needing higher limits' END
 WHERE `tierSlug` IN ('premium', 'pro')
   AND NOT EXISTS (SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'billing.plan_limits_applied');

UPDATE `tblFeatureToggles` SET `isEnabledGlobally` = 1
 WHERE `featureKey` = 'entitlement_enforcement'
   AND NOT EXISTS (SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'billing.plan_limits_applied');

-- The "plan has ended" e-mail says what is then above a limit. An edited
-- template without the Billing link is left as it is
UPDATE `tblEmailTemplates`
   SET `bodyHTML` = REPLACE(`bodyHTML`, '<p><a href="{{billingURL}}">', '<p>{{afterwards}}</p><p><a href="{{billingURL}}">'),
       `bodyText` = REPLACE(`bodyText`, 'Your Billing page:', '{{afterwards}}\n\nYour Billing page:'),
       `requiredVariables` = REPLACE(`requiredVariables`, '"billingURL"', '"afterwards","billingURL"')
 WHERE `templateKey` = 'plan_ended' AND `bodyHTML` NOT LIKE '%{{afterwards}}%';

INSERT IGNORE INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`, `settingCategory`, `description`)
VALUES ('billing.plan_limits_applied', '1', 'boolean', 'system', 'Database update 086 has set up plan limits once');

SELECT '✅ Migration 086_plan_limits.sql completed successfully' AS Result;
