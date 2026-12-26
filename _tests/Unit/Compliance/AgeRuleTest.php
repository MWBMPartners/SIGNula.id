<?php
/**
 * 🧪 The age rule (#170): the pure decision, and the two small questions.
 *
 * @package SIGNula\Tests\Unit\Compliance
 */

namespace SIGNula\Tests\Unit\Compliance;

use SIGNula\Tests\TestCase;

requireSource('private_html/auth/AgeRule.php');

class AgeRuleTest extends TestCase
{
    private static function decide(string $birth, string $country = 'GB', string $today = '2026-06-15'): array
    {
        return \AgeRule::decide($birth, $country, new \DateTimeImmutable($today));
    }

    public function testThirteenthBirthdayTodayAndTomorrow(): void
    {
        $this->assertSame(
            ['outcome' => 'account', 'childUntil' => '2031-12-31', 'parentUntil' => null],
            self::decide('2013-06-15')
        );
        $this->assertSame(
            ['outcome' => 'refused', 'childUntil' => null, 'parentUntil' => null],
            self::decide('2013-06-16')
        );
        $this->assertSame('refused', self::decide('2026-06-15')['outcome'], 'born today');
    }

    public function testEighteenthBirthdayTodayAndTomorrow(): void
    {
        $this->assertNull(self::decide('2008-06-15')['childUntil']);
        // Still 17 tomorrow's birthday: protected until the end of the year
        $this->assertSame('2026-12-31', self::decide('2008-06-16')['childUntil']);
    }

    public function testConsentAgeBirthdayTodayAndTomorrow(): void
    {
        $this->assertSame('account', self::decide('2011-06-15', 'FR')['outcome']);
        $this->assertSame(
            ['outcome' => 'needs-parent', 'childUntil' => '2029-12-31', 'parentUntil' => '2026-12-31'],
            self::decide('2011-06-16', 'FR')
        );
    }

    public function testBornOn29FebruaryHasTheBirthdayOn1March(): void
    {
        // 2012-02-29: 13 on 2025-03-01, not on 2025-02-28
        $this->assertSame('refused', self::decide('2012-02-29', 'GB', '2025-02-28')['outcome']);
        $this->assertSame('account', self::decide('2012-02-29', 'GB', '2025-03-01')['outcome']);
        // In a leap year the 29th itself counts
        $this->assertSame('account', self::decide('2012-02-29', 'AT', '2028-02-29')['outcome']);
        $this->assertSame('needs-parent', self::decide('2012-02-29', '', '2028-02-28')['outcome']);
    }

    public function testYearEndDates(): void
    {
        // Born on the last and first day of a year: same year, same end dates
        foreach (['2012-01-01', '2012-12-31'] as $birth) {
            $result = self::decide($birth, 'FR', '2026-01-01');
            $this->assertSame('2030-12-31', $result['childUntil'], $birth);
            $this->assertSame('2027-12-31', $result['parentUntil'], $birth);
        }
        $this->assertSame('account', self::decide('2012-12-31', 'GB', '2025-12-31')['outcome']);
        $this->assertSame('refused', self::decide('2013-01-01', 'GB', '2025-12-31')['outcome']);
    }

    public static function badDates(): array
    {
        return [
            [''], ['yesterday'], ['15/06/2000'], ['2000-6-15'], ['2000-06-15 '], ["2000-06-15\n"],
            ['2001-02-29'], ['2000-13-01'], ['2000-04-31'], ['1899-12-31'], ['0000-00-00'],
            ['2026-06-16'], ['2090-01-01'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badDates')]
    public function testBadAndFutureDatesAreNotADecision(string $birth): void
    {
        try {
            self::decide($birth);
            $this->fail('accepted');
        } catch (\InvalidArgumentException $e) {
            // the message is fixed text, so the date cannot reach a log
            $this->assertSame('Not a usable date of birth', $e->getMessage());
        }
    }

    public static function countries(): array
    {
        $ages = [
            13 => ['GB', 'UK', 'gb', 'FI', 'LV', 'PT', 'OTHER', 'US', 'CH'],
            14 => ['AT', 'BG', 'CY', 'IT', 'ES', 'KR', 'CN', 'CA', 'PE', 'MK'],
            15 => ['FR', 'GF', 'GP', 'MQ', 'RE', 'YT', 'MF', 'BL', 'PM', 'NC', 'PF', 'WF', 'TF', 're', 'RS', 'EG'],
            18 => ['ID', 'IN', 'ZA', 'KE', 'NG', 'MY', 'SA', 'CO', 'ZW'],
            // every other EU/EEA country, and no usable country at all
            16 => ['BE', 'HR', 'CZ', 'DK', 'EE', 'DE', 'GR', 'EL', 'HU', 'IE', 'LT', 'LU', 'MT', 'NL',
                'PL', 'RO', 'SK', 'SI', 'SE', 'IS', 'LI', 'NO', '', 'France',
                'GE', 'AM', 'MU', 'RW', 'VN', 'LK'],
        ];
        $cases = [];
        foreach ($ages as $age => $codes) {
            foreach ($codes as $code) {
                $cases["'{$code}'"] = [$code, $age];
            }
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('countries')]
    public function testEveryCountry(string $country, int $age): void
    {
        // The same answers with no setting, with what a fresh install stores and
        // with what migrations 064 then 065 leave
        $migrations = PROJECT_ROOT . '/_database/migrations/';
        $this->assertSame(1, preg_match(
            "/'compliance\\.age_gate\\.country_ages', '([^']+)'/",
            file_get_contents($migrations . '064_age_rule.sql'),
            $first
        ));
        $this->assertSame(1, preg_match(
            "/'(\\{\"KR[^']+)'/",
            file_get_contents($migrations . '065_age_rule_countries.sql'),
            $second
        ));
        $this->assertSame(1, preg_match(
            "/'compliance\\.age_gate\\.country_ages', '([^']+)'/",
            file_get_contents(PROJECT_ROOT . '/_database/signula_complete_install_v2.5.0.sql'),
            $full
        ));
        $upgraded = array_merge(json_decode($second[1], true), json_decode($first[1], true));
        $this->assertEqualsCanonicalizing($upgraded, json_decode($full[1], true));

        foreach ([null, $full[1], $upgraded] as $stored) {
            if ($stored !== null) {
                setTestSetting('compliance.age_gate.country_ages', $stored);
            }
            $this->assertSame($age, \AgeRule::consentAge($country));
        }

        // Born on the day they reach it, and one day younger
        $born = (new \DateTimeImmutable('2026-06-15'))->modify("-{$age} years");
        $this->assertSame('account', self::decide($born->format('Y-m-d'), $country)['outcome']);
        $this->assertSame(
            $age === 13 ? 'refused' : 'needs-parent',
            self::decide($born->modify('+1 day')->format('Y-m-d'), $country)['outcome']
        );
    }

    public function testNoSettingCanGoBelowThirteen(): void
    {
        setTestSetting('compliance.age_gate.minimum_age', 5);
        setTestSetting('compliance.age_gate.country_ages', ['GB' => 8, 'OTHER' => 0, 'FR' => 'x']);

        $this->assertSame(13, \AgeRule::minimumAge());
        $this->assertSame(13, \AgeRule::consentAge('GB'));
        $this->assertSame(13, \AgeRule::consentAge('US'));
        $this->assertSame(16, \AgeRule::consentAge('FR'), 'unreadable age: treated as not listed');
        $this->assertSame('refused', self::decide('2014-01-01')['outcome']);

        setTestSetting('compliance.age_gate.minimum_age', 14);
        $this->assertSame(14, \AgeRule::consentAge('GB'));
        $this->assertSame('refused', self::decide('2013-01-01')['outcome']);
    }

    public function testTheSwitch(): void
    {
        unset($GLOBALS['test_settings']['compliance.age_gate.enabled']);
        $this->assertFalse(\AgeRule::isOn(), 'a missing setting means off: only an administrator turns it on');

        foreach ([false, '0', 'false', 'off', 'no'] as $off) {
            setTestSetting('compliance.age_gate.enabled', $off);
            $this->assertFalse(\AgeRule::isOn(), var_export($off, true));
        }
        foreach ([true, '1', 'true', ''] as $on) {
            setTestSetting('compliance.age_gate.enabled', $on);
            $this->assertTrue(\AgeRule::isOn(), var_export($on, true));
        }
    }

    public function testUkMeansGbAndNoCountryGoesAboveEighteen(): void
    {
        setTestSetting('compliance.age_gate.country_ages', ['GB' => 15, 'OTHER' => 13, 'FR' => 30]);
        $this->assertSame(15, \AgeRule::consentAge('UK'));
        $this->assertSame(18, \AgeRule::consentAge('FR'));
        $this->assertSame('account', self::decide('2008-06-15', 'FR')['outcome'], '18 today');
    }

    public function testTheCountriesOffered(): void
    {
        $offered = array_keys(\AgeRule::COUNTRIES);
        $this->assertCount(54, $offered, 'the UK, 30 EU/EEA states, 22 others with a higher age, somewhere else');
        $this->assertSame('GB', $offered[0]);
        $this->assertSame('OTHER', end($offered));
        $euEea = (new \ReflectionClassConstant(\AgeRule::class, 'EU_EEA'))->getValue();
        $higher = ['KR', 'CN', 'CA', 'PE', 'MK', 'RS', 'EG', 'GE', 'AM', 'MU', 'RW', 'VN', 'LK',
            'ID', 'IN', 'ZA', 'KE', 'NG', 'MY', 'SA', 'CO', 'ZW'];
        $this->assertEqualsCanonicalizing(
            array_merge($euEea, $higher),
            array_values(array_diff($offered, ['GB', 'OTHER']))
        );
    }

    public function testTheCountryIsAskedOnlyWhereItMatters(): void
    {
        $today = new \DateTimeImmutable('2026-06-15');
        foreach ([12 => false, 13 => true, 15 => true, 17 => true, 18 => false, 40 => false] as $age => $matters) {
            $born = $today->modify("-{$age} years")->format('Y-m-d');
            $this->assertSame($matters, \AgeRule::countryMatters($born, $today), (string) $age);
        }
    }

    public function testIsChild(): void
    {
        $today = new \DateTimeImmutable('2026-12-31');
        $this->assertTrue(\AgeRule::isChild([], $today), 'never asked');
        $this->assertTrue(\AgeRule::isChild(['ageStatus' => null], $today));
        $this->assertTrue(\AgeRule::isChild(['ageStatus' => ''], $today));
        $this->assertFalse(\AgeRule::isChild(['ageStatus' => 'adult'], $today));
        foreach (['waiting_parent', 'withdrawn', 'refused'] as $status) {
            $this->assertTrue(\AgeRule::isChild(['ageStatus' => $status, 'childUntil' => '2000-12-31'], $today), $status);
        }

        $child = ['ageStatus' => 'child', 'childUntil' => '2026-12-31'];
        $this->assertTrue(\AgeRule::isChild($child, $today), 'the last day is still protected');
        $this->assertFalse(\AgeRule::isChild($child, $today->modify('+1 day')));
        $this->assertTrue(\AgeRule::isChild(['ageStatus' => 'child'], $today), 'no end date');
    }
}
