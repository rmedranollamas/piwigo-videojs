<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

/**
 * Sanitizes administrator-supplied custom CSS for safe inclusion strictly inside <style>...</style>.
 * Eliminates style/HTML breakout XSS (SEC-WEB-003), dangerous at-rules, legacy script expressions,
 * and CSS comment/backslash obfuscation bypasses.
 */
final class VjsCssSanitizer
{
    private const MAX_CSS_BYTES = 16_384;

    private const MAX_PASSES = 5;

    /**
     * Sanitizes raw CSS text and enforces a strict 16 KiB byte limit.
     */
    public static function sanitize(string $css): string
    {
        if ($css === '') {
            return '';
        }

        // 1. Strip NUL and C0/DEL control bytes (preserve tab, LF, CR)
        $css = self::stripControlBytes($css);

        // 2. Convergent sanitization loop to neutralize layered comment/escape/tag obfuscation
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $prev = $css;

            // Strip closed CSS comments, unclosed trailing comments, and orphan terminators
            $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
            $css = (string) preg_replace('#/\*.*$#s', '', $css);
            $css = str_replace('*/', '', $css);

            // Decode CSS backslash escapes so obfuscated keywords (e.g. \65 xpression, e\xpression) are exposed
            $css = self::decodeBackslashEscapes($css);
            $css = self::stripControlBytes($css);

            // Strip <script> blocks (closed or unclosed), all HTML tags, and any remaining angle brackets
            $css = (string) preg_replace('#<script\b[^>]*>.*?(?:</script\s*>|$)#is', '', $css);
            $css = (string) preg_replace('#<[^>]*>#s', '', $css);
            $css = str_replace(['<', '>'], '', $css);

            // Strip dangerous at-rules, legacy IE/Mozilla script bindings, and script/data URLs
            $css = (string) preg_replace([
                '/@import\b[^;\r\n}]*;?/i',
                '/@charset\b[^;\r\n}]*;?/i',
                '/expression\s*\(/i',
                '/-moz-binding\s*:[^;\r\n}]*;?/i',
                '/behavior\s*:[^;\r\n}]*;?/i',
                '/url\s*\(\s*[\'"]?\s*(?:javascript|vbscript|data)\s*:[^)]*\)?/i',
                '/(?:javascript|vbscript)\s*:/i',
            ], '', $css);

            if ($css === $prev) {
                break;
            }
        }

        $css = trim($css);

        if (strlen($css) > self::MAX_CSS_BYTES) {
            $css = function_exists('mb_strcut')
                ? mb_strcut($css, 0, self::MAX_CSS_BYTES, 'UTF-8')
                : substr($css, 0, self::MAX_CSS_BYTES);
            $css = trim($css);
        }

        return $css;
    }

    private static function stripControlBytes(string $css): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css);
    }

    private static function decodeBackslashEscapes(string $css): string
    {
        if (!str_contains($css, '\\')) {
            return $css;
        }

        // Decode CSS hex escapes (\XX to \XXXXXX with optional single trailing whitespace)
        $css = (string) preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})[\t \r\n]?/',
            static function (array $m): string {
                $cp = (int) hexdec($m[1]);
                if ($cp >= 0x20 && $cp <= 0x7E) {
                    return chr($cp);
                }
                return '';
            },
            $css
        );

        // Decode single-character CSS backslash escapes (e.g. e\xpression -> expression)
        $css = (string) preg_replace('/\\\\([^\r\n])/', '$1', $css);

        // Remove any remaining stray backslashes
        return str_replace('\\', '', $css);
    }
}
