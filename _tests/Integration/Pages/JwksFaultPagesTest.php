<?php
/**
 * 🧪 The key list says "try again" on a fault, never "there are no keys".
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';

class JwksFaultPagesTest extends PageTestCase
{
    private const KEYS = "settingKey LIKE 'jwt.signing_key.%'";

    public function testStoredButUnreadableKeysAreAFault(): void
    {
        $before = $this->sql("SELECT * FROM tblSettings WHERE " . self::KEYS);
        $this->sql("DELETE FROM tblSettings WHERE " . self::KEYS);
        try {
            // Nothing stored is a true, empty answer
            $none = $this->http('GET', '/.well-known/jwks.json');
            $this->assertSame([200, ['keys' => []]], [$none['status'], json_decode($none['body'], true)]);

            $this->sql("INSERT INTO tblSettings (settingKey, settingValue, settingType, settingCategory, isSensitive)
                VALUES ('jwt.signing_key.broken.public_jwk', 'not json', 'string', 'jwt', 0)");
            $fault = $this->http('GET', '/.well-known/jwks.json');
            $this->assertSame([503, ['error' => 'temporarily_unavailable']],
                [$fault['status'], json_decode($fault['body'], true)]);
        } finally {
            $this->sql("DELETE FROM tblSettings WHERE " . self::KEYS);
            foreach ($before as $row) {
                $this->sql('INSERT INTO tblSettings (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
                    . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
            }
        }
    }
}
