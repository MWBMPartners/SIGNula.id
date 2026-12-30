<?php
/**
 * 🧪 Account API tokens do only what their permissions allow, and signing out
 * with one ends it. Partner keys limited to other things cannot record usage.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';
requireSource('private_html/security/KeyManager.php');

class ApiTokenPermissionsTest extends PageTestCase
{
    private array $user;

    protected function setUp(): void
    {
        $this->truncateTables = array_merge($this->truncateTables, [
            'tblUsers', 'tblRateLimits', 'tblRefreshTokens', 'tblAPIKeys', 'tblPartners',
        ]);
        parent::setUp();
        $this->setting('api.password_login.enabled', '1');
        if (\KeyManager::getActiveKid() === '') {
            \KeyManager::generateKey(true);
        }
        $this->user = $this->user();
    }

    private function call(string $method, string $path, array $data = [], array $headers = []): array
    {
        $response = $this->http($method, "/api/v1{$path}", $data === [] ? null : (string) json_encode($data),
            array_merge(['Content-Type: application/json'], $headers), bin2hex(random_bytes(4)));
        return [$response['status'], json_decode($response['body'], true), $response['body']];
    }

    private function token(string $scope = ''): array
    {
        [$status, $json, $body] = $this->call('POST', '/auth/token',
            ['email' => $this->user['email'], 'password' => self::PASSWORD] + ($scope === '' ? [] : ['scope' => $scope]));
        $this->assertSame(200, $status, $body);
        return $json['data'];
    }

    private function bearer(array $pair): array
    {
        return ["Authorization: Bearer {$pair['access_token']}"];
    }

    public function testAReadOnlyTokenCannotChangeAnything(): void
    {
        $auth = $this->bearer($this->token('user:read'));
        $this->assertSame(200, $this->call('GET', '/user/profile', [], $auth)[0]);
        foreach ([['PUT', '/user/profile', ['displayName' => 'Changed']], ['PUT', '/user/preferences', ['theme' => 'dark']],
            ['PUT', '/user/avatar/fallback-priority', ['priority' => ['gravatar']]], ['DELETE', '/user/avatar', []],
            ['GET', '/mfa/backup-codes', []], ['GET', '/mfa/setup', []]] as [$method, $path, $data]) {
            [$status, , $body] = $this->call($method, $path, $data, $auth);
            $this->assertSame(403, $status, "{$method} {$path}: {$body}");
        }
        $this->assertSame('Test User', $this->value('SELECT displayName FROM tblUsers WHERE userID = ?', [$this->user['userID']]));

        [$status, , $body] = $this->call('PUT', '/user/profile', ['displayName' => 'Changed'], $this->bearer($this->token()));
        $this->assertSame(200, $status, $body);
    }

    public function testAskingOnlyForUnknownPermissionsGivesNoToken(): void
    {
        [$status, , $body] = $this->call('POST', '/auth/token',
            ['email' => $this->user['email'], 'password' => self::PASSWORD, 'scope' => 'profile']);
        $this->assertSame(400, $status, $body);
    }

    public function testSigningOutEndsTheTokenAndItsRefreshToken(): void
    {
        $pair = $this->token();
        $other = $this->token();
        $this->assertSame(200, $this->call('POST', '/auth/logout', [], $this->bearer($pair))[0]);
        $this->assertSame(401, $this->call('GET', '/user/profile', [], $this->bearer($pair))[0]);
        $this->assertSame(401, $this->call('POST', '/auth/refresh', ['refresh_token' => $pair['refresh_token']])[0]);
        // A second sign-in of the same person is left alone
        $this->assertSame(200, $this->call('GET', '/user/profile', [], $this->bearer($other))[0]);
    }

    public function testAKeyLimitedToOtherThingsCannotRecordUsage(): void
    {
        $partner = $this->insertRecord('tblPartners', ['partnerName' => 'P', 'partnerEmail' => 'p@example.com']);
        foreach (['{"0":"users:read"}' => 403, '["users:read"]' => 403, '["payments:write"]' => 422, '' => 422] as $list => $expected) {
            $key = 'sk_test_' . bin2hex(random_bytes(12));
            $this->sql(
                "INSERT INTO tblAPIKeys (partnerID, keyName, keyHash, keyPrefix, environment, permissions)
                 VALUES (?, 't', ?, 'sk_test_', 'test', ?)",
                [$partner, hash('sha256', $key), $list === '' ? null : $list]
            );
            [$status, , $body] = $this->call('POST', '/usage/record', ['user_id' => 1], ["X-API-Key: {$key}"]);
            $this->assertSame($expected, $status, "{$list}: {$body}");
        }
    }
}
