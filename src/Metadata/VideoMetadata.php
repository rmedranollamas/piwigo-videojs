<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

/**
 * Canonical, immutable video metadata value object.
 * Guarantees 100% consistent schema, units, UTC dates, Piwigo CCW rotation codes (0..3),
 * and scalar-only fields across FFprobe, ExifTool, and MediaInfo.
 */
final class VideoMetadata
{
    /** @var list<string> */
    private const CANONICAL_LEGACY_KEYS = [
        'filesize',
        'width',
        'height',
        'rotation',
        'Duration',
        'DurationSeconds',
        'date_creation',
        'latitude',
        'longitude',
        'author',
        'name',
        'comment',
        'tags',
        'error',
        'warning',
    ];

    /**
     * @param list<string>          $tags
     * @param array<string, string> $extendedFields Strictly scalar string key-value pairs for public display
     */
    public function __construct(
        public readonly ?int $filesizeKb = null,
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly ?int $rotationCodeCcw = null,
        public readonly ?float $durationSeconds = null,
        public readonly ?string $dateCreationUtc = null,
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly ?string $author = null,
        public readonly ?string $title = null,
        public readonly ?string $comment = null,
        public readonly array $tags = [],
        public readonly array $extendedFields = [],
    ) {}

    /**
     * Fills ONLY null/empty fields from a lower-priority extractor without clobbering primary data.
     * Preserves valid 0 / 0.0 GPS coordinates and rotation=0, and prevents lower-priority tools from
     * overwriting richer upstream fields such as HDR, VideoCodecID, or Rotation.
     */
    public function mergeMissing(self $fallback): self
    {
        $mergedExtended = $this->extendedFields;
        foreach ($fallback->extendedFields as $key => $value) {
            if ((!isset($mergedExtended[$key]) || $mergedExtended[$key] === '') && $value !== '') {
                $mergedExtended[$key] = $value;
            }
        }

        $mergedTags = self::mergeTagLists($this->tags, $fallback->tags);

        return new self(
            filesizeKb: $this->filesizeKb ?? $fallback->filesizeKb,
            width: $this->width ?? $fallback->width,
            height: $this->height ?? $fallback->height,
            rotationCodeCcw: $this->rotationCodeCcw ?? $fallback->rotationCodeCcw,
            durationSeconds: $this->durationSeconds ?? $fallback->durationSeconds,
            dateCreationUtc: ($this->dateCreationUtc !== null && $this->dateCreationUtc !== '')
                ? $this->dateCreationUtc
                : $fallback->dateCreationUtc,
            latitude: $this->latitude ?? $fallback->latitude,
            longitude: $this->longitude ?? $fallback->longitude,
            author: ($this->author !== null && $this->author !== '') ? $this->author : $fallback->author,
            title: ($this->title !== null && $this->title !== '') ? $this->title : $fallback->title,
            comment: ($this->comment !== null && $this->comment !== '') ? $this->comment : $fallback->comment,
            tags: $mergedTags,
            extendedFields: $mergedExtended,
        );
    }

    public function isEmpty(): bool
    {
        return $this->filesizeKb === null
            && $this->width === null
            && $this->height === null
            && $this->rotationCodeCcw === null
            && $this->durationSeconds === null
            && ($this->dateCreationUtc === null || $this->dateCreationUtc === '')
            && $this->latitude === null
            && $this->longitude === null
            && ($this->author === null || $this->author === '')
            && ($this->title === null || $this->title === '')
            && ($this->comment === null || $this->comment === '')
            && $this->tags === []
            && $this->extendedFields === [];
    }

    /**
     * Produces strict-mode-safe Piwigo `images` table column values:
     * - integer `filesize` (KiB)
     * - positive integer `width` / `height`
     * - preserved `0` rotation (0..3) and `0.0` equator/prime-meridian GPS coordinates
     * - 255-char UTF-8 truncation on `author` and `name`, 65535-char cap on `comment`
     * - `strip_tags()` applied to text fields whenever `$allowHtml` is false
     *
     * @return array<string, int|float|string>
     */
    public function toPiwigoColumns(bool $allowHtml = false): array
    {
        $columns = [];

        if ($this->filesizeKb !== null) {
            $columns['filesize'] = max(0, $this->filesizeKb);
        }
        if ($this->width !== null && $this->width > 0) {
            $columns['width'] = $this->width;
        }
        if ($this->height !== null && $this->height > 0) {
            $columns['height'] = $this->height;
        }
        if ($this->latitude !== null && is_finite($this->latitude)) {
            $columns['latitude'] = $this->latitude == 0.0 ? 0.0 : $this->latitude;
        }
        if ($this->longitude !== null && is_finite($this->longitude)) {
            $columns['longitude'] = $this->longitude == 0.0 ? 0.0 : $this->longitude;
        }
        if ($this->dateCreationUtc !== null && trim($this->dateCreationUtc) !== '') {
            $columns['date_creation'] = trim($this->dateCreationUtc);
        }
        if ($this->rotationCodeCcw !== null && $this->rotationCodeCcw >= 0 && $this->rotationCodeCcw <= 3) {
            $columns['rotation'] = $this->rotationCodeCcw;
        }

        if ($this->author !== null) {
            $cleanAuthor = MetadataFormatter::sanitizeText($this->author, 255, $allowHtml);
            if ($cleanAuthor !== '') {
                $columns['author'] = $cleanAuthor;
            }
        }
        if ($this->title !== null) {
            $cleanTitle = MetadataFormatter::sanitizeText($this->title, 255, $allowHtml);
            if ($cleanTitle !== '') {
                $columns['name'] = $cleanTitle;
            }
        }
        if ($this->comment !== null) {
            $cleanComment = MetadataFormatter::sanitizeText($this->comment, 65535, $allowHtml);
            if ($cleanComment !== '') {
                $columns['comment'] = $cleanComment;
            }
        }

        return $columns;
    }

    /**
     * Converts this value object to the legacy associative `$exif` array format expected by
     * Phase 0/1 callers and procedural adapters.
     *
     * @return array<string, mixed>
     */
    public function toLegacyExifArray(): array
    {
        $exif = [];

        if ($this->filesizeKb !== null) {
            $exif['filesize'] = max(0, $this->filesizeKb);
        }
        if ($this->width !== null) {
            $exif['width'] = (string) $this->width;
        }
        if ($this->height !== null) {
            $exif['height'] = (string) $this->height;
        }
        if ($this->rotationCodeCcw !== null) {
            $exif['rotation'] = $this->rotationCodeCcw;
        }
        if ($this->dateCreationUtc !== null && $this->dateCreationUtc !== '') {
            $exif['date_creation'] = $this->dateCreationUtc;
        }
        if ($this->latitude !== null && is_finite($this->latitude)) {
            $exif['latitude'] = $this->latitude == 0.0 ? 0.0 : $this->latitude;
        }
        if ($this->longitude !== null && is_finite($this->longitude)) {
            $exif['longitude'] = $this->longitude == 0.0 ? 0.0 : $this->longitude;
        }
        if ($this->author !== null && $this->author !== '') {
            $exif['author'] = $this->author;
        }
        if ($this->title !== null && $this->title !== '') {
            $exif['name'] = $this->title;
        }
        if ($this->comment !== null && $this->comment !== '') {
            $exif['comment'] = $this->comment;
        }
        if ($this->tags !== []) {
            $exif['tags'] = implode(', ', $this->tags);
        }
        if ($this->durationSeconds !== null && is_finite($this->durationSeconds) && $this->durationSeconds > 0.0) {
            $rounded = round($this->durationSeconds, 3);
            $exif['Duration'] = MetadataFormatter::formatDuration($rounded);
            $exif['DurationSeconds'] = $rounded;
        }

        foreach ($this->extendedFields as $key => $value) {
            if ($value !== '' && !array_key_exists($key, $exif)) {
                $exif[$key] = $value;
            }
        }

        return MetadataFormatter::filterEmptyPreserveZero($exif);
    }

    /**
     * Hydrates a canonical VideoMetadata value object from a legacy `$exif` array
     * (such as one decoded from `image_videojs.metadata` or produced by legacy callers).
     *
     * @param array<string, mixed> $exif
     */
    public static function fromLegacyExifArray(array $exif): self
    {
        $filesizeKb = null;
        if (isset($exif['filesize']) && is_numeric($exif['filesize'])) {
            $filesizeKb = max(0, (int) round((float) $exif['filesize']));
        }

        $width = null;
        if (isset($exif['width']) && is_numeric($exif['width'])) {
            $w = (int) round((float) $exif['width']);
            if ($w > 0) {
                $width = $w;
            }
        }

        $height = null;
        if (isset($exif['height']) && is_numeric($exif['height'])) {
            $h = (int) round((float) $exif['height']);
            if ($h > 0) {
                $height = $h;
            }
        }

        $rotationCodeCcw = null;
        if (isset($exif['rotation']) && is_numeric($exif['rotation'])) {
            $rawRot = (int) round((float) $exif['rotation']);
            $rotationCodeCcw = ($rawRot >= 0 && $rawRot <= 3)
                ? $rawRot
                : MetadataFormatter::rotationCcwToPiwigoCode((float) $exif['rotation']);
        }

        $durationSeconds = null;
        if (isset($exif['DurationSeconds'])) {
            $durationSeconds = MetadataFormatter::extractDurationSeconds($exif['DurationSeconds']);
        }
        if ($durationSeconds === null && isset($exif['Duration'])) {
            $durationSeconds = MetadataFormatter::extractDurationSeconds($exif['Duration']);
        }

        $dateCreationUtc = null;
        if (isset($exif['date_creation']) && is_string($exif['date_creation'])) {
            $dateCreationUtc = MetadataFormatter::parseSafeDate($exif['date_creation']);
        }

        $latitude = null;
        if (isset($exif['latitude']) && is_numeric($exif['latitude'])) {
            $lat = (float) $exif['latitude'];
            if (is_finite($lat) && $lat >= -90.0 && $lat <= 90.0) {
                $latitude = $lat == 0.0 ? 0.0 : $lat;
            }
        }

        $longitude = null;
        if (isset($exif['longitude']) && is_numeric($exif['longitude'])) {
            $lon = (float) $exif['longitude'];
            if (is_finite($lon) && $lon >= -180.0 && $lon <= 180.0) {
                $longitude = $lon == 0.0 ? 0.0 : $lon;
            }
        }

        $author = self::extractTrimmedScalar($exif, 'author');
        $title = self::extractTrimmedScalar($exif, 'name');
        $comment = self::extractTrimmedScalar($exif, 'comment');

        $tags = [];
        if (isset($exif['tags'])) {
            if (is_array($exif['tags'])) {
                $collected = [];
                MetadataFormatter::collectScalarStrings($exif['tags'], $collected);
                $tags = MetadataFormatter::splitKeywords(implode(', ', $collected));
            } elseif (is_string($exif['tags'])) {
                $tags = MetadataFormatter::splitKeywords($exif['tags']);
            }
        }

        $hasBothDims = $width !== null && $height !== null;
        $extended = [];
        foreach ($exif as $key => $val) {
            if (in_array($key, self::CANONICAL_LEGACY_KEYS, true)) {
                continue;
            }
            if ($hasBothDims && ($key === 'Resolution' || $key === 'resolution')) {
                continue;
            }
            if (is_scalar($val) && !is_bool($val)) {
                $strVal = trim((string) $val);
                if ($strVal !== '') {
                    $extended[$key] = $strVal;
                }
            }
        }

        return new self(
            filesizeKb: $filesizeKb,
            width: $width,
            height: $height,
            rotationCodeCcw: $rotationCodeCcw,
            durationSeconds: $durationSeconds,
            dateCreationUtc: $dateCreationUtc,
            latitude: $latitude,
            longitude: $longitude,
            author: $author,
            title: $title,
            comment: $comment,
            tags: $tags,
            extendedFields: $extended,
        );
    }

    /**
     * Produces a clean, scalar-only payload for `image_videojs.metadata` JSON storage
     * with standardized key casing (`Resolution`, `Duration`, `DurationSeconds`).
     *
     * @return array<string, int|float|string>
     */
    public function toJsonPayload(bool $allowHtml = false): array
    {
        $payload = [];

        if ($this->filesizeKb !== null) {
            $payload['filesize'] = max(0, $this->filesizeKb);
        }
        if ($this->width !== null && $this->width > 0) {
            $payload['width'] = $this->width;
        }
        if ($this->height !== null && $this->height > 0) {
            $payload['height'] = $this->height;
        }
        if ($this->width !== null && $this->width > 0 && $this->height !== null && $this->height > 0) {
            $payload['Resolution'] = $this->width . 'x' . $this->height;
        }
        if ($this->rotationCodeCcw !== null && $this->rotationCodeCcw >= 0 && $this->rotationCodeCcw <= 3) {
            $payload['rotation'] = $this->rotationCodeCcw;
        }
        if ($this->durationSeconds !== null && is_finite($this->durationSeconds) && $this->durationSeconds > 0.0) {
            $rounded = round($this->durationSeconds, 3);
            $payload['DurationSeconds'] = $rounded;
            $payload['Duration'] = MetadataFormatter::formatDuration($rounded);
        }
        if ($this->dateCreationUtc !== null && trim($this->dateCreationUtc) !== '') {
            $payload['date_creation'] = trim($this->dateCreationUtc);
        }
        if ($this->latitude !== null && is_finite($this->latitude)) {
            $payload['latitude'] = $this->latitude == 0.0 ? 0.0 : $this->latitude;
        }
        if ($this->longitude !== null && is_finite($this->longitude)) {
            $payload['longitude'] = $this->longitude == 0.0 ? 0.0 : $this->longitude;
        }
        if ($this->author !== null) {
            $cleanAuthor = MetadataFormatter::sanitizeText($this->author, 255, $allowHtml);
            if ($cleanAuthor !== '') {
                $payload['author'] = $cleanAuthor;
            }
        }
        if ($this->title !== null) {
            $cleanTitle = MetadataFormatter::sanitizeText($this->title, 255, $allowHtml);
            if ($cleanTitle !== '') {
                $payload['name'] = $cleanTitle;
            }
        }
        if ($this->comment !== null) {
            $cleanComment = MetadataFormatter::sanitizeText($this->comment, 65535, $allowHtml);
            if ($cleanComment !== '') {
                $payload['comment'] = $cleanComment;
            }
        }
        if ($this->tags !== []) {
            $sanitizedTags = [];
            foreach ($this->tags as $tag) {
                $cleanTag = MetadataFormatter::sanitizeText($tag, 255, $allowHtml);
                if ($cleanTag !== '') {
                    $sanitizedTags[] = $cleanTag;
                }
            }
            if ($sanitizedTags !== []) {
                $payload['tags'] = implode(', ', $sanitizedTags);
            }
        }

        foreach ($this->extendedFields as $key => $value) {
            $keyLower = strtolower($key);
            if ($keyLower === 'error' || $keyLower === 'warning') {
                continue;
            }
            if ($keyLower === 'resolution' && isset($payload['Resolution'])) {
                continue;
            }
            if (array_key_exists($key, $payload)) {
                continue;
            }
            $cleanVal = MetadataFormatter::sanitizeText($value, 0, $allowHtml);
            if ($cleanVal !== '') {
                $payload[$key] = $cleanVal;
            }
        }

        ksort($payload);
        return $payload;
    }

    /**
     * @param array<string, mixed> $source
     */
    private static function extractTrimmedScalar(array $source, string $key): ?string
    {
        if (!isset($source[$key]) || !is_scalar($source[$key]) || is_bool($source[$key])) {
            return null;
        }
        $trimmed = trim((string) $source[$key]);
        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param list<string> $primary
     * @param list<string> $fallback
     * @return list<string>
     */
    private static function mergeTagLists(array $primary, array $fallback): array
    {
        $seen = [];
        $merged = [];
        $lowerFn = function_exists('mb_strtolower')
            ? static fn(string $s): string => mb_strtolower($s, 'UTF-8')
            : static fn(string $s): string => strtolower($s);

        foreach (array_merge($primary, $fallback) as $tag) {
            $trimmed = trim($tag);
            if ($trimmed === '') {
                continue;
            }
            $key = $lowerFn($trimmed);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $merged[] = $trimmed;
            }
        }

        return $merged;
    }
}
