<?php
/**
 * 🧪 The Authorization header reaches PHP behind Apache and FastCGI.
 *
 * The .htaccess rule itself needs a real Apache; here it is only checked to be
 * present. The copy from REDIRECT_HTTP_AUTHORIZATION is run for real.
 *
 * @package SIGNula\Tests\Integration\Config
 */

namespace SIGNula\Tests\Integration\Config;

use SIGNula\Tests\TestCase;

class AuthorizationHeaderTest extends TestCase
{
    public function testTheRewrittenHeaderIsCopiedBack(): void
    {
        $code = 'require $argv[1]; echo $_SERVER["HTTP_AUTHORIZATION"] ?? "none";';
        $env = getenv();
        $env['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer abc';
        $env['ENCRYPTION_KEY'] = ENCRYPTION_KEY;
        $env['DB_PORT'] = getenv('DB_PORT') ?: (ini_get('mysqli.default_port') ?: '3306');
        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', PROJECT_ROOT . '/web/_config/config.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, PROJECT_ROOT, $env
        );
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertStringEndsWith('Bearer abc', $out);
    }

    public function testHtaccessPassesTheHeaderOn(): void
    {
        $this->assertStringContainsString(
            'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
            file_get_contents(PROJECT_ROOT . '/web/public_html/.htaccess')
        );
    }
}
