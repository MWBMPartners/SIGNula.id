<?php
/**
 * What the SAML redirect binding verifies must be what the page acts on.
 *
 * @package SIGNula\Tests\Unit\Security
 * @see     web/private_html/security/SamlRedirectBinding.php
 */

namespace SIGNula\Tests\Unit\Security;

use SIGNula\Tests\TestCase;
use SamlRedirectBinding;

requireSource('private_html/security/SamlRedirectBinding.php');

class SamlRedirectBindingTest extends TestCase
{
    public function testRepeatedOrDisguisedParametersAreRefused(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $public = openssl_pkey_get_details($key)['key'];

        $url = SamlRedirectBinding::buildRedirectUrl('https://idp.test/x', 'SAMLRequest', 'abc+/=', 'state one', $private);
        $signed = (string) parse_url($url, PHP_URL_QUERY);

        $this->assertFalse(SamlRedirectBinding::hasAmbiguousParams($signed . '&other=1&other=2'));
        $this->assertTrue(SamlRedirectBinding::verifyDetachedSignature($signed, 'SAMLRequest', $public));

        foreach ([
            'SAMLRequest=evil', 'SAML%52equest=evil', '+SAMLRequest=evil', 'SAMLRequest%00x=evil',
            'SAMLRequest[]=evil', 'RelayState=x', 'SigAlg=x', 'Signature=x', 'Signatur%65=x',
        ] as $extra) {
            foreach ([$signed . '&' . $extra, $extra . '&' . $signed] as $query) {
                $this->assertTrue(SamlRedirectBinding::hasAmbiguousParams($query), $query);
                $this->assertFalse(SamlRedirectBinding::verifyDetachedSignature($query, 'SAMLRequest', $public), $query);
            }
        }
    }
}
