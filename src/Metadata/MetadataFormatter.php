<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

use DateTimeImmutable;
use DateTimeZone;
use SimpleXMLElement;
use Throwable;

/**
 * Pure, stateless metadata parsing, normalization, and formatting helpers shared across
 * all video metadata extractors and legacy compatibility adapters.
 */
final class MetadataFormatter
{
    /**
     * Recursively collects trimmed non-empty scalar strings from nested arrays or SimpleXMLElements.
     *
     * @param list<string> $out
     */
    public static function collectScalarStrings(mixed $value, array &$out): void
    {
        if ($value instanceof SimpleXMLElement) {
            $text = trim((string) $value);
            if ($text !== '') {
                $out[] = $text;
            }
            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectScalarStrings($item, $out);
            }
            return;
        }

        if (is_scalar($value) && !is_bool($value)) {
            $text = trim((string) $value);
            if ($text !== '') {
                $out[] = $text;
            }
        }
    }

    /**
     * Returns the first non-empty value found in $source (array or SimpleXMLElement)
     * for the given key names, as a trimmed string. Nested array values and repeated
     * XML child elements are joined with ', '.
     *
     * @param list<string> $names
     */
    public static function firstText(mixed $source, array $names): string
    {
        if (!is_array($source) && !($source instanceof SimpleXMLElement)) {
            return '';
        }

        foreach ($names as $name) {
            $parts = [];
            if ($source instanceof SimpleXMLElement) {
                $nodes = null;
                if (isset($source->{$name})) {
                    $nodes = $source->{$name};
                } elseif (isset($source->extra) && isset($source->extra->{$name})) {
                    $nodes = $source->extra->{$name};
                }
                if ($nodes instanceof SimpleXMLElement) {
                    foreach ($nodes as $node) {
                        self::collectScalarStrings($node, $parts);
                    }
                }
            } elseif (array_key_exists($name, $source)) {
                self::collectScalarStrings($source[$name], $parts);
            } else {
                continue;
            }

            if ($parts !== []) {
                return implode(', ', $parts);
            }
        }

        return '';
    }

    /**
     * Splits, trims, and case-insensitively deduplicates a keyword list separated by `,`, `;`, or newlines.
     *
     * @return list<string>
     */
    public static function splitKeywords(string $keywords): array
    {
        $parts = preg_split('/[,;\r\n]+/', $keywords);
        if (!is_array($parts)) {
            return [];
        }

        $seen = [];
        $list = [];
        $lowerFn = function_exists('mb_strtolower')
            ? static fn(string $s): string => mb_strtolower($s, 'UTF-8')
            : static fn(string $s): string => strtolower($s);

        foreach ($parts as $keyword) {
            $keyword = trim($keyword);
            if ($keyword === '') {
                continue;
            }
            $key = $lowerFn($keyword);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $list[] = $keyword;
            }
        }

        return $list;
    }

    /**
     * Cleans up a keyword list (separated by `,`, `;`, or newlines): returns it as 'a, b, c' without duplicates.
     */
    public static function cleanKeywords(string $keywords): string
    {
        return implode(', ', self::splitKeywords($keywords));
    }

    /**
     * Safely parses a scalar number or rational string ("num/den", e.g. "30000/1001" or "1/600")
     * into a finite float without ever triggering DivisionByZeroError.
     */
    public static function parseRational(string|int|float $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
            if (!is_finite($val)) {
                return null;
            }
            return $val == 0.0 ? 0.0 : $val;
        }

        $s = trim($raw);
        if ($s === '') {
            return null;
        }

        if (preg_match('/^([+-]?\d+(?:\.\d+)?)\s*\/\s*([+-]?\d+(?:\.\d+)?)$/', $s, $m) === 1) {
            $num = (float) $m[1];
            $den = (float) $m[2];
            if ($den == 0.0 || !is_finite($num) || !is_finite($den)) {
                return null;
            }
            $val = $num / $den;
            if (!is_finite($val)) {
                return null;
            }
            return $val == 0.0 ? 0.0 : $val;
        }

        if (is_numeric($s)) {
            $val = (float) $s;
            if (!is_finite($val)) {
                return null;
            }
            return $val == 0.0 ? 0.0 : $val;
        }

        return null;
    }

    /**
     * Parses duration values across numeric seconds, HH:MM:SS(.sss), MM:SS(.sss),
     * and XMP rational structs ({"Scale": "1/600", "Value": 9000} -> 15.0s).
     */
    public static function extractDurationSeconds(mixed $raw): ?float
    {
        if (is_array($raw)) {
            if (
                !isset($raw['Scale'], $raw['Value'])
                || !is_numeric($raw['Value'])
                || (!is_string($raw['Scale']) && !is_int($raw['Scale']) && !is_float($raw['Scale']))
            ) {
                return null;
            }
            $scale = self::parseRational($raw['Scale']);
            if ($scale === null) {
                return null;
            }
            $seconds = $scale * (float) $raw['Value'];
            return ($seconds > 0.0 && is_finite($seconds)) ? round($seconds, 3) : null;
        }

        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
            return ($val > 0.0 && is_finite($val)) ? round($val, 3) : null;
        }

        if (!is_string($raw)) {
            return null;
        }

        $s = trim($raw);
        if ($s === '') {
            return null;
        }
        if (is_numeric($s)) {
            $v = (float) $s;
            return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
        }

        $parts = explode(':', $s);
        if (count($parts) === 3 && is_numeric($parts[0]) && is_numeric($parts[1]) && is_numeric($parts[2])) {
            $v = ((int) $parts[0] * 3600) + ((int) $parts[1] * 60) + (float) $parts[2];
            return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
        }
        if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
            $v = ((int) $parts[0] * 60) + (float) $parts[1];
            return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
        }

        return null;
    }

    /**
     * Normalizes a clockwise or counter-clockwise rotation angle into Piwigo's native
     * counter-clockwise (CCW) rotation code matching pwg_image::get_rotation_angle_from_code():
     *   - code 0 => 0°   (upright; 0° CW / 0° CCW)
     *   - code 1 => 90°  CCW (270° CW / +90° FFprobe Display Matrix)
     *   - code 2 => 180° CCW (180° CW / +-180° FFprobe Display Matrix)
     *   - code 3 => 270° CCW (90° CW  / -90° FFprobe Display Matrix)
     */
    public static function normalizeRotationToPiwigoCcw(float $angle, bool $isClockwise): int
    {
        if (!is_finite($angle)) {
            return 0;
        }

        $deg = (int) round($angle);
        $normalized = (($deg % 360) + 360) % 360;
        $ccwDegrees = $isClockwise ? (360 - $normalized) % 360 : $normalized;

        if (!class_exists(\pwg_image::class) && defined('PHPWG_ROOT_PATH') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
            include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
        }
        if (class_exists(\pwg_image::class)) {
            /** @var mixed $code */
            $code = \pwg_image::get_rotation_code_from_angle($ccwDegrees);
            return (is_int($code) && $code >= 0 && $code <= 3) ? $code : 0;
        }

        return match ($ccwDegrees) {
            90 => 1,
            180 => 2,
            270 => 3,
            default => 0,
        };
    }

    public static function rotationCwToPiwigoCode(int|float $cwDegrees): int
    {
        return self::normalizeRotationToPiwigoCcw((float) $cwDegrees, true);
    }

    public static function rotationCcwToPiwigoCode(int|float $ccwDegrees): int
    {
        return self::normalizeRotationToPiwigoCcw((float) $ccwDegrees, false);
    }

    /**
     * Converts a Piwigo DB CCW rotation code (0..3) into a CSS clockwise degree angle (0, 90, 180, 270).
     */
    public static function piwigoCodeToCssCw(int $code): int
    {
        if ($code < 0 || $code > 3) {
            return 0;
        }

        if (!class_exists(\pwg_image::class) && defined('PHPWG_ROOT_PATH') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
            include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
        }

        if (class_exists(\pwg_image::class)) {
            /** @var mixed $rawCcw */
            $rawCcw = \pwg_image::get_rotation_angle_from_code($code);
            $ccw = is_numeric($rawCcw) ? (int) $rawCcw : 0;
        } else {
            $ccw = match ($code) {
                1 => 90,
                2 => 180,
                3 => 270,
                default => 0,
            };
        }

        return (360 - ((($ccw % 360) + 360) % 360)) % 360;
    }

    /**
     * Parses and normalizes video creation timestamps consistently to UTC 'Y-m-d H:i:s'.
     * Rejects zero/sentinel dates ('0000:00:00', QuickTime '1904-01-01', Unix epoch 0)
     * and invalid strings without PHP 8 TypeError or server-timezone drift.
     */
    public static function parseSafeDate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim($raw);
        if ($s === '' || preg_match('/^0000[:-]00[:-]00/', $s) === 1) {
            return null;
        }

        // Strip leading 'UTC ' prefix emitted by MediaInfo Recorded_Date / Encoded_Date
        $stripped = preg_replace('/^UTC\s+/i', '', $s);
        $s = is_string($stripped) ? $stripped : $s;

        // Normalize EXIF date prefix 'YYYY:MM:DD' -> 'YYYY-MM-DD'
        $normalized = preg_replace('/^(\d{4}):(\d{2}):(\d{2})\b/', '$1-$2-$3', $s);
        $s = is_string($normalized) ? $normalized : $s;

        // Pure Unix epoch integer string (9-10 digits)
        if (preg_match('/^\d{9,10}$/', $s) === 1) {
            $ts = (int) $s;
            if ($ts <= 0) {
                return null;
            }
            $formatted = gmdate('Y-m-d H:i:s', $ts);
            $year = (int) substr($formatted, 0, 4);
            return ($year >= 1970 && $year <= 2100) ? $formatted : null;
        }

        // Require an explicit YYYY-MM-DD calendar date so ambiguous strings like "2020" or "now" are rejected
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:\s*(?:Z|UTC|GMT|[+-]\d{2}:?\d{2}))?)?$/i', $s, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        if (isset($m[4], $m[5]) && $m[4] !== '' && $m[5] !== '') {
            $hour = (int) $m[4];
            $min = (int) $m[5];
            $sec = (isset($m[6]) && $m[6] !== '') ? (int) $m[6] : 0;
            if ($hour > 23 || $min > 59 || $sec > 60) {
                return null;
            }
        }

        try {
            $utc = new DateTimeZone('UTC');
            $dt = new DateTimeImmutable($s, $utc);
            $dtUtc = $dt->setTimezone($utc);
            $utcYear = (int) $dtUtc->format('Y');
            if ($dtUtc->getTimestamp() <= 0 || $utcYear < 1970 || $utcYear > 2100) {
                return null;
            }
            return $dtUtc->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Strips null, false, empty/whitespace-only strings, and empty arrays while
     * preserving valid numeric zero values (0, 0.0, '0', '0.0').
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function filterEmptyPreserveZero(array $data): array
    {
        return array_filter(
            $data,
            static function (mixed $v): bool {
                if ($v === null || $v === false) {
                    return false;
                }
                if (is_string($v)) {
                    return trim($v) !== '';
                }
                if (is_array($v)) {
                    return $v !== [];
                }
                return true;
            }
        );
    }

    /**
     * Strict ISO 6709 GPS parser validating coordinate bounds and stripping CRS suffixes.
     * Preserves 0.0 coordinates at the Equator and Prime Meridian.
     *
     * @return ?array{lat: float, lon: float, alt: ?string}
     */
    public static function parseIso6709(string $gps): ?array
    {
        if (preg_match('/^([+-]\d{1,2}(?:\.\d+)?)([+-]\d{1,3}(?:\.\d+)?)([+-]\d+(?:\.\d+)?)?(?:CRS[^\/]*)?\/?$/', trim($gps), $m) !== 1) {
            return null;
        }
        $lat = (float) $m[1];
        $lon = (float) $m[2];
        if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
            return null;
        }
        if ($lat == 0.0) {
            $lat = 0.0;
        }
        if ($lon == 0.0) {
            $lon = 0.0;
        }
        $alt = null;
        if (isset($m[3]) && $m[3] !== '') {
            $altVal = (float) $m[3];
            if ($altVal == 0.0) {
                $altVal = 0.0;
            }
            $alt = $altVal . ' m';
        }
        return ['lat' => $lat, 'lon' => $lon, 'alt' => $alt];
    }

    /**
     * Returns the altitude (e.g. '29.201 m') of an ISO 6709 location, or ''.
     */
    public static function iso6709Altitude(string $gps): string
    {
        $parsed = self::parseIso6709($gps);
        return ($parsed !== null && $parsed['alt'] !== null) ? $parsed['alt'] : '';
    }

    /**
     * Returns 'HDR10 (PQ)' or 'HLG' from a transfer characteristic given by name or by
     * ITU-T H.273 code (16 = SMPTE ST 2084, 18 = ARIB STD-B67), 'Dolby Vision' if flagged, or ''.
     */
    public static function hdrLabel(string $transfer, bool $dolbyVision = false): string
    {
        $norm = strtolower(trim($transfer));
        $hdr = [];
        if ($norm === '16' || str_contains($norm, '2084') || $norm === 'pq') {
            $hdr[] = 'HDR10 (PQ)';
        } elseif ($norm === '18' || str_contains($norm, 'b67') || $norm === 'hlg') {
            $hdr[] = 'HLG';
        }
        if ($dolbyVision) {
            $hdr[] = 'Dolby Vision';
        }
        return implode(' + ', $hdr);
    }

    /**
     * Summarizes tracks from their languages: '2 (eng, fra)', or '1' if no language is known.
     *
     * @param array<int|string, mixed> $languages
     */
    public static function trackSummary(array $languages): string
    {
        $known = [];
        foreach ($languages as $language) {
            if (!is_scalar($language) || is_bool($language)) {
                continue;
            }
            $langStr = trim((string) $language);
            if ($langStr !== '' && strtolower($langStr) !== 'und' && !in_array($langStr, $known, true)) {
                $known[] = $langStr;
            }
        }
        return count($languages) . ($known !== [] ? ' (' . implode(', ', $known) . ')' : '');
    }

    /**
     * Formats a non-negative numeric magnitude across base-1000 unit labels with
     * promotion rounding (e.g. 999950 -> '1 MB').
     *
     * @param list<string> $units
     */
    public static function formatScaledUnit(float $value, array $units, int $precision = 1): string
    {
        $safeVal = is_finite($value) ? max($value, 0.0) : 0.0;
        if ($units === []) {
            return (string) round($safeVal, $precision);
        }

        $maxIdx = count($units) - 1;
        $pow = $safeVal >= 1.0 ? (int) floor(log($safeVal, 1000.0)) : 0;
        $pow = max(0, min($pow, $maxIdx));
        $scaled = $safeVal / (1000 ** $pow);

        if (round($scaled, $precision) >= 1000.0 && $pow < $maxIdx) {
            $scaled /= 1000.0;
            $pow++;
        }

        return round($scaled, $precision) . ' ' . $units[$pow];
    }

    /**
     * Formats a byte count into B, KB, MB, GB, or TB.
     */
    public static function formatBytes(int|float|string $bytes, int $precision = 1): string
    {
        return self::formatScaledUnit((float) $bytes, ['B', 'KB', 'MB', 'GB', 'TB'], $precision);
    }

    /**
     * Formats a bitrate in bits/sec into bit/s, Kbit/s, Mbit/s, or Gbit/s.
     */
    public static function formatBitRate(int|float|string $bps, int $precision = 1): string
    {
        return self::formatScaledUnit((float) $bps, ['bit/s', 'Kbit/s', 'Mbit/s', 'Gbit/s'], $precision);
    }

    /**
     * Formats a video duration in seconds as "hh:mm:ss.sss".
     */
    public static function formatDuration(int|float|string $seconds): string
    {
        $floatSec = (float) $seconds;
        if (!is_finite($floatSec) || $floatSec <= 0.0) {
            return '00:00:00.000';
        }

        $totalMs = max(0, (int) round($floatSec * 1000.0));
        $ms = $totalMs % 1000;
        $totalSec = intdiv($totalMs, 1000);
        $s = $totalSec % 60;
        $m = intdiv($totalSec, 60) % 60;
        $h = intdiv($totalSec, 3600);

        return sprintf('%02d:%02d:%02d.%03d', $h, $m, $s, $ms);
    }

    /**
     * Sanitizes untrusted text metadata by trimming, optionally stripping HTML tags,
     * and enforcing UTF-8 character length bounds.
     */
    public static function sanitizeText(string $value, int $maxChars = 0, bool $allowHtml = false): string
    {
        $clean = trim($value);
        if (!$allowHtml) {
            $clean = strip_tags($clean);
        }
        $clean = trim($clean);
        if ($maxChars > 0) {
            $clean = function_exists('mb_substr')
                ? mb_substr($clean, 0, $maxChars, 'UTF-8')
                : substr($clean, 0, $maxChars);
        }
        return $clean;
    }
}
