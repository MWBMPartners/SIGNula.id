<?php
/**
 * 🧹 Every activity type the code can write has a retention class (#186)
 *
 * Reads the PHP under web/, finds each call that writes to tblActivityLog and
 * asks LogRetention::classify() about its type and category. A new type fails
 * here until somebody decides how long it is kept.
 *
 * It sees literal types only (including both halves of a ternary and the fixed
 * start of 'prefix_' . $x), and variables assigned from them in the same file.
 * A new wrapper method around ActivityLogger must be added to CALLS.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Unit\Utils
 */

namespace SIGNula\Tests\Unit\Utils;

use LogRetention;
use PHPUnit\Framework\TestCase;

require_once PROJECT_ROOT . '/web/private_html/utils/LogRetention.php';

class LogTypesAreClassifiedTest extends TestCase
{
    /** caller->method => [position of the type, position of the category or fixed category] */
    private const CALLS = [
        'ActivityLogger::log'         => [1, 2],
        '$activityLogger->log'        => [1, 2],
        '$this->logActivitySafe'      => [1, 2],
        '$activityLogger->logActivity' => [0, 'other'],
        'self::logEvent'              => [0, 'api_keys'],
    ];

    /** Files whose wrapper passes its own parameters on; their callers are read instead */
    private const WRAPPERS = ['JwtAuthController.php', 'OAuthClientManager.php', 'SamlServiceProviderManager.php'];

    /** @return array{0: array<int, array{string, string, string}>, 1: string[], 2: string[]} */
    private static function scan(): array
    {
        $found = [];
        $unreadable = [];
        $inserts = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(PROJECT_ROOT . '/web', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . '_lib' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/INSERT\s+INTO\s+`?tblActivityLog\b/i', $source) === 1) {
                $inserts[] = $file->getFilename();
            }

            $tokens = array_values(array_filter(
                \PhpToken::tokenize($source),
                static fn(\PhpToken $t): bool => !$t->isIgnorable()
            ));

            foreach ($tokens as $i => $token) {
                if ($i < 2 || !$token->is(T_STRING) || ($tokens[$i + 1]->text ?? '') !== '(') {
                    continue;
                }

                $call = ltrim($tokens[$i - 2]->text, '\\') . $tokens[$i - 1]->text . $token->text;

                if (!isset(self::CALLS[$call])) {
                    continue;
                }

                [$typeAt, $categoryAt] = self::CALLS[$call];
                $args = self::arguments($tokens, $i + 1);
                $where = $file->getFilename() . ':' . $token->line;

                // Calls that put the type first (OAuthTokenManager)
                if ($typeAt === 1 && isset($args[0]) && $args[0][0]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    [$typeAt, $categoryAt] = [0, 'other'];
                }

                $type = $args['activityType'] ?? $args[$typeAt] ?? [];
                $category = is_string($categoryAt) ? null : ($args['category'] ?? $args[$categoryAt] ?? null);

                if (count($type) === 1 && $type[0]->is(T_VARIABLE) && in_array($file->getFilename(), self::WRAPPERS, true)) {
                    continue;
                }

                $types = self::literals($type, $tokens);
                $categories = $category === null
                    ? [is_string($categoryAt) ? $categoryAt : 'other']
                    : self::literals($category, $tokens);

                if ($types === [] || $categories === []) {
                    $unreadable[] = $where;
                    continue;
                }

                foreach ($types as $t) {
                    foreach ($categories as $c) {
                        $found[] = [$where, $c, $t];
                    }
                }
            }
        }

        sort($inserts);

        return [$found, $unreadable, $inserts];
    }

    /**
     * The call's arguments, by position or by name.
     *
     * @param \PhpToken[] $tokens
     * @return array<int|string, \PhpToken[]>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $args = [[]];
        $depth = 0;

        for ($i = $open; isset($tokens[$i]); $i++) {
            $text = $tokens[$i]->text;

            if (in_array($text, ['(', '[', '{', '${'], true) && $depth++ === 0) {
                continue;
            }
            if (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
                break;
            }
            if ($text === ',' && $depth === 1) {
                $args[] = [];
                continue;
            }
            $args[count($args) - 1][] = $tokens[$i];
        }

        $keyed = [];
        foreach ($args as $position => $arg) {
            if (count($arg) > 2 && $arg[1]->text === ':') {
                $keyed[$arg[0]->text] = array_slice($arg, 2);
            } elseif ($arg !== []) {
                $keyed[$position] = $arg;
            }
        }

        return $keyed;
    }

    /**
     * The strings an expression can be.
     *
     * @param \PhpToken[] $expression
     * @param \PhpToken[] $file
     * @return string[]
     */
    private static function literals(array $expression, array $file, bool $follow = true): array
    {
        $text = static fn(\PhpToken $t): string => substr($t->text, 1, -1);

        if ($expression === []) {
            return [];
        }

        if (count($expression) === 1 && $expression[0]->is(T_VARIABLE)) {
            $values = [];
            foreach ($follow ? $file : [] as $i => $t) {
                if ($t->text !== $expression[0]->text || ($file[$i + 1]->text ?? '') !== '=') {
                    continue;
                }
                $value = [];
                for ($j = $i + 2; isset($file[$j]) && $file[$j]->text !== ';'; $j++) {
                    $value[] = $file[$j];
                }
                array_push($values, ...self::literals($value, $file, false));
            }

            return $values;
        }

        foreach ($expression as $i => $t) {
            if ($t->text === '?') {
                return array_values(array_map($text, array_filter(
                    array_slice($expression, $i + 1),
                    static fn(\PhpToken $v): bool => $v->is(T_CONSTANT_ENCAPSED_STRING)
                )));
            }
        }

        return $expression[0]->is(T_CONSTANT_ENCAPSED_STRING) ? [$text($expression[0])] : [];
    }

    public function testEveryLoggedTypeIsClassified(): void
    {
        [$found, $unreadable, $inserts] = self::scan();

        $this->assertGreaterThan(600, count($found), 'the scan has stopped seeing the calls');
        $this->assertSame([], $unreadable, 'the type or category of these calls cannot be read');
        // EmailProvider inserts 'email_sent' / 'email_failed' itself
        $this->assertSame(['ActivityLogger.php', 'EmailProvider.php'], $inserts, 'a new direct insert');

        $unclassified = [];
        foreach ([...$found, ['EmailProvider', 'email', 'email_sent'], ['EmailProvider', 'email', 'email_failed']] as [$where, $category, $type]) {
            if (LogRetention::classify($category, $type) === 'unclassified') {
                $unclassified[] = "{$where} {$category}/{$type}";
            }
        }

        $this->assertSame([], $unclassified, 'add these to a list in LogRetention');
    }

    public function testWhatIsSecurityOrEvidenceIsNeverOrdinary(): void
    {
        foreach ([
            ['api', 'usage_record_denied'], ['api', 'usage_batch_record_denied'], ['api', 'billing_mode_change_denied'],
            ['api', 'api_key_auth_failed'], ['email', 'email_security_spam_detected'],
            ['other', 'primary_account_changed'], ['api', 'webhook_secret_regenerated'], ['account', 'session_terminated'],
            ['other', 'USER_OAUTH_TOKEN_REVOKED'], ['auth', 'profile_updated'],
        ] as [$category, $type]) {
            $this->assertSame('security', LogRetention::classify($category, $type), $type);
        }

        foreach ([
            ['other', 'api_access_revoked'], ['auth', 'oauth_access_revoked'], ['auth', 'oauth_consent_revoked'],
            ['email', 'email_queue_cancel'], ['organization', 'member_removed'], ['organization', 'member_role_changed'],
            ['admin', 'tier_updated'], ['privacy', 'consent_withdraw'],
        ] as [$category, $type]) {
            $this->assertSame('kept', LogRetention::classify($category, $type), $type);
        }

        $this->assertSame('ordinary', LogRetention::classify('account', 'profile_updated'));
        $this->assertSame('unclassified', LogRetention::classify('account', 'something_new'));
        $this->assertSame('unclassified', LogRetention::classify('', 'profile_updated'));
    }
}
