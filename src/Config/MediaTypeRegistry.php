<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Config;

/**
 * Single canonical registry for supported video extensions, MIME types,
 * SQL_VIDEOS predicate generation, alternate source/subtitle extensions,
 * and mimetype icon filenames (eliminates DUP-006).
 */
final class MediaTypeRegistry
{
    /** @var list<string> */
    public const SUPPORTED_EXTENSIONS = [
        'ogg',
        'ogv',
        'mp4',
        'm4v',
        'webm',
        'webmv',
        'strm',
    ];

    /** @var list<string> */
    private const EXTRA_SOURCE_EXTENSIONS = [
        'ogg',
        'ogv',
        'mp4',
        'm4v',
        'webm',
        'webmv',
    ];

    /** @var list<string> */
    private const SUBTITLE_EXTENSIONS = [
        'vtt',
        'srt',
    ];

    /** @var array<string, string> */
    private const EXTENSION_MIME_MAP = [
        'ogg'   => 'video/ogg',
        'ogv'   => 'video/ogg',
        'mp4'   => 'video/mp4',
        'm4v'   => 'video/mp4',
        'webm'  => 'video/webm',
        'webmv' => 'video/webm',
        'strm'  => 'application/x-mpegURL',
    ];

    /**
     * Canonical list of supported lowercase video extensions.
     *
     * @return list<string>
     */
    public static function supportedExtensions(): array
    {
        return self::SUPPORTED_EXTENSIONS;
    }

    /**
     * Supported video extensions in both lowercase and uppercase for Piwigo's $conf['file_ext'].
     *
     * @return list<string>
     */
    public static function allCaseExtensions(): array
    {
        return array_values(array_merge(
            self::SUPPORTED_EXTENSIONS,
            array_map('strtoupper', self::SUPPORTED_EXTENSIONS)
        ));
    }

    /**
     * Case-insensitively checks whether an extension (without leading dot) is supported by VideoJS.
     */
    public static function isSupportedExtension(string $ext): bool
    {
        $normalized = strtolower(trim($ext));
        return isset(self::EXTENSION_MIME_MAP[$normalized]);
    }

    /**
     * Returns the canonical MIME type for a supported extension, or null if unsupported.
     */
    public static function mimeTypeForExtension(string $ext): ?string
    {
        $normalized = strtolower(trim($ext));
        return self::EXTENSION_MIME_MAP[$normalized] ?? null;
    }

    /**
     * Returns the canonical SQL WHERE predicate matching all supported video extensions (SQL_VIDEOS).
     */
    public static function sqlVideosClause(string $column = 'file'): string
    {
        $safeColumn = preg_match('/^[a-zA-Z0-9_]+$/', $column) === 1 ? $column : 'file';
        $parts = [];
        foreach (self::SUPPORTED_EXTENSIONS as $ext) {
            $parts[] = "LOWER(`{$safeColumn}`) LIKE '%.{$ext}'";
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Extensions valid as alternative video streams inside pwg_representative/ (excludes .strm pointers).
     *
     * @return list<string>
     */
    public static function extraSourceExtensions(): array
    {
        return self::EXTRA_SOURCE_EXTENSIONS;
    }

    /**
     * Supported subtitle file extensions inside pwg_representative/.
     *
     * @return list<string>
     */
    public static function subtitleExtensions(): array
    {
        return self::SUBTITLE_EXTENSIONS;
    }

    /**
     * Returns the canonical mimetype icon PNG filename (e.g. 'mp4.png') for a supported extension, or null.
     */
    public static function mimetypeIconFilename(string $ext): ?string
    {
        $normalized = strtolower(trim($ext));
        if (!isset(self::EXTENSION_MIME_MAP[$normalized])) {
            return null;
        }
        return $normalized . '.png';
    }

    /**
     * Deterministic source playback priority rank (lower is preferred: HLS/STRM -> MP4 -> WebM -> Ogg).
     */
    public static function mimePriorityRank(string $mimeType): int
    {
        return match ($mimeType) {
            'application/x-mpegURL' => 0,
            'video/mp4'             => 1,
            'video/webm'            => 2,
            'video/ogg'             => 3,
            default                 => 4,
        };
    }
}
