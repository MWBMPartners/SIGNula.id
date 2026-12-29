<?php
/**
 * The API descriptions must list the same addresses the code serves, both ways.
 *
 * Two files, both outside the web root:
 *   openapi.yaml           "Sign in with SIGNula.id", offered to app developers
 *   openapi-internal.yaml  everything else, for SIGNula administrators
 *
 * Every PHP file under oauth/, .well-known/, saml/, webhooks/ and api/ must be
 * described in one of them, or be named in NOT_AN_API below. So adding an
 * address without describing it, removing one that is still described, or
 * leaving a stale name in the list, all turn this red.
 *
 * Needs no database and no web server, so CI can run it on its own.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula\Tests\Unit\API
 */

namespace SIGNula\Tests\Unit\API;

use SIGNula\Tests\TestCase;

class OpenApiSpecTest extends TestCase
{
    private const METHODS = 'get|post|put|patch|delete';

    /** The folders whose every PHP file must be accounted for */
    private const API_FOLDERS = ['oauth', '.well-known', 'saml', 'webhooks', 'api'];

    /**
     * PHP files in those folders that are not an API: pages a person uses, or
     * the router (its routes are compared one by one). Keep it short, with the
     * reason beside each.
     */
    private const NOT_AN_API = [
        'api/v1/index.php'    => 'the router itself; testEveryRouteIsDescribed reads its routes',
        'api/docs/index.php'  => 'the developer guide page',
        'api/docs/guides/index.php' => 'the developer guides',
        'api/docs/openapi.php' => 'hands out these description files',
        'api/docs/swagger/index.php' => 'the reference page',
        'oauth/authorize.php' => 'browser page: signing in to SIGNula WITH Google and others',
        'oauth/callback.php'  => 'browser page: where those providers send the person back',
    ];

    private static function webRoot(): string
    {
        return dirname(__DIR__, 3) . '/web/public_html';
    }

    private static function specFile(string $name): string
    {
        return dirname(__DIR__, 3) . '/web/private_html/api/docs/' . $name;
    }

    /**
     * Routes registered in api/v1/index.php, as "METHOD /path" below /api/v1.
     * Read from the source: the file dispatches a request when included.
     *
     * @return string[]
     */
    private function routerRoutes(): array
    {
        $routes = [];
        $prefix = '';
        foreach (file(self::webRoot() . '/api/v1/index.php') as $line) {
            if (preg_match('/^\s*\$router->group\(\s*\'([^\']+)\'/', $line, $m)) {
                $prefix = $m[1];
            } elseif (preg_match('/^\}\);/', $line)) {
                $prefix = '';
            } elseif (preg_match('/^\s*\$router->(' . self::METHODS . ')\(\s*\'([^\']+)\'/', $line, $m)) {
                $path = $prefix . $m[2];
                $this->assertStringStartsWith('/api/v1/', $path);
                $routes[] = strtoupper($m[1]) . ' ' . substr($path, strlen('/api/v1'));
            }
        }

        return $routes;
    }

    /**
     * The `paths:` of one description file. A small line reader (no YAML
     * extension needed): path keys are indented 2 spaces, methods and
     * `servers` 4.
     *
     * @return array<string,array{methods:string[],server:?string}>
     */
    private function specPaths(string $name): array
    {
        $paths = [];
        $inPaths = false;
        $current = null;
        foreach (file(self::specFile($name)) as $line) {
            $line = rtrim($line);
            if (preg_match('/^[A-Za-z]/', $line)) {
                $inPaths = $line === 'paths:';
                continue;
            }
            if (!$inPaths) {
                continue;
            }
            if (preg_match('#^  (/\S*):$#', $line, $m)) {
                $current = $m[1];
                $this->assertArrayNotHasKey($current, $paths, "path listed twice in {$name}: {$current}");
                $paths[$current] = ['methods' => [], 'server' => null];
            } elseif ($current !== null && preg_match('/^    (' . self::METHODS . '):$/', $line, $m)) {
                $paths[$current]['methods'][] = strtoupper($m[1]);
            } elseif ($current !== null && $paths[$current]['server'] === null
                && preg_match('#^      - url: (https://[^/]+)(\S*)$#', $line, $m)) {
                // The part after the host of the first (production) server
                $paths[$current]['server'] = $m[2];
            }
        }
        $this->assertNotSame([], $paths, "no paths read from {$name}");

        return $paths;
    }

    /** The PHP file (relative to the web root) that serves an address, or null */
    private static function fileFor(string $address): ?string
    {
        foreach ([$address . '.php', $address . '/index.php'] as $candidate) {
            if (is_file(self::webRoot() . $candidate)) {
                return ltrim($candidate, '/');
            }
        }

        return null;
    }

    /**
     * Where each described path of both files lives.
     * A path with no file and no `server` of its own is a router route.
     *
     * @return array<string,?string> "file.yaml /path" => PHP file, or null for the router
     */
    private function describedFiles(): array
    {
        $files = [];
        foreach ($this->specPaths('openapi.yaml') as $path => $entry) {
            // The public file's addresses are all served from the site root
            $files['openapi.yaml ' . $path] = self::fileFor($entry['server'] . $path) ?? '?';
        }
        foreach ($this->specPaths('openapi-internal.yaml') as $path => $entry) {
            if ($entry['server'] !== null) {
                $files['openapi-internal.yaml ' . $path] = self::fileFor($entry['server'] . $path) ?? '?';
            } else {
                // Folders with their own index.php under api/v1, else the router
                $files['openapi-internal.yaml ' . $path] = self::fileFor('/api/v1' . $path);
            }
        }

        return $files;
    }

    public function testEveryRouteIsDescribed(): void
    {
        $routes = $this->routerRoutes();
        $this->assertGreaterThan(40, count($routes), 'the route reader found too little');

        $spec = $this->specPaths('openapi-internal.yaml');
        $missing = [];
        foreach ($routes as $route) {
            [$method, $path] = explode(' ', $route);
            if (!isset($spec[$path]) || $spec[$path]['server'] !== null
                || !in_array($method, $spec[$path]['methods'], true)) {
                $missing[] = $route;
            }
        }

        $this->assertSame([], $missing, 'routes missing from openapi-internal.yaml');
    }

    public function testEveryDescribedAddressExists(): void
    {
        $routes = $this->routerRoutes();
        $unknown = [];
        foreach ($this->describedFiles() as $key => $file) {
            [$name, $path] = explode(' ', $key);
            $entry = $this->specPaths($name)[$path];
            $this->assertNotSame([], $entry['methods'], "no methods under {$key}");

            if ($file === '?') {
                $unknown[] = $key;
            } elseif ($file === null) {
                foreach ($entry['methods'] as $method) {
                    if (!in_array("{$method} {$path}", $routes, true)) {
                        $unknown[] = "{$method} {$key}";
                    }
                }
            }
        }

        $this->assertSame([], $unknown, 'described addresses that do not exist');
    }

    public function testEveryApiFileIsDescribedOrNamed(): void
    {
        $described = array_values(array_filter($this->describedFiles()));
        $found = [];
        foreach (self::API_FOLDERS as $folder) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::webRoot() . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $item) {
                if ($item->getExtension() === 'php') {
                    $found[] = substr(str_replace('\\', '/', $item->getPathname()), strlen(self::webRoot()) + 1);
                }
            }
        }
        $this->assertGreaterThan(30, count($found), 'the file finder found too little');

        $missing = array_values(array_diff($found, $described, array_keys(self::NOT_AN_API)));
        sort($missing);
        $this->assertSame([], $missing, 'PHP addresses in neither description nor NOT_AN_API');

        $stale = array_values(array_diff(array_keys(self::NOT_AN_API), $found));
        $this->assertSame([], $stale, 'NOT_AN_API names files that are not there');

        $both = array_values(array_intersect(array_keys(self::NOT_AN_API), $described));
        $this->assertSame([], $both, 'NOT_AN_API names files that are described after all');
    }

    public function testNoAddressIsInBothDescriptions(): void
    {
        $public = array_keys($this->specPaths('openapi.yaml'));
        $internal = array_keys($this->specPaths('openapi-internal.yaml'));
        $this->assertSame([], array_values(array_intersect($public, $internal)));
    }
}
