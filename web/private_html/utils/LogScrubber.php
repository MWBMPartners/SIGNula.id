<?php
/**
 * ============================================================================
 * 🧼 SIGNula - Log Scrubber
 * ============================================================================
 *
 * The one place that decides what may be written to an error log, an activity
 * log or a log file (#186). Logs are for finding faults, so they keep what
 * happened, where, and the NAMES of request fields, never what was typed.
 *
 * Every writer goes through here: ErrorLogger, ActivityLogger, app_log() (the
 * replacement for error_log()) and the few direct INSERTs into log tables.
 *
 * What it cannot do: recognise a person's name, or a short password, written
 * into free text. Never put either into a log message; put the user number.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package    SIGNula
 * @subpackage Utils
 * ============================================================================
 */

// 🚫 Prevent direct access
if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}

final class LogScrubber
{
    private const REMOVED = '[removed]';

    /** Longest single piece of text kept */
    private const MAX_LENGTH = 4000;

    /**
     * Request fields whose VALUES may be kept: they choose what a page does
     * and never carry anything about a person. Everything else keeps its name
     * only. Add to this list with care.
     */
    private const VALUE_ALLOWED = [
        'action', 'format', 'grant_type', 'limit', 'offset', 'order', 'page',
        'per_page', 'provider', 'response_type', 'sort', 'tab', 'view',
    ];

    /**
     * Request headers whose VALUES may be kept. Every other header (cookies,
     * Authorization, API keys, forwarded addresses, anything new) keeps its
     * name only. Referer is kept as an address with its values removed.
     */
    private const HEADER_ALLOWED = [
        'accept', 'accept-encoding', 'accept-language', 'content-length',
        'content-type', 'host', 'origin', 'referer', 'sec-fetch-dest',
        'sec-fetch-mode', 'sec-fetch-site', 'x-requested-with',
    ];

    /** Keys that hold something about a person or a secret (spaces, _ and - ignored) */
    private const SENSITIVE_KEY = '/passw|passphrase|secret|token|otp|cookie|authori[sz]ation|e?mail|username|displayname|fullname|firstname|lastname|surname|(^|patron|client|member|user|recipient|sender|parent|child|contact|account)name$|^name$|phone|mobile|^dob$|dateofbirth|birth|address|apikey|signature|assertion|session|^code$|verificationcode|backupcode|^pin$|^to$|recipient/';

    /**
     * Clean a piece of free text: a message, a stack trace, a description.
     *
     * @param string $text    Text to clean
     * @param bool   $maskIps Shorten IP addresses (error logs and files; the
     *                        security audit trail keeps them)
     */
    public static function text(string $text, bool $maskIps = false): string
    {
        if ($text === '') {
            return '';
        }

        // A regular expression with /u gives nothing back for broken text
        $text = mb_scrub(substr($text, 0, self::MAX_LENGTH * 2), 'UTF-8');

        // Values the database quotes back in its own error messages
        $text = preg_replace(
            ["/Duplicate entry '.*?' for key/su", "/near '.*' at line/su", "/\bvalue: '.*?'(?= for | at |\.|$)/su"],
            ["Duplicate entry '[removed]' for key", "near '[removed]' at line", "value: '[removed]'"],
            $text
        ) ?? self::REMOVED;

        // Whole header lines, then a bare "Bearer xyz"
        $text = preg_replace(
            ['/\b(Cookie|Set-Cookie|Authorization|X-API-Key)(["\']?\s*:\s*)[^\r\n]+/iu', '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/u'],
            ['$1$2[removed]', '$1 [removed]'],
            $text
        ) ?? self::REMOVED;

        // Query strings inside the text
        $text = preg_replace_callback(
            '/\?([^\s"\'<>?#]*=[^\s"\'<>#]*)/u',
            static fn(array $m): string => '?' . self::query($m[1]),
            $text
        ) ?? self::REMOVED;

        // E-mail addresses, written plainly or as they appear in an address
        $text = preg_replace(
            '/[\p{L}\p{N}._%+\-!#$*{|}~^`\']+(?:@|%40)[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*/iu',
            '[email]',
            $text
        ) ?? self::REMOVED;

        // name=value pairs whose name says the value is private
        $text = preg_replace(
            [
                '/\b(\w*(?:password|passwd|pwd|secret|token|code|otp|pin|key_secret|apikey|api_key|signature|state|nonce|assertion|samlresponse|samlrequest|relaystate|dob|email|username|name))(=)(?!\[)[^\s&"\',;)}\]]+/iu',
                '/\b(\w*(?:password|passwd|secret|token|otp|dob))(["\']?\s*(?::|=>)\s*["\']?)(?!\[)[^\s&"\',;)}\]]+/iu',
            ],
            '$1$2[removed]',
            $text
        ) ?? self::REMOVED;

        // Signed tokens (JWT), long hex and long mixed letters-and-digits
        $text = preg_replace(
            ['/eyJ[\w\-]+\.[\w\-]+\.[\w\-]*/u', '/\b[0-9a-f]{20,}\b/iu'],
            '[token]',
            $text
        ) ?? self::REMOVED;
        $text = preg_replace_callback(
            '/[A-Za-z0-9_+\-]{20,}={0,2}/u',
            static fn(array $m): string => (preg_match_all('/[0-9]/', $m[0]) >= 2 && preg_match('/[A-Za-z]/', $m[0]))
                ? '[token]' : $m[0],
            $text
        ) ?? self::REMOVED;

        // Dates (a date of birth looks like any other date)
        $text = preg_replace(
            '/\b(?:(?:19|20)\d\d-\d\d-\d\d|\d{1,2}[\/.]\d{1,2}[\/.](?:19|20)\d\d)\b/u',
            '[date]',
            $text
        ) ?? self::REMOVED;

        if ($maskIps) {
            $text = preg_replace_callback(
                '/(?<![\w.:])(?:(?:\d{1,3}\.){3}\d{1,3}|[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7})(?![\w.:])/iu',
                static fn(array $m): string => filter_var($m[0], FILTER_VALIDATE_IP) ? self::ip($m[0]) : $m[0],
                $text
            ) ?? self::REMOVED;
        }

        // Phone numbers, and codes or other long runs of digits
        $text = preg_replace(
            ['/\+\d[\d ()\-]{7,}\d/u', '/(?<![\d.])\d{6,}(?![\d.])/u'],
            '[number]',
            $text
        ) ?? self::REMOVED;

        return mb_strcut($text, 0, self::MAX_LENGTH, 'UTF-8');
    }

    /**
     * Clean structured details (context, metadata, audit changes).
     *
     * @param bool $maskIps   Shorten IP addresses
     * @param bool $byKeyName Also drop text held under a private-looking key.
     *                        Off for the admin audit trail, where "name" is
     *                        the name of the thing that was changed.
     */
    public static function data(array $data, bool $maskIps = false, bool $byKeyName = true, int $depth = 0): array
    {
        if ($depth > 6) {
            return [self::REMOVED];
        }

        $clean = [];

        foreach ($data as $key => $value) {
            $safeKey = is_int($key) ? $key : self::text((string) $key);
            $plain = strtolower(str_replace(['_', '-', ' '], '', (string) $key));
            $isIp = preg_match('/^(ip|ipaddress|clientip|remoteip)$|ipaddress$/', $plain) === 1;
            // An id, count or flag about an e-mail or token is not the thing itself
            $private = $byKeyName && !$isIp
                && preg_match(self::SENSITIVE_KEY, $plain) === 1
                && preg_match('/(id|ids|count|type|status|at|sent|length|verified|enabled)$/', $plain) !== 1;

            if ($private && $value !== null && !is_bool($value)) {
                $clean[$safeKey] = self::REMOVED;
            } elseif (is_array($value)) {
                $clean[$safeKey] = self::data($value, $maskIps, $byKeyName, $depth + 1);
            } elseif (is_string($value)) {
                if ($isIp) {
                    $clean[$safeKey] = $maskIps ? self::ip($value) : self::text($value);
                } elseif (preg_match('/(url|uri|redirect|referr?er)$/', $plain) === 1) {
                    $clean[$safeKey] = self::url($value, $maskIps);
                } else {
                    $clean[$safeKey] = self::text($value, $maskIps);
                }
            } elseif (is_object($value)) {
                $clean[$safeKey] = '[object]';
            } else {
                $clean[$safeKey] = $value;
            }
        }

        return $clean;
    }

    /**
     * Clean a web address: the path stays, query field names stay, values go
     * unless the field is on the short list, and the fragment is dropped.
     */
    public static function url(string $url, bool $maskIps = false): string
    {
        $url = explode('#', $url, 2)[0];
        [$base, $query] = array_pad(explode('?', $url, 2), 2, null);

        // user:password@host
        $base = preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/]*@#i', '$1', $base) ?? self::REMOVED;

        $parts = preg_split('#(://[^/]*|/)#', $base, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }
            $decoded = rawurldecode($part);
            $cleaned = self::text($decoded, $maskIps);
            if ($cleaned !== $decoded) {
                $parts[$i] = $cleaned;
            }
        }
        $base = implode('', $parts);

        return $query === null ? $base : $base . '?' . self::query($query);
    }

    /** "a=1&token=x" becomes "a=[removed]&token=[removed]" */
    private static function query(string $query): string
    {
        $out = [];

        foreach (array_slice(explode('&', $query), 0, 50) as $pair) {
            if ($pair === '') {
                continue;
            }
            if (!str_contains($pair, '=')) {
                $out[] = self::REMOVED;
                continue;
            }
            [$name, $value] = explode('=', $pair, 2);
            $name = urldecode($name);
            $out[] = self::fieldName($name) . '='
                . (in_array(strtolower($name), self::VALUE_ALLOWED, true)
                    ? rawurlencode(self::text(urldecode($value)))
                    : self::REMOVED);
        }

        return implode('&', $out);
    }

    /** A field name is kept only if it looks like one (somebody can send anything) */
    private static function fieldName(string $name): string
    {
        $clean = self::text($name);

        return preg_match('/^[\w\-.:\[\]]{1,64}$/', $clean) === 1 ? $clean : '[field]';
    }

    /**
     * What a request carried: field names, and values only for the short list.
     *
     * @return array{GET: array, POST: array, FILES: array}
     */
    public static function requestData(array $get, array $post, array $files): array
    {
        $describe = static function (array $fields): array {
            $out = [];
            foreach (array_slice($fields, 0, 50, true) as $name => $value) {
                $key = self::fieldName((string) $name);
                $out[$key] = (in_array(strtolower((string) $name), self::VALUE_ALLOWED, true) && is_scalar($value))
                    ? self::text((string) $value)
                    : self::REMOVED;
            }

            return $out;
        };

        // Uploads: the field names only, never the file names
        $uploads = [];
        foreach (array_keys($files) as $name) {
            $uploads[] = self::fieldName((string) $name);
        }

        return ['GET' => $describe($get), 'POST' => $describe($post), 'FILES' => $uploads];
    }

    /** Request headers from $_SERVER, cleaned */
    public static function headers(array $server, bool $maskIps = false): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!str_starts_with((string) $key, 'HTTP_') || !is_string($value)) {
                continue;
            }
            $name = str_replace('_', '-', substr((string) $key, 5));
            $lower = strtolower($name);

            if ($lower === 'user-agent') {
                continue; // has a column of its own
            }

            $safeName = preg_match('/^[A-Z0-9\-]{1,64}$/', $name) === 1 ? $name : '[header]';

            if (!in_array($lower, self::HEADER_ALLOWED, true)) {
                $headers[$safeName] = self::REMOVED;
            } elseif ($lower === 'referer' || $lower === 'origin') {
                $headers[$safeName] = self::url($value, $maskIps);
            } else {
                $headers[$safeName] = self::text($value, $maskIps);
            }
        }

        return $headers;
    }

    /**
     * A browser description. Only addresses and tokens can be hiding in it,
     * and the rest must stay exactly as sent: "new device" checks compare it,
     * and its version numbers look like IP addresses and dates.
     */
    public static function userAgent(string $userAgent): string
    {
        return mb_strcut(
            preg_replace('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*/u', '[email]', mb_scrub($userAgent, 'UTF-8')) ?? self::REMOVED,
            0,
            500,
            'UTF-8'
        );
    }

    /** Shorten an IP address: the last part of IPv4, all but the first 48 bits of IPv6 */
    public static function ip(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return $ip === '' ? '' : self::REMOVED;
        }

        $keep = strlen($packed) === 4 ? 3 : 6;

        return (string) inet_ntop(substr($packed, 0, $keep) . str_repeat("\0", strlen($packed) - $keep));
    }
}

/**
 * Use this instead of error_log(): the same call, cleaned first.
 */
if (!function_exists('app_log')) {
    function app_log(string $message, int $messageType = 0, ?string $destination = null): bool
    {
        $message = rtrim($message, "\r\n");
        $line = LogScrubber::text($message, true);

        // PHP adds no new line of its own when writing to a named file
        return $messageType === 3
            ? error_log($line . PHP_EOL, 3, (string) $destination)
            : error_log($line);
    }
}
