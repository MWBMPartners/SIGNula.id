<?php
/**
 * SIGNula - Universal Single Sign-On Authentication System
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * This software is proprietary and confidential. Unauthorized copying,
 * distribution, or use is strictly prohibited.
 *
 * @package SIGNula
 * @version 2.8.0-beta
 */

/**
 * ============================================================================
 * 🎂 The age rule (#170): minimum age 13, and a parent's approval where a
 *    country sets a higher age for a child's own consent.
 * ============================================================================
 *
 * New sign-ups use it through AgeGate; existing accounts are asked once, when
 * they next sign in (isDue()). The switch (compliance.age_gate.enabled) is
 * turned on by hand by a super administrator on /admin/age-rule
 * (AgeRuleSwitch); installing or updating never turns it on.
 *
 * 🔒 A birth date is used once, here, and never kept: decide() returns only an
 *    outcome and two year-end dates. Never store it, log it, put it in an
 *    exception message or pass it on. #[\SensitiveParameter] keeps it out of
 *    stack traces.
 *
 * Both dates are 31 December of the year the age is reached, so protection
 * never ends early and the date of birth cannot be read back from them.
 *
 * @see _database/migrations/064_age_rule.sql
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

class AgeRule
{
    public const SETTING_ENABLED = 'compliance.age_gate.enabled';
    public const SETTING_MINIMUM_AGE = 'compliance.age_gate.minimum_age';
    public const SETTING_COUNTRY_AGES = 'compliance.age_gate.country_ages';

    public const REFUSED = 'refused';
    public const ACCOUNT = 'account';
    public const NEEDS_PARENT = 'needs-parent';

    /** Country choice for "somewhere else" */
    public const ELSEWHERE = 'OTHER';

    /** Refused everywhere below this; no setting can lower it */
    private const LOWEST_AGE = 13;
    private const ADULT_AGE = 18;
    /** An EU/EEA country with no age of its own, or no country at all */
    private const PROTECTIVE_AGE = 16;

    /** Used when the setting is missing or unreadable (the lists of migrations 064 and 065) */
    private const DEFAULT_COUNTRY_AGES = [
        'GB' => 13, 'FI' => 13, 'LV' => 13, 'PT' => 13,
        'AT' => 14, 'BG' => 14, 'CY' => 14, 'IT' => 14, 'ES' => 14,
        'FR' => 15,
        // Outside the UK and EU (#170, migration 065). Researched from search
        // summaries only: a lawyer still has to confirm them. Canada's is
        // Quebec's rule applied to all of it; India's and Sri Lanka's start in
        // 2027 and are applied early.
        'KR' => 14, 'CN' => 14, 'CA' => 14, 'PE' => 14, 'MK' => 14, 'RS' => 15, 'EG' => 15,
        'GE' => 16, 'AM' => 16, 'MU' => 16, 'RW' => 16, 'VN' => 16, 'LK' => 16,
        'ID' => 18, 'IN' => 18, 'ZA' => 18, 'KE' => 18, 'NG' => 18, 'MY' => 18, 'SA' => 18,
        'CO' => 18, 'ZW' => 18,
        self::ELSEWHERE => 13,
    ];

    /**
     * The choices offered on the age page: the UK, every EU/EEA country, the
     * other countries with a higher age, then somewhere else
     */
    public const COUNTRIES = [
        'GB' => 'United Kingdom', 'AM' => 'Armenia', 'AT' => 'Austria', 'BE' => 'Belgium',
        'BG' => 'Bulgaria', 'CA' => 'Canada', 'CN' => 'China', 'CO' => 'Colombia', 'HR' => 'Croatia',
        'CY' => 'Cyprus', 'CZ' => 'Czechia', 'DK' => 'Denmark', 'EG' => 'Egypt', 'EE' => 'Estonia',
        'FI' => 'Finland', 'FR' => 'France', 'GE' => 'Georgia', 'DE' => 'Germany', 'GR' => 'Greece',
        'HU' => 'Hungary', 'IS' => 'Iceland', 'IN' => 'India', 'ID' => 'Indonesia', 'IE' => 'Ireland',
        'IT' => 'Italy', 'KE' => 'Kenya', 'LV' => 'Latvia', 'LI' => 'Liechtenstein', 'LT' => 'Lithuania',
        'LU' => 'Luxembourg', 'MY' => 'Malaysia', 'MT' => 'Malta', 'MU' => 'Mauritius',
        'NL' => 'Netherlands', 'NG' => 'Nigeria', 'MK' => 'North Macedonia', 'NO' => 'Norway',
        'PE' => 'Peru', 'PL' => 'Poland', 'PT' => 'Portugal', 'RO' => 'Romania', 'RW' => 'Rwanda',
        'SA' => 'Saudi Arabia', 'RS' => 'Serbia', 'SK' => 'Slovakia', 'SI' => 'Slovenia',
        'ZA' => 'South Africa', 'KR' => 'South Korea', 'ES' => 'Spain', 'LK' => 'Sri Lanka',
        'SE' => 'Sweden', 'VN' => 'Vietnam', 'ZW' => 'Zimbabwe', self::ELSEWHERE => 'Somewhere else',
    ];

    /** Codes that mean another country here. The French overseas ones follow France. */
    private const SAME_AS = [
        'UK' => 'GB', 'EL' => 'GR',
        'GF' => 'FR', 'GP' => 'FR', 'MQ' => 'FR', 'RE' => 'FR', 'YT' => 'FR', 'MF' => 'FR',
        'BL' => 'FR', 'PM' => 'FR', 'NC' => 'FR', 'PF' => 'FR', 'WF' => 'FR', 'TF' => 'FR',
    ];

    /** The 27 EU states plus Iceland, Liechtenstein and Norway */
    private const EU_EEA = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT',
        'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
        'IS', 'LI', 'NO',
    ];

    private static ?bool $ready = null;

    /**
     * What may happen for someone born on this date, living in this country.
     *
     * @param string             $birthDate 'Y-m-d'
     * @param string             $country   two-letter code, or 'OTHER' for somewhere else
     * @param \DateTimeImmutable $today     the day to measure against
     * @return array{outcome:string, childUntil:?string, parentUntil:?string}
     *         childUntil is null for an adult; parentUntil is null unless a
     *         parent is needed; both are null when refused.
     * @throws \InvalidArgumentException if the date is not a real, past (or
     *         today's) date from 1900 on. A typing mistake is not a refusal:
     *         ask again.
     */
    public static function decide(
        #[\SensitiveParameter] string $birthDate,
        string $country,
        \DateTimeImmutable $today
    ): array {
        $now = $today->format('Y-m-d');

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $birthDate, $m) !== 1
            || (int) $m[1] < 1900
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || $birthDate > $now) {
            throw new \InvalidArgumentException('Not a usable date of birth');
        }

        // Compare month and day as text: someone born on 29 February has their
        // birthday on 1 March in other years (the later, protective choice).
        $birthYear = (int) $m[1];
        $age = (int) substr($now, 0, 4) - $birthYear;
        if (substr($now, 5) < substr($birthDate, 5)) {
            $age--;
        }

        if ($age < self::minimumAge()) {
            return ['outcome' => self::REFUSED, 'childUntil' => null, 'parentUntil' => null];
        }

        $childUntil = $age < self::ADULT_AGE ? sprintf('%04d-12-31', $birthYear + self::ADULT_AGE) : null;
        $consentAge = self::consentAge($country);

        if ($age < $consentAge) {
            return [
                'outcome' => self::NEEDS_PARENT,
                'childUntil' => $childUntil,
                'parentUntil' => sprintf('%04d-12-31', $birthYear + $consentAge),
            ];
        }

        return ['outcome' => self::ACCOUNT, 'childUntil' => $childUntil, 'parentUntil' => null];
    }

    /**
     * Could the country change the answer for this date? Only then is it asked
     * (with the shipped ages: 13 to 15 year olds).
     *
     * @throws \InvalidArgumentException as decide()
     */
    public static function countryMatters(
        #[\SensitiveParameter] string $birthDate,
        \DateTimeImmutable $today
    ): bool {
        foreach (array_keys(self::COUNTRIES) as $country) {
            if (self::decide($birthDate, $country, $today)['outcome'] === self::NEEDS_PARENT) {
                return true;
            }
        }

        return false;
    }

    /** The age below which nobody may have an account (13 to 18) */
    public static function minimumAge(): int
    {
        $age = (int) getSetting(self::SETTING_MINIMUM_AGE, self::LOWEST_AGE);

        return min(self::ADULT_AGE, max(self::LOWEST_AGE, $age));
    }

    /** The age from which a child in this country may agree for themselves */
    public static function consentAge(string $country): int
    {
        $country = strtoupper(trim($country));
        $country = self::SAME_AS[$country] ?? $country;

        $ages = getSetting(self::SETTING_COUNTRY_AGES);
        if (is_string($ages)) {
            $ages = json_decode($ages, true);
        }
        if (!is_array($ages) || $ages === []) {
            $ages = self::DEFAULT_COUNTRY_AGES;
        }

        if (isset($ages[$country]) && is_numeric($ages[$country])) {
            $age = (int) $ages[$country];
        } elseif (in_array($country, self::EU_EEA, true)
            || ($country !== self::ELSEWHERE && preg_match('/^[A-Z]{2}\z/', $country) !== 1)) {
            $age = self::PROTECTIVE_AGE;
        } else {
            $age = (int) ($ages[self::ELSEWHERE] ?? self::LOWEST_AGE);
        }

        return min(self::ADULT_AGE, max(self::minimumAge(), $age));
    }

    /**
     * Is the rule switched on? Migration 064 stores the setting as off. A
     * missing setting also means off: uploading new code before running the
     * database update must not turn the rule on (owner: it is switched on by
     * hand only).
     */
    public static function isOn(): bool
    {
        $value = getSetting(self::SETTING_ENABLED);
        if ($value === null || is_bool($value)) {
            return $value ?? false;
        }

        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Should this account be treated as a child's? Says nothing about whether
     * the rule is on: ask isOn() first. An account never asked (ageStatus
     * empty) counts as a child, as does any state other than 'adult', or
     * 'child' after its childUntil day.
     *
     * @param array<string,mixed> $user a tblUsers row (ageStatus, childUntil)
     */
    public static function isChild(array $user, \DateTimeImmutable $today): bool
    {
        $status = (string) ($user['ageStatus'] ?? '');
        if ($status === 'adult') {
            return false;
        }

        $until = (string) ($user['childUntil'] ?? '');

        return !($status === 'child' && $until !== '' && $until < $today->format('Y-m-d'));
    }

    /**
     * Does this account still owe an answer before it may be used? True while
     * the rule is on for an account never asked, waiting for a parent, or
     * refused or withdrawn. False when the rule is off or 064 has not been run.
     */
    public static function isDue(?int $userID): bool
    {
        if ($userID === null || !self::isOn() || !self::ready()) {
            return false;
        }
        $row = Database::fetchOne("SELECT ageStatus FROM tblUsers WHERE userID = ?", [$userID], 'i');

        return $row !== null && !in_array($row['ageStatus'], ['adult', 'child'], true);
    }

    /**
     * May this account be given to this app? (#170) SIGNula's own apps
     * (first party): yes. Another company's app: not for a child who needed a
     * parent's approval, unless the parent has allowed it. Nobody waiting for
     * a parent, refused or withdrawn may use any app. An account never asked
     * its age is not refused here: the age check itself holds it, and what
     * apps are told is cut down as for a child (ChildDefaults).
     */
    public static function mayUseApp(?int $userID, bool $isFirstParty): bool
    {
        if ($userID === null || !self::isOn() || !self::ready()) {
            return true;
        }
        $row = Database::fetchOne("SELECT ageStatus, parentUntil FROM tblUsers WHERE userID = ?", [$userID], 'i');
        $status = (string) ($row['ageStatus'] ?? '');
        if (in_array($status, ['waiting_parent', 'withdrawn', 'refused'], true)) {
            return false;
        }
        $parentUntil = (string) ($row['parentUntil'] ?? '');
        if ($isFirstParty || $status !== 'child' || $parentUntil === '' || $parentUntil < date('Y-m-d')) {
            return true;
        }

        return ParentApproval::allowsOtherApps($userID);
    }

    /**
     * Have migrations 064 and 068 been run? Callers ask first, so that sign-in still works
     * between uploading the code and updating the database.
     */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                $row = Database::fetchOne(
                    "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers'
                       AND COLUMN_NAME IN ('ageStatus', 'childUntil', 'parentUntil', 'ageDeadline')"
                );
                self::$ready = (int) ($row['n'] ?? 0) === 4;
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::$ready;
    }
}
