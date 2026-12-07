<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Config;

use PiwigoVideoJs\Security\MetadataCodec;

/**
 * Strictly typed, validated synchronization options DTO.
 * Undoes Piwigo's global addslashes() on POST inputs prior to strict numeric/regex/enum validation.
 */
final class SyncOptions
{
    /** @var list<string> */
    public const ALLOWED_OUTPUTS = ['jpg', 'png'];
    public const DEFAULT_THUMBSIZE = '120x68';
    public const MAX_POSTER_SECONDS = 86400.0;
    public const MIN_THUMB_SECONDS = 1;
    public const MAX_THUMB_SECONDS = 600;

    public function __construct(
        public readonly bool $metadata = true,
        public readonly bool $representative = true,
        public readonly bool $poster = true,
        public readonly float $postersec = 4.0,
        public readonly string $output = 'jpg',
        public readonly bool $posteroverlay = false,
        public readonly bool $posteroverwrite = false,
        public readonly bool $thumb = false,
        public readonly int $thumbsec = 5,
        public readonly string $thumbsize = self::DEFAULT_THUMBSIZE,
        public readonly int $thumbWidth = 120,
        public readonly int $thumbHeight = 68,
        public readonly bool $thumboverwrite = false,
        public readonly bool $simulate = true,
        public readonly int $catId = 0,
        public readonly bool $subcatsIncluded = true,
    ) {}

    /**
     * Returns canonical default sync options array suitable for conf_update_param('vjs_sync', ..., true).
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return (new self())->toPersistedArray();
    }

    /**
     * Hydrates validated options from persisted $conf['vjs_sync'] (array, JSON, or legacy serialized string).
     */
    public static function fromConfig(mixed $stored, bool $forceNoSimulate = false): self
    {
        $raw = MetadataCodec::decode($stored);
        return self::fromRawMap($raw, $forceNoSimulate);
    }

    /**
     * Parses and strictly validates HTTP POST parameters from admin_sync, admin_batchmanager, or admin_photo.
     *
     * @param array<string, mixed> $post            $_POST superglobal (slashed by Piwigo common.inc.php)
     * @param self                 $base            Existing persisted defaults
     * @param string               $prefix          '' for admin_sync, 'vjs_' for batchmanager/admin_photo
     * @param bool                 $forceNoSimulate True for batchmanager/admin_photo direct execution
     * @return array{options: self, warnings: list<string>}
     */
    public static function fromPost(array $post, self $base, string $prefix = '', bool $forceNoSimulate = false): array
    {
        $warnings = [];
        $readScalar = static function (string $key) use ($post, $prefix): ?string {
            $fullKey = $prefix . $key;
            if (!isset($post[$fullKey]) || !is_scalar($post[$fullKey])) {
                return null;
            }
            // Undo Piwigo include/common.inc.php recursive addslashes()
            return trim(stripslashes((string) $post[$fullKey]));
        };

        // 1. postersec: strictly non-negative finite float (0 is valid)
        $posterSecRaw = $readScalar('postersec');
        $postersec = $base->postersec;
        if ($posterSecRaw !== null) {
            if (preg_match('/^\d+(?:\.\d{1,3})?$/', $posterSecRaw)) {
                $val = (float) $posterSecRaw;
                if (is_finite($val) && $val >= 0.0 && $val <= self::MAX_POSTER_SECONDS) {
                    $postersec = $val;
                } else {
                    $warnings[] = 'Invalid poster second out of range [0, 86400]; using default.';
                    $postersec = 4.0;
                }
            } else {
                $warnings[] = 'Invalid poster second format; using default.';
                $postersec = 4.0;
            }
        }

        // 2. output: strict allowlist enum ('jpg' | 'png')
        $outputRaw = $readScalar('output');
        $output = in_array(strtolower($base->output), self::ALLOWED_OUTPUTS, true)
            ? strtolower($base->output)
            : 'jpg';
        if ($outputRaw !== null) {
            $outputLc = strtolower($outputRaw);
            if (in_array($outputLc, self::ALLOWED_OUTPUTS, true)) {
                $output = $outputLc;
            } else {
                $warnings[] = 'Invalid poster output format; using default jpg.';
                $output = 'jpg';
            }
        }

        // 3. thumbsec: strict positive integer [1..600]
        $thumbSecRaw = $readScalar('thumbsec');
        $thumbsec = $base->thumbsec;
        if ($thumbSecRaw !== null) {
            if (preg_match('/^\d+$/', $thumbSecRaw)) {
                $thumbsec = max(self::MIN_THUMB_SECONDS, min(self::MAX_THUMB_SECONDS, (int) $thumbSecRaw));
            } else {
                $warnings[] = 'Invalid thumbnail interval; clamped to default 5s.';
                $thumbsec = 5;
            }
        }

        // 4. thumbsize: strict WxH regex [32..1920]x[32..1080]
        $thumbSizeRaw = $readScalar('thumbsize') ?? $base->thumbsize;
        [$thumbsize, $thumbWidth, $thumbHeight, $sizeValid] = self::parseThumbSize($thumbSizeRaw);
        if (!$sizeValid) {
            $warnings[] = function_exists('l10n') ? \l10n('SYNC_THUMBSIZE_ERROR') : 'SYNC_THUMBSIZE_ERROR';
        }

        // 5. cat_id: strictly non-negative int
        $catIdRaw = $readScalar('cat_id');
        $catId = $base->catId;
        if ($catIdRaw !== null && $catIdRaw !== '') {
            if (preg_match('/^\d+$/', $catIdRaw)) {
                $catId = (int) $catIdRaw;
            } else {
                $warnings[] = 'Invalid album identifier; using default.';
                $catId = 0;
            }
        }

        $options = new self(
            metadata: isset($post[$prefix . 'metadata']),
            representative: isset($post[$prefix . 'representative']),
            poster: isset($post[$prefix . 'poster']),
            postersec: $postersec,
            output: $output,
            posteroverlay: isset($post[$prefix . 'posteroverlay']),
            posteroverwrite: isset($post[$prefix . 'posteroverwrite']),
            thumb: isset($post[$prefix . 'thumb']),
            thumbsec: $thumbsec,
            thumbsize: $thumbsize,
            thumbWidth: $thumbWidth,
            thumbHeight: $thumbHeight,
            thumboverwrite: isset($post[$prefix . 'thumboverwrite']),
            simulate: $forceNoSimulate ? false : isset($post[$prefix . 'simulate']),
            catId: $catId,
            subcatsIncluded: $prefix === '' ? isset($post['subcats_included']) : false,
        );

        return ['options' => $options, 'warnings' => $warnings];
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: bool}
     */
    private static function parseThumbSize(string $raw): array
    {
        if (preg_match('/^([1-9]\d{1,3})x([1-9]\d{1,3})$/i', trim($raw), $m)) {
            $w = (int) $m[1];
            $h = (int) $m[2];
            if ($w >= 32 && $w <= 1920 && $h >= 32 && $h <= 1080) {
                return [sprintf('%dx%d', $w, $h), $w, $h, true];
            }
        }
        return [self::DEFAULT_THUMBSIZE, 120, 68, false];
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
            return $default;
        }
        return (bool) $value;
    }

    /**
     * @param array<int|string, mixed> $raw
     */
    private static function fromRawMap(array $raw, bool $forceNoSimulate): self
    {
        $postersec = 4.0;
        if (isset($raw['postersec']) && is_numeric($raw['postersec'])) {
            $candidate = (float) $raw['postersec'];
            if (is_finite($candidate)) {
                $postersec = max(0.0, min(self::MAX_POSTER_SECONDS, $candidate));
            }
        }

        $outputRaw = isset($raw['output']) && is_string($raw['output']) ? strtolower(trim($raw['output'])) : 'jpg';
        $output = in_array($outputRaw, self::ALLOWED_OUTPUTS, true) ? $outputRaw : 'jpg';

        $thumbsec = 5;
        if (isset($raw['thumbsec']) && is_numeric($raw['thumbsec'])) {
            $thumbsec = max(self::MIN_THUMB_SECONDS, min(self::MAX_THUMB_SECONDS, (int) $raw['thumbsec']));
        }

        [$thumbsize, $w, $h] = self::parseThumbSize(
            isset($raw['thumbsize']) && is_string($raw['thumbsize']) ? $raw['thumbsize'] : self::DEFAULT_THUMBSIZE
        );

        $catId = (isset($raw['cat_id']) && is_numeric($raw['cat_id'])) ? max(0, (int) $raw['cat_id']) : 0;

        return new self(
            metadata: self::toBool($raw['metadata'] ?? null, true),
            representative: self::toBool($raw['representative'] ?? null, true),
            poster: self::toBool($raw['poster'] ?? null, true),
            postersec: $postersec,
            output: $output,
            posteroverlay: self::toBool($raw['posteroverlay'] ?? null, false),
            posteroverwrite: self::toBool($raw['posteroverwrite'] ?? null, false),
            thumb: self::toBool($raw['thumb'] ?? null, false),
            thumbsec: $thumbsec,
            thumbsize: $thumbsize,
            thumbWidth: $w,
            thumbHeight: $h,
            thumboverwrite: self::toBool($raw['thumboverwrite'] ?? null, false),
            simulate: $forceNoSimulate ? false : self::toBool($raw['simulate'] ?? null, true),
            catId: $catId,
            subcatsIncluded: self::toBool($raw['subcats_included'] ?? null, true),
        );
    }

    /**
     * Returns an array safe to pass directly (unserialized) to conf_update_param('vjs_sync', $arr, true).
     * Never stores executable binary paths in the database and always persists simulate=true.
     *
     * @return array<string, mixed>
     */
    public function toPersistedArray(): array
    {
        return [
            'metadata'         => $this->metadata,
            'representative'   => $this->representative,
            'poster'           => $this->poster,
            'postersec'        => $this->postersec,
            'output'           => $this->output,
            'posteroverlay'    => $this->posteroverlay,
            'posteroverwrite'  => $this->posteroverwrite,
            'thumb'            => $this->thumb,
            'thumbsec'         => $this->thumbsec,
            'thumbsize'        => $this->thumbsize,
            'thumboverwrite'   => $this->thumboverwrite,
            'simulate'         => true,
            'cat_id'           => $this->catId,
            'subcats_included' => $this->subcatsIncluded,
        ];
    }

    /**
     * Returns a runtime options array preserving the live simulate flag for immediate sync execution.
     *
     * @return array<string, mixed>
     */
    public function toRuntimeArray(): array
    {
        $arr = $this->toPersistedArray();
        $arr['simulate'] = $this->simulate;
        return $arr;
    }
}
