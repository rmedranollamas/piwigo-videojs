<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Security;

/**
 * Strict validator and safe reader for local .strm playlist pointer files.
 * Eliminates stored XSS (SEC-WEB-001), server-side fopen() SSRF (SEC-EXEC-012),
 * case-sensitive extension bugs, and fatal die() aborts.
 */
final class StrmUrlValidator
{
    private const MAX_STRM_BYTES = 2048;

    /**
     * Reads and strictly validates a local .strm stream URL.
     * Never calls die(), never opens remote URLs via fopen(), and only allows http(s) URLs.
     */
    public static function readStrmFile(
        string $imagePath,
        bool $blockPrivateIps = true,
        ?string $allowedRoot = null,
    ): ?string {
        if ($imagePath === '' || str_contains($imagePath, "\0")) {
            return null;
        }
        // Block remote URLs and PHP stream wrappers before any filesystem access (SEC-EXEC-012)
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $imagePath)) {
            return null;
        }
        if (function_exists('url_is_remote') && \url_is_remote($imagePath)) {
            return null;
        }
        // Reject explicit parent-directory traversal segments
        if (preg_match('#(?:^|[/\\\\])\.\.(?:$|[/\\\\])#', $imagePath)) {
            return null;
        }

        if (strtolower(pathinfo($imagePath, PATHINFO_EXTENSION)) !== 'strm') {
            return null;
        }

        $realPath = @realpath($imagePath);
        if (
            $realPath === false
            || !is_file($realPath)
            || !is_readable($realPath)
            || strtolower(pathinfo($realPath, PATHINFO_EXTENSION)) !== 'strm'
        ) {
            return null;
        }

        if ($allowedRoot !== null) {
            if ($allowedRoot === '' || str_contains($allowedRoot, "\0")) {
                return null;
            }
            $realRoot = @realpath($allowedRoot);
            if ($realRoot === false || !is_dir($realRoot)) {
                return null;
            }
            $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (!str_starts_with($realPath, $rootPrefix)) {
                return null;
            }
        }

        $fh = @fopen($realPath, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            // Read up to MAX_STRM_BYTES + 3 bytes so >2048-byte lines are detected rather than silently truncated
            $rawLine = fgets($fh, self::MAX_STRM_BYTES + 4);
        } finally {
            fclose($fh);
        }

        if (!is_string($rawLine)) {
            return null;
        }

        $candidate = trim(str_replace(["\r", "\n"], '', $rawLine));
        if ($candidate === '' || strlen($candidate) > self::MAX_STRM_BYTES) {
            return null;
        }

        return self::validateUrl($candidate, $blockPrivateIps);
    }

    /**
     * Alias for readStrmFile() matching Volume IX §9.1.4 naming.
     */
    public static function readStreamUrl(
        string $imagePath,
        bool $blockPrivateIps = true,
        ?string $allowedRoot = null,
    ): ?string {
        return self::readStrmFile($imagePath, $blockPrivateIps, $allowedRoot);
    }

    /**
     * Strictly validates a stream URL (http/https only, no XSS breakout chars, optional SSRF/private IP block).
     */
    public static function validateUrl(string $url, bool $blockPrivateIps = true): ?string
    {
        if ($url === '' || strlen($url) > self::MAX_STRM_BYTES) {
            return null;
        }

        // Reject HTML/JS attribute breakout characters and ASCII control chars unconditionally
        if (preg_match('/[\x00-\x20\x7F"\'<>`\\\\]/', $url)) {
            return null;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (
            !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || $parts['scheme'] === ''
            || $parts['host'] === ''
        ) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            return null;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '') {
            return null;
        }

        if ($blockPrivateIps && self::isPrivateOrLocalHost($host)) {
            return null;
        }

        return $url;
    }

    private static function isPrivateOrLocalHost(string $host): bool
    {
        $normalized = rtrim($host, '.');
        if (
            $normalized === ''
            || $normalized === 'localhost'
            || str_ends_with($normalized, '.localhost')
            || str_ends_with($normalized, '.local')
            || str_ends_with($normalized, '.internal')
        ) {
            return true;
        }

        // Standard IPv4 / IPv6 literal check
        if (filter_var($normalized, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
            // Check IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
            $packed = @inet_pton($normalized);
            if (is_string($packed) && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\x00", 10) . "\xff\xff")) {
                $mappedV4 = @inet_ntop(substr($packed, 12, 4));
                if (
                    !is_string($mappedV4)
                    || filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                ) {
                    return true;
                }
            }
            return false;
        }

        // Reject decimal/hex/octal/shorthand IPv4 encodings (e.g. 2130706433, 0x7f000001, 0177.0.0.1, 127.1)
        if (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $normalized)) {
            $long = ip2long($normalized);
            if ($long === false) {
                return true;
            }
            $dotted = long2ip($long);
            return filter_var($dotted, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }
}
