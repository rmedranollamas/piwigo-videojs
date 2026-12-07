<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

/**
 * Safe JSON metadata and configuration codec with restricted read-only legacy PHP-serialized fallback.
 * Eliminates unsafe object deserialization (CWE-502) and PHP 8 TypeError aborts on truncated rows.
 */
final class VjsMetadataCodec
{
    private const MAX_DEPTH = 32;

    private static ?\stdClass $stripSentinel = null;

    /**
     * Encodes metadata as UTF-8 JSON after normalizing SimpleXMLElement values and stripping unsafe objects.
     *
     * @param array<int|string, mixed> $data
     */
    public static function encode(array $data): string
    {
        $sanitized = self::sanitizeArray($data, 0);

        return json_encode(
            $sanitized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Decodes JSON payloads natively and falls back read-only to allowed_classes=false for pre-migration rows.
     * Always returns a sanitized array free of arbitrary PHP objects or __PHP_Incomplete_Class instances.
     *
     * @return array<int|string, mixed>
     */
    public static function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return self::sanitizeArray($raw, 0);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $trimmed = ltrim($raw);
        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            try {
                $decoded = json_decode($raw, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
                return is_array($decoded) ? self::sanitizeArray($decoded, 0) : [];
            } catch (\JsonException) {
                return [];
            }
        }

        // Legacy PHP-serialized migration fallback: strictly forbid class instantiation (CWE-502)
        $legacy = @unserialize($raw, ['allowed_classes' => false]);
        return is_array($legacy) ? self::sanitizeArray($legacy, 0) : [];
    }

    /**
     * Decodes a persisted plugin configuration payload and merges it onto optional default values.
     *
     * @param array<int|string, mixed> $defaults
     * @return array<int|string, mixed>
     */
    public static function decodeConfig(mixed $raw, array $defaults = []): array
    {
        $decoded = self::decode($raw);
        if ($defaults === []) {
            return $decoded;
        }

        return self::mergeDefaults($defaults, $decoded);
    }

    private static function stripSentinel(): \stdClass
    {
        if (self::$stripSentinel === null) {
            self::$stripSentinel = new \stdClass();
        }
        return self::$stripSentinel;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private static function sanitizeArray(array $data, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        $sentinel = self::stripSentinel();
        $wasList = array_is_list($data);
        $strippedAny = false;
        $out = [];

        foreach ($data as $key => $value) {
            $normalized = self::normalizeValue($value, $depth + 1);
            if ($normalized === $sentinel) {
                $strippedAny = true;
                continue;
            }
            $out[$key] = $normalized;
        }

        if ($wasList && $strippedAny) {
            return array_values($out);
        }

        return $out;
    }

    private static function normalizeValue(mixed $value, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }

        if (is_array($value)) {
            return self::sanitizeArray($value, $depth);
        }

        if ($value instanceof \SimpleXMLElement) {
            if ($depth >= self::MAX_DEPTH) {
                return (string) $value;
            }
            $children = $value->children();
            if ($children->count() === 0) {
                return (string) $value;
            }
            $sentinel = self::stripSentinel();
            $out = [];
            foreach ($children as $childName => $childNode) {
                $normalized = self::normalizeValue($childNode, $depth + 1);
                if ($normalized === $sentinel) {
                    continue;
                }
                if (array_key_exists($childName, $out)) {
                    if (!is_array($out[$childName]) || !array_is_list($out[$childName])) {
                        $out[$childName] = [$out[$childName]];
                    }
                    $out[$childName][] = $normalized;
                } else {
                    $out[$childName] = $normalized;
                }
            }
            return $out;
        }

        // Strip arbitrary PHP objects (including __PHP_Incomplete_Class) and resources
        return self::stripSentinel();
    }

    /**
     * Recursively merges decoded configuration keys onto default values for associative sub-arrays.
     *
     * @param array<int|string, mixed> $defaults
     * @param array<int|string, mixed> $overrides
     * @return array<int|string, mixed>
     */
    private static function mergeDefaults(array $defaults, array $overrides): array
    {
        $result = $defaults;
        foreach ($overrides as $key => $value) {
            if (
                array_key_exists($key, $result)
                && is_array($result[$key])
                && is_array($value)
                && !array_is_list($result[$key])
                && ($value === [] || !array_is_list($value))
            ) {
                $result[$key] = self::mergeDefaults($result[$key], $value);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }
}
