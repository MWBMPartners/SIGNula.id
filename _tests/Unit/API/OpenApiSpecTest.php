<?php
/**
 * The published API description must list the same addresses the code serves.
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

    private static function webRoot(): string
    {
        return dirname(__DIR__, 3) . '/web/public_html';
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
     * Paths in openapi.yaml. A small line reader (no YAML extension needed):
     * path keys are indented 2 spaces, methods and `servers` 4.
     *
     * @return array<string,array{methods:string[],server:?string}>
     */
    private function specPaths(): array
    {
        $paths = [];
        $inPaths = false;
        $current = null;
        foreach (file(self::webRoot() . '/api/docs/openapi.yaml') as $line) {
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
                $this->assertArrayNotHasKey($current, $paths, "path listed twice: {$current}");
                $paths[$current] = ['methods' => [], 'server' => null];
            } elseif ($current !== null && preg_match('/^    (' . self::METHODS . '):$/', $line, $m)) {
                $paths[$current]['methods'][] = strtoupper($m[1]);
            } elseif ($current !== null && $paths[$current]['server'] === null
                && preg_match('#^      - url: (https://[^/]+)(\S*)$#', $line, $m)) {
                // The part after the host of the first (production) server
                $paths[$current]['server'] = $m[2];
            }
        }

        return $paths;
    }

    public function testEveryRouteIsDescribed(): void
    {
        $routes = $this->routerRoutes();
        $this->assertGreaterThan(40, count($routes), 'the route reader found too little');

        $spec = $this->specPaths();
        $missing = [];
        foreach ($routes as $route) {
            [$method, $path] = explode(' ', $route);
            if (!isset($spec[$path]) || $spec[$path]['server'] !== null
                || !in_array($method, $spec[$path]['methods'], true)) {
                $missing[] = $route;
            }
        }

        $this->assertSame([], $missing, 'routes missing from openapi.yaml');
    }

    public function testEveryDescribedAddressExists(): void
    {
        $routes = $this->routerRoutes();
        $unknown = [];
        foreach ($this->specPaths() as $path => $entry) {
            $this->assertNotSame([], $entry['methods'], "no methods under {$path}");

            if ($entry['server'] !== null) {
                // Served by a file outside the router, at its own base address
                $file = self::webRoot() . $entry['server'] . $path;
                if (!is_file($file . '.php') && !is_file($file . '/index.php')) {
                    $unknown[] = $path;
                }
                continue;
            }

            // Folders with their own index.php under api/v1 (export and the like)
            if (is_file(self::webRoot() . '/api/v1' . $path . '/index.php')) {
                continue;
            }
            foreach ($entry['methods'] as $method) {
                if (!in_array("{$method} {$path}", $routes, true)) {
                    $unknown[] = "{$method} {$path}";
                }
            }
        }

        $this->assertSame([], $unknown, 'openapi.yaml describes addresses that do not exist');
    }
}
