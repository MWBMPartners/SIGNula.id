-- ============================================================================
-- SIGNula Database Migration 065
--
-- Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
-- ============================================================================
-- 🎂 Age rule (#170): the countries outside the UK and EU where a child may
--    agree for themselves only from an age above 13. Adds them to the setting
--    migration 064 stored. A country already in the setting keeps its age, so
--    an edited value is left alone. Safe to run again.
--
--    Researched from search summaries only; a lawyer still has to confirm them.
--    Canada's is Quebec's rule applied to all of it; India's and Sri Lanka's
--    start in 2027 and are applied early.
--
--    The first argument is the new list and the second what is stored: where
--    both name a country, the stored one wins.
-- ============================================================================
UPDATE `tblSettings`
SET `settingValue` = JSON_MERGE_PATCH(
    '{"KR":14,"CN":14,"CA":14,"PE":14,"MK":14,"RS":15,"EG":15,"GE":16,"AM":16,"MU":16,"RW":16,"VN":16,"LK":16,"ID":18,"IN":18,"ZA":18,"KE":18,"NG":18,"MY":18,"SA":18,"CO":18,"ZW":18}',
    `settingValue`
)
WHERE `settingKey` = 'compliance.age_gate.country_ages'
  AND JSON_VALID(`settingValue`)
  AND JSON_TYPE(`settingValue`) = 'OBJECT'
  AND JSON_LENGTH(`settingValue`) > 0;

SELECT '✅ Migration 065_age_rule_countries.sql completed successfully' AS Result;
