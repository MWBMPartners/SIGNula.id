<?php
/**
 * A SAML answer must pass the SAML schema: services that check it refuse the
 * whole sign-in otherwise.
 *
 * @package SIGNula\Tests\Integration\Auth
 * @see     web/private_html/auth/SamlResponseBuilder.php
 */

namespace SIGNula\Tests\Integration\Auth;

use DOMDocument;
use Database;
use SIGNula\Tests\DatabaseTestCase;
use SamlKeyManager;
use SamlResponseBuilder;
use SamlServiceProviderManager;

requireSource('_config/database.php');
requireSource('private_html/security/SecurityUtils.php');
requireSource('private_html/utils/ActivityLogger.php');
requireSource('private_html/utils/ErrorLogger.php');
requireSource('private_html/security/SamlXmlLibLoader.php');
requireSource('private_html/security/SamlKeyManager.php');
requireSource('private_html/security/SamlXmlSignature.php');
requireSource('private_html/auth/SamlServiceProviderManager.php');
requireSource('private_html/auth/SamlMetadataService.php');
requireSource('private_html/auth/SamlResponseBuilder.php');

class SamlResponseSchemaTest extends DatabaseTestCase
{
    // The code under test has its own connection, so it cannot see an open transaction
    protected bool $useTransactions = false;

    private array $madeUsers = [];
    private array $madeServices = [];

    protected function tearDown(): void
    {
        foreach ($this->madeServices as $spID) {
            Database::query('DELETE FROM tblSAMLAssertions WHERE spID = ?', [$spID], 'i');
            Database::query('DELETE FROM tblSAMLServiceProviders WHERE spID = ?', [$spID], 'i');
        }
        foreach ($this->madeUsers as $userID) {
            Database::query('DELETE FROM tblUsers WHERE userID = ?', [$userID], 'i');
        }
        parent::tearDown();
    }

    public function testAnswerWithAttributesPassesTheSchema(): void
    {
        try {
            SamlKeyManager::getActiveKey();
        } catch (\Throwable $e) {
            SamlKeyManager::generateKey(true);
        }

        // A control character XML cannot hold, beside characters it must keep
        $name = "Ann\x01 & <Lee>\x0B\t\u{1F600}";
        $user = $this->createTestUser(['displayName' => $name, 'firstName' => "\x02", 'lastName' => 'Lee']);
        $this->madeUsers[] = (int) $user['userID'];
        $map = ['mail' => 'email', 'name' => 'name', 'first' => 'given_name', 'last' => 'family_name'];
        $entity = 'https://schema-' . bin2hex(random_bytes(4)) . '.example/meta';
        SamlServiceProviderManager::registerServiceProvider(
            null,
            $entity,
            'Schema test',
            ['https://schema.example/acs'],
            ['attributeMap' => $map]
        );
        $sp = SamlServiceProviderManager::getByEntityID($entity);
        $this->assertNotNull($sp);
        $this->madeServices[] = (int) $sp['spID'];

        foreach ([[true, false], [true, true]] as [$signAssertion, $signResponse]) {
            $sp['signAssertion'] = $signAssertion;
            $sp['signResponse'] = $signResponse;
            $xml = SamlResponseBuilder::buildSuccessResponse(
                $sp,
                (int) $user['userID'],
                '_request',
                'https://schema.example/acs',
                '1',
                '127.0.0.1'
            )['xml'];

            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            libxml_clear_errors();
            $loaded = $dom->loadXML($xml);
            $valid = $loaded && $dom->schemaValidate(PROJECT_ROOT . '/_tests/Fixtures/saml-schema/saml-schema-protocol-2.0.xsd');
            $errors = implode('', array_map(static fn($e) => $e->message, libxml_get_errors()));
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            $this->assertTrue($valid, $errors);

            $got = [];
            foreach ($dom->getElementsByTagName('Attribute') as $attribute) {
                $got[$attribute->getAttribute('Name')] = $attribute->textContent;
            }
            // "first" held nothing but a control character, so it is left out
            // Order not compared: the database may reorder the configured list
            $this->assertEquals(
                ['mail' => $user['email'], 'name' => "Ann & <Lee>\t\u{1F600}", 'last' => 'Lee'],
                $got
            );
        }
    }
}
