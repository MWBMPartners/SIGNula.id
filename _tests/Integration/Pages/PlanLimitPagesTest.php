<?php
/**
 * 🎟️ Plan limits at the places that add things, and what is shown
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class PlanLimitPagesTest extends PageTestCase
{
    /** @return array{int,int} an active partner and its owner, signed in as $browser */
    private function partner(string $browser): array
    {
        $owner = $this->user(['emailVerified' => 1]);
        $this->login($owner['userID'], $browser);
        $partnerID = $this->insertRecord('tblPartners', [
            'partnerName' => 'Acme', 'partnerEmail' => 'acme' . bin2hex(random_bytes(6)) . '@example.com', 'contactName' => 'A',
            'status' => 'active', 'isActive' => 1, 'accountTier' => 'free',
        ]);
        $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $partnerID, 'userID' => $owner['userID'], 'role' => 'root-admin', 'isRootAdmin' => 1,
            'status' => 'active',
        ]);
        // other tests leave rows behind under numbers that are used again
        $this->sql('DELETE FROM tblOAuthClients WHERE partnerID = ?', [$partnerID]);
        return [$partnerID, $owner['userID']];
    }

    private function invitationToken(string $email): string
    {
        $body = (string) $this->value('SELECT bodyText FROM tblEmailQueue WHERE recipientEmail = ?
            ORDER BY emailID DESC LIMIT 1', [$email]);
        $this->assertSame(1, preg_match('#/partners/accept-invite\?token=([0-9a-f]{64})#', $body, $m), $body);
        return $m[1];
    }

    private function enforce(): void
    {
        $this->setting('entitlements.log_only', 'false');
    }

    private function app(int $partnerID, int $firstParty = 0): int
    {
        return $this->insertRecord('tblOAuthClients', [
            'clientIdentifier' => bin2hex(random_bytes(16)), 'clientName' => 'App', 'clientType' => 'public',
            'partnerID' => $partnerID, 'isFirstParty' => $firstParty, 'allowedScopes' => 'openid',
        ]);
    }

    private function apps(int $partnerID): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM tblOAuthClients WHERE partnerID = ? AND isActive = 1 AND isFirstParty = 0',
            [$partnerID]);
    }

    private function json(string $path, array $fields, string $browser): array
    {
        $token = $this->http('GET', '/__csrf', browser: $browser)['body'];
        $answer = $this->http('POST', $path, (string) json_encode($fields + ['csrf_token' => $token]),
            ['Content-Type: application/json'], $browser);
        $answer['json'] = json_decode($answer['body'], true);
        return $answer;
    }

    private function registerByApi(int $partnerID): array
    {
        return $this->json('/partners/api/oauth-client-actions', [
            'action' => 'register_client', 'partnerID' => $partnerID, 'clientName' => 'New', 'clientType' => 'public',
            'redirectUris' => ['https://example.com/cb'], 'allowedScopes' => ['openid'],
        ], 'one');
    }

    private function registerByPage(int $partnerID): string
    {
        return $this->post("/partners/admin/oauth-clients?partner={$partnerID}", [
            'action' => 'register', 'client_name' => 'New', 'client_type' => 'public',
            'redirect_uris' => 'https://example.com/cb', 'scopes' => ['openid'],
        ], 'one')['body'];
    }

    public function testAppsStopAtTheLimitAndOnlyThen(): void
    {
        [$partnerID] = $this->partner('one');
        $this->app($partnerID);
        $this->app($partnerID, 1); // our own: never counted

        // Watching only (the default): nothing is refused
        $this->app($partnerID);
        $this->app($partnerID);
        $this->assertTrue($this->registerByApi($partnerID)['json']['success'] ?? false);

        $this->enforce();
        $refused = $this->registerByApi($partnerID);
        $this->assertSame(402, $refused['status'], $refused['body']);
        $this->assertSame('plan_limit', $refused['json']['code']);
        $this->assertSame('Your Free plan includes 2 apps and you have 4. Your apps keep working. '
            . 'To add another, remove one or change plan.', $refused['json']['message']);
        $page = $this->registerByPage($partnerID);
        $this->assertStringContainsString('Your Free plan includes 2 apps and you have 4.', $page);
        $this->assertStringContainsString('<a href="/settings/billing" class="alert-link">Billing</a>', $page);
        $this->assertSame(4, $this->apps($partnerID));

        // One below the limit, there is room for exactly one more
        $this->sql('UPDATE tblOAuthClients SET isActive = 0 WHERE partnerID = ? AND isFirstParty = 0', [$partnerID]);
        $this->app($partnerID);
        $this->assertTrue($this->registerByApi($partnerID)['json']['success'] ?? false);
        $this->assertSame(402, $this->registerByApi($partnerID)['status']);
        $this->assertSame(2, $this->apps($partnerID));
    }

    public function testAFullTeam(): void
    {
        [$partnerID] = $this->partner('one');
        $add = fn (): int => $this->insertRecord('tblPartnerTeamMembers', [
            'partnerID' => $partnerID, 'userID' => $this->user()['userID'], 'role' => 'developer', 'status' => 'active',
        ]);
        foreach (range(1, 3) as $i) {
            $add();
        }
        $this->enforce();
        $late = 'late-' . bin2hex(random_bytes(6)) . '@example.com';
        $invite = ['action' => 'invite', 'partnerID' => $partnerID, 'email' => $late, 'role' => 'developer'];
        $this->assertTrue($this->json('/partners/api/team-actions', $invite, 'one')['json']['success'] ?? false);

        // The last place is taken before the invitation is accepted
        $add();
        $refused = $this->json('/partners/api/team-actions', ['email' => 'x@example.com'] + $invite, 'one');
        $this->assertSame(402, $refused['status'], $refused['body']);
        $this->assertStringContainsString('includes 5 team members and you have 5', $refused['json']['message']);
        $team = $this->http('GET', "/partners/admin/team?partner={$partnerID}")['body'];
        $this->assertStringContainsString('5 / 5', $team);
        $this->assertStringContainsString('The Free plan includes 5 team members', $team);
        $this->assertStringContainsString('5 / 5', preg_replace('/\s+/', ' ', $this->http('GET', "/partners/admin/?partner={$partnerID}")['body']));

        $joiner = $this->user(['email' => $late, 'emailVerified' => 1]);
        $this->login($joiner['userID'], 'late');
        $token = $this->invitationToken($late);
        $full = $this->post("/partners/accept-invite?token={$token}", ['accept' => '1'], 'late')['body'];
        $this->assertStringContainsString('This team is full. Ask the person who invited you.', $full);
        $this->assertSame('pending', $this->value('SELECT status FROM tblTeamInvitations WHERE email = ?', [$late]));

        // Room again: the same link works
        $this->sql("UPDATE tblPartnerTeamMembers SET status = 'removed' WHERE partnerID = ? AND isRootAdmin = 0 LIMIT 1",
            [$partnerID]);
        $welcome = $this->post("/partners/accept-invite?token={$token}", ['accept' => '1'], 'late')['body'];
        $this->assertStringContainsString('Welcome', $welcome);
        $this->assertSame('accepted', $this->value('SELECT status FROM tblTeamInvitations WHERE email = ?', [$late]));
    }

    public function testTheBillingPageShowsWhatIsInUse(): void
    {
        [$partnerID] = $this->partner('one');
        $this->app($partnerID);
        $this->assertStringContainsString('Acme: apps 1 of 2, team 1 of 5', $this->http('GET', '/settings/billing')['body']);
    }

    public function testThePricePagesSayWhatIsEnforcedAndNothingMore(): void
    {
        $tierIDs = $this->sql("SELECT tierSlug, tierID FROM tblSubscriptionTiers WHERE tierSlug IN ('free','basic','premium','pro')");
        $this->assertCount(4, $tierIDs);
        foreach (['/pricing', '/SIGNula.com/pricing'] as $path) {
            $text = preg_replace('#<(script|style)\b.*?</\1>#s', '', $this->http('GET', $path)['body']);
            $text = preg_replace('/\s+/', ' ', strip_tags((string) $text));
            foreach ([
                '2 registered apps', '5 team members', '1,000 API requests an hour', '30 days of activity history',
                '5 registered apps', '10 team members', '10,000 API requests an hour', '90 days of activity history',
                '10 registered apps', '25 team members', '50,000 API requests an hour', '1 year of activity history',
                '20 registered apps', '50 team members', '75,000 API requests an hour', '2 years of activity history',
                'Contact us', 'All security features are on every plan, including Free.',
            ] as $line) {
                $this->assertStringContainsString($line, $text, "{$path}: {$line}");
            }
            // plan names as written; claims in any case
            foreach (['Starter', 'Business', 'Platinum', 'SLA', 'SAML'] as $untrue) {
                $this->assertDoesNotMatchRegularExpression('/\\b' . $untrue . '\\b/', $text, "{$path}: {$untrue}");
            }
            foreach (['phone', 'account manager', 'Priority', 'usage-based', 'White-label', 'Storage', 'Save 20%', 'uptime'] as $untrue) {
                $this->assertStringNotContainsStringIgnoringCase($untrue, $text, "{$path}: {$untrue}");
            }
        }
        // The numbers come from the rows that are enforced
        $this->sql("UPDATE tblPlanFeatures p JOIN tblFeatureCatalog c ON c.featureID = p.featureID SET p.valueLimit = 7
             WHERE c.featureKey = 'apps.max' AND p.planScope = 'global'
               AND p.planID = (SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'basic')");
        try {
            foreach (['/pricing', '/SIGNula.com/pricing'] as $path) {
                $this->assertStringContainsString('7 registered apps', $this->http('GET', $path)['body'], $path);
            }
        } finally {
            $this->sql("UPDATE tblPlanFeatures p JOIN tblFeatureCatalog c ON c.featureID = p.featureID SET p.valueLimit = 5
                 WHERE c.featureKey = 'apps.max' AND p.planScope = 'global'
                   AND p.planID = (SELECT tierID FROM tblSubscriptionTiers WHERE tierSlug = 'basic')");
        }
    }

    public function testAPlanOffSaleCannotBeBought(): void
    {
        $this->partner('one');
        $on = $this->http('GET', '/checkout?tier=basic', browser: 'one');
        $this->assertSame(200, $on['status']);
        foreach (['starter', 'business', 'platinum', 'enterprise'] as $slug) {
            $this->assertSame(302, $this->http('GET', "/checkout?tier={$slug}", browser: 'one')['status'], $slug);
        }
        $posted = $this->post('/checkout/process',
            ['tier' => 'starter', 'cycle' => 'monthly', 'pay' => 'stripe:' . str_repeat('0', 32)], 'one');
        $this->assertSame('/pricing', $posted['location']);
    }

    public function testAnAdministratorSetsTheNumbersThatAreEnforced(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        $slug = 'extra-' . bin2hex(random_bytes(4));
        $tierID = $this->insertRecord('tblSubscriptionTiers', ['tierName' => 'Extra', 'tierSlug' => $slug,
            'monthlyPrice' => 5, 'yearlyPrice' => 50, 'isActive' => 1, 'features' => '[]']);
        try {
            $page = $this->http('GET', '/admin/payments/tiers', browser: 'admin');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('name="limits_tier" value="' . $tierID . '"', $page['body']);
            $read = fn () => $this->sql("SELECT c.featureKey, p.valueLimit FROM tblPlanFeatures p
                 JOIN tblFeatureCatalog c ON c.featureID = p.featureID
                 WHERE p.planScope = 'global' AND p.planID = ? ORDER BY c.featureKey", [$tierID]);
            $perHour = fn () => (int) $this->value("SELECT requestsPerHour FROM tblRateLimitConfig WHERE tier = ?", [$slug]);

            // Nothing without the page's token
            $this->http('POST', '/admin/payments/tiers', ['limits_tier' => $tierID, 'apps' => '9'], browser: 'admin');
            $this->assertSame([], $read());

            $this->post('/admin/payments/tiers', ['limits_tier' => $tierID, 'apps' => '3', 'team' => '', 'perHour' => '200'], 'admin');
            $this->assertEquals([['featureKey' => 'apps.max', 'valueLimit' => 3],
                ['featureKey' => 'team.members', 'valueLimit' => null]], $read());
            $this->assertSame(200, $perHour());

            $this->post('/admin/payments/tiers', ['limits_tier' => $tierID, 'apps' => '4', 'team' => '9', 'perHour' => ''], 'admin');
            $this->assertEquals([['featureKey' => 'apps.max', 'valueLimit' => 4],
                ['featureKey' => 'team.members', 'valueLimit' => 9]], $read());
            $this->assertSame(200, $perHour());
        } finally {
            $this->sql("DELETE FROM tblRateLimitConfig WHERE tier = ?", [$slug]);
            $this->sql("DELETE FROM tblPlanFeatures WHERE planScope = 'global' AND planID = ?", [$tierID]);
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$tierID]);
        }
    }

    public function testCheckoutListsOnlyWhatThePlanGives(): void
    {
        $this->partner('one');
        foreach (['basic' => '5 registered apps', 'premium' => '10 registered apps', 'pro' => '20 registered apps'] as $slug => $line) {
            $text = preg_replace('#<(script|style)\b.*?</\1>#s', '', $this->http('GET', "/checkout?tier={$slug}", browser: 'one')['body']);
            $text = preg_replace('/\s+/', ' ', strip_tags((string) $text));
            $this->assertStringContainsString($line, $text, $slug);
            $this->assertStringContainsString('E-mail support', $text, $slug);
            foreach (['MFA enforcement', 'calls/month', 'Priority', 'analytics', 'Phone', 'Custom webhooks'] as $untrue) {
                $this->assertStringNotContainsStringIgnoringCase($untrue, $text, "{$slug}: {$untrue}");
            }
        }
        // signula.id has no contact page of its own
        $pricing = $this->http('GET', '/pricing')['body'];
        $this->assertStringContainsString('href="https://signula.com/contact"', $pricing);
        $this->assertStringNotContainsString('href="/contact"', $pricing);
    }

    public function testThePlanPagesOwnDialogCanReadSaveAndBringBackAPlan(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        $slug = 'dialog-' . bin2hex(random_bytes(4));
        $tier = ['tierName' => 'Dialog', 'tierSlug' => $slug, 'monthlyPrice' => 5, 'yearlyPrice' => 50, 'currency' => 'GBP',
            'billingMode' => 'fixed', 'features' => [], 'featureLimits' => null, 'usageLimits' => null,
            'teamMemberLimit' => null, 'apiCallsPerMonth' => null, 'storageGB' => null, 'displayOrder' => 9,
            'trialDays' => 0, 'badge' => null, 'badgeColor' => null, 'isCustom' => false, 'parentTierID' => null,
            'isDefault' => false];
        $made = $this->json('/admin/api/tier-actions', ['action' => 'create_tier'] + $tier, 'admin');
        $tierID = (int) ($made['json']['data']['tierID'] ?? 0);
        $this->assertGreaterThan(0, $tierID, $made['body']);
        try {
            $ask = fn (string $action, array $more = []): array => $this->json('/admin/api/tier-actions',
                ['action' => $action, 'tierID' => $tierID] + $more, 'admin');
            $this->assertTrue($ask('update_tier', ['tierName' => 'Dialog two'] + $tier)['json']['success'] ?? false);
            $read = json_decode($this->http('GET', "/admin/api/tier-actions?action=get_tier&tierID={$tierID}", browser: 'admin')['body'], true);
            $this->assertSame('Dialog two', $read['data']['tier']['tierName'] ?? null);
            foreach (['deactivate_tier' => 0, 'activate_tier' => 1] as $action => $active) {
                $answer = $ask($action);
                $this->assertTrue($answer['json']['success'] ?? false, $action . $answer['body']);
                $this->assertSame($active, (int) $this->value('SELECT isActive FROM tblSubscriptionTiers WHERE tierID = ?', [$tierID]));
            }
            $copy = $ask('duplicate_tier');
            $this->assertTrue($copy['json']['success'] ?? false, $copy['body']);
        } finally {
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ? OR tierSlug LIKE ?', [$tierID, "{$slug}%"]);
        }
        $page = $this->http('GET', '/admin/payments/tiers', browser: 'admin')['body'];
        $this->assertStringNotContainsString('tierData', $page);
        $this->assertStringContainsString('result.data.tier;', $page);
    }

    private function planRow(string $name, array $extra = []): array
    {
        $slug = 'p' . bin2hex(random_bytes(5));
        $id = $this->insertRecord('tblSubscriptionTiers', ['tierName' => $name, 'tierSlug' => $slug,
            'monthlyPrice' => 7, 'yearlyPrice' => 70, 'features' => '[]', 'isActive' => 1] + $extra);
        return [$id, $slug];
    }

    public function testPlanAdministrationIsForGlobalAdministratorsOnly(): void
    {
        [, $owner] = $this->partner('one');
        $slug = 'mine-' . bin2hex(random_bytes(4));
        $answer = $this->json('/admin/api/tier-actions', ['action' => 'create_tier', 'tierName' => 'Mine',
            'tierSlug' => $slug, 'monthlyPrice' => 1, 'yearlyPrice' => 10], 'one');
        $this->assertSame(403, $answer['status'], $answer['body']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM tblSubscriptionTiers WHERE tierSlug = ?', [$slug]));
    }

    public function testPlanChangesNeedTheFormTokenWhateverTheMethod(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        [$id] = $this->planRow('Token');
        try {
            foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $this->http($method, '/admin/api/tier-actions', (string) json_encode(
                    ['action' => 'update_tier', 'tierID' => $id, 'monthlyPrice' => 99]),
                    ['Content-Type: application/json'], 'admin');
            }
            $this->assertSame(405, $this->http('GET', "/admin/api/tier-actions?action=update_tier", browser: 'admin')['status']);
            $this->assertSame(7.0, (float) $this->value('SELECT monthlyPrice FROM tblSubscriptionTiers WHERE tierID = ?', [$id]));
        } finally {
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$id]);
        }
    }

    public function testACustomPlanIsNeitherListedNorSold(): void
    {
        [$id, $slug] = $this->planRow('Bespoke Quokka', ['isCustom' => 1]);
        $this->login($this->user(['emailVerified' => 1])['userID']);
        try {
            foreach (['/pricing', '/SIGNula.com/pricing'] as $path) {
                $page = $this->http('GET', $path);
                $this->assertSame(200, $page['status'], $path);
                $this->assertStringNotContainsString('Bespoke Quokka', $page['body'], $path);
            }
            $checkout = $this->http('GET', "/checkout?tier={$slug}");
            $this->assertStringContainsString('/pricing', $checkout['location'], $checkout['body']);
            $this->assertStringContainsString('/pricing', $this->post('/checkout/process', ['tier' => $slug])['location']);
        } finally {
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$id]);
        }
    }

    public function testWhatThePlanDialogSendsIsWhatIsSaved(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        [$id] = $this->planRow('Old', ['badge' => 'Best', 'featureLimits' => '{"a":1}']);
        $save = fn (array $fields): array => $this->json('/admin/api/tier-actions',
            ['action' => 'update_tier', 'tierID' => $id] + $fields, 'admin');
        $row = fn (): array => $this->sql('SELECT * FROM tblSubscriptionTiers WHERE tierID = ?', [$id])[0];
        try {
            $done = $save(['tierName' => "Tom's & Co", 'badge' => null, 'featureLimits' => null,
                'displayOrder' => 42, 'isCustom' => true]);
            $this->assertTrue($done['json']['success'] ?? false, $done['body']);
            $saved = $row();
            $this->assertSame("Tom's & Co", $saved['tierName']);
            $this->assertNull($saved['badge']);
            $this->assertNull($saved['featureLimits']);
            $this->assertSame([42, 1], [(int) $saved['displayOrder'], (int) $saved['isCustom']]);

            foreach ([['monthlyPrice' => null], ['monthlyPrice' => ''], ['yearlyPrice' => null]] as $empty) {
                $refused = $save($empty);
                $this->assertSame(422, $refused['status'], $refused['body']);
                $this->assertStringContainsString('price is needed', $refused['body']);
            }
            $this->assertSame([7.0, 70.0], [(float) $row()['monthlyPrice'], (float) $row()['yearlyPrice']]);

            $page = $this->http('GET', '/admin/payments/tiers', browser: 'admin')['body'];
            // the name reaches the buttons as one script string, quote and all
            $this->assertStringContainsString('&quot;Tom&#039;s &amp; Co&quot;', $page);
            $this->assertStringNotContainsString('formCurrency', $page);
            $this->assertStringNotContainsString('formIsDefault', $page);
        } finally {
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$id]);
        }
    }

    public function testRefusingToTakeAPlanOffSaleSaysWhy(): void
    {
        $this->login($this->user(['isSuperAdmin' => 1])['userID'], 'admin');
        [$id] = $this->planRow('Busy');
        $this->insertRecord('tblSubscriptions', ['userID' => $this->user()['userID'], 'tierID' => $id,
            'subscriptionStatus' => 'active', 'startDate' => date('Y-m-d'), 'currentPeriodStart' => date('Y-m-d'),
            'currentPeriodEnd' => date('Y-m-d', strtotime('+20 days'))]);
        try {
            $answer = $this->json('/admin/api/tier-actions', ['action' => 'deactivate_tier', 'tierID' => $id], 'admin');
            $this->assertStringContainsString('1 running subscription', $answer['json']['message'] ?? $answer['body']);
        } finally {
            $this->sql('DELETE FROM tblSubscriptions WHERE tierID = ?', [$id]);
            $this->sql('DELETE FROM tblSubscriptionTiers WHERE tierID = ?', [$id]);
        }
    }
}
