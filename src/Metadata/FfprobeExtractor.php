<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

use PiwigoVideoJs\Security\ProcessRunner;
use RuntimeException;

/**
 * Primary video metadata extractor backed by FFprobe JSON output.
 * Preserves full side_data_list scanning (Display Matrix CCW + Dolby Vision),
 * attached_pic cover-art skipping, zero-denominator rational guards, and UTC date normalization.
 */
final class FfprobeExtractor implements MetadataExtractorInterface
{
    public function __construct(
        private readonly ?string $binaryPath = null,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function getName(): string
    {
        return 'ffprobe';
    }

    public function getBinaryPath(): ?string
    {
        return $this->binaryPath;
    }

    public function isAvailable(): bool
    {
        if ($this->binaryPath === null || trim($this->binaryPath) === '') {
            return false;
        }
        if (!ProcessRunner::isProcOpenAvailable()) {
            return false;
        }
        return is_file($this->binaryPath) && (DIRECTORY_SEPARATOR === '\\' || is_executable($this->binaryPath));
    }

    public function extract(string $localVideoPath): VideoMetadata
    {
        if ($this->binaryPath === null || trim($this->binaryPath) === '') {
            throw new RuntimeException('ffprobe binary is not configured');
        }

        $res = ProcessRunner::probeWithFfprobe($this->binaryPath, $localVideoPath, $this->timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            throw new RuntimeException('ffprobe error reading file: ' . basename($localVideoPath) . $detail);
        }

        return self::parseJson($res->stdout, basename($localVideoPath));
    }

    /**
     * Pure, directly unit-testable FFprobe JSON parser returning a canonical VideoMetadata object.
     *
     * @throws RuntimeException on empty, malformed, or error-bearing FFprobe JSON
     */
    public static function parseJson(string $json, string $filenameLabel = ''): VideoMetadata
    {
        $parsed = self::parseInternal($json, $filenameLabel);
        if ($parsed['errors'] !== []) {
            throw new RuntimeException(implode('; ', $parsed['errors']));
        }
        return $parsed['metadata'];
    }

    /**
     * Pure FFprobe JSON parser returning the legacy `['exif', 'warnings', 'errors']` array structure.
     *
     * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
     */
    public static function parseRawToArray(string $json, string $filenameLabel = ''): array
    {
        $parsed = self::parseInternal($json, $filenameLabel);
        return [
            'exif' => $parsed['errors'] !== [] ? [] : $parsed['metadata']->toLegacyExifArray(),
            'warnings' => $parsed['warnings'],
            'errors' => $parsed['errors'],
        ];
    }

    /**
     * Probes a local video file via ProcessRunner and returns the legacy `['exif', 'warnings', 'errors']` structure.
     *
     * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
     */
    public static function probeFileToArray(string $ffprobeBin, string $localVideoPath, int $timeoutSeconds = 30): array
    {
        $res = ProcessRunner::probeWithFfprobe($ffprobeBin, $localVideoPath, $timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            return [
                'exif' => [],
                'warnings' => [],
                'errors' => ['ffprobe error reading file: ' . basename($localVideoPath) . $detail],
            ];
        }

        return self::parseRawToArray($res->stdout, basename($localVideoPath));
    }

    /**
     * @return array{metadata: VideoMetadata, warnings: list<string>, errors: list<string>}
     */
    private static function parseInternal(string $json, string $filenameLabel = ''): array
    {
        $warnings = [];
        $errors = [];

        $labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
        if (trim($json) === '') {
            $errors[] = 'ffprobe returned empty JSON' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        $output = json_decode($json, true);
        if (!is_array($output)) {
            $errors[] = 'ffprobe error decoding JSON' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        if (isset($output['error']) && is_array($output['error']) && isset($output['error']['string']) && is_scalar($output['error']['string'])) {
            $errors[] = 'ffprobe error reading output json: ' . (string) $output['error']['string'];
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        if (!isset($output['format']) && !isset($output['streams'])) {
            $errors[] = 'ffprobe returned neither format nor streams' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        /** @var array<string, mixed> $general */
        $general = (isset($output['format']) && is_array($output['format'])) ? $output['format'] : [];
        /** @var array<string, mixed> $video */
        $video = [];
        /** @var array<string, mixed> $audio */
        $audio = [];

        // Find FIRST primary video (skipping embedded attached_pic cover art) and FIRST audio stream
        if (isset($output['streams']) && is_array($output['streams'])) {
            foreach ($output['streams'] as $stream) {
                if (!is_array($stream)) {
                    continue;
                }
                $codecType = isset($stream['codec_type']) && is_scalar($stream['codec_type'])
                    ? (string) $stream['codec_type']
                    : '';
                $isAttachedPic = isset($stream['disposition']) && is_array($stream['disposition'])
                    && !empty($stream['disposition']['attached_pic']);
                if ($codecType === 'video' && !$isAttachedPic && $video === []) {
                    $video = $stream;
                } elseif ($codecType === 'audio' && $audio === []) {
                    $audio = $stream;
                }
            }
        }

        $tagsLc = (isset($general['tags']) && is_array($general['tags']))
            ? array_change_key_case($general['tags'], CASE_LOWER)
            : [];
        $videoTagsLc = (isset($video['tags']) && is_array($video['tags']))
            ? array_change_key_case($video['tags'], CASE_LOWER)
            : [];

        $filesizeKb = null;
        $width = null;
        $height = null;
        $rotationCodeCcw = null;
        $durationSeconds = null;
        $dateCreationUtc = null;
        $latitude = null;
        $longitude = null;
        $author = null;
        $title = null;
        $comment = null;
        $tags = [];
        /** @var array<string, string> $extended */
        $extended = [];

        if (isset($general['size']) && is_numeric($general['size'])) {
            $sizeBytes = (float) $general['size'];
            $filesizeKb = max(0, (int) round($sizeBytes / 1024.0));
            $extended['FileSize'] = MetadataFormatter::formatBytes($sizeBytes);
        }
        if (isset($video['width']) && is_numeric($video['width'])) {
            $width = (int) $video['width'];
        }
        if (isset($video['height']) && is_numeric($video['height'])) {
            $height = (int) $video['height'];
        }

        // Unify rotation across tags.rotate (CW) and side_data_list Display Matrix (CCW) into Piwigo CCW code (0..3)
        $hasExplicitZeroRotation = false;
        if (isset($videoTagsLc['rotate']) && is_numeric($videoTagsLc['rotate'])) {
            $rotVal = (float) $videoTagsLc['rotate'];
            if ((int) round($rotVal) !== 0) {
                $rotationCodeCcw = MetadataFormatter::normalizeRotationToPiwigoCcw($rotVal, true);
            } else {
                $hasExplicitZeroRotation = true;
            }
        }
        if ($rotationCodeCcw === null && isset($video['side_data_list']) && is_array($video['side_data_list'])) {
            foreach ($video['side_data_list'] as $sideData) {
                if (is_array($sideData) && isset($sideData['rotation']) && is_numeric($sideData['rotation'])) {
                    $rotVal = (float) $sideData['rotation'];
                    if ((int) round($rotVal) !== 0) {
                        // FFmpeg Display Matrix rotation is already CCW
                        $rotationCodeCcw = MetadataFormatter::normalizeRotationToPiwigoCcw($rotVal, false);
                        break;
                    }
                    $hasExplicitZeroRotation = true;
                }
            }
        }
        if ($rotationCodeCcw === null && $hasExplicitZeroRotation) {
            $rotationCodeCcw = 0;
        }

        // Creation date (case-insensitive format tags, falling back to video stream creation_time)
        $dateCandidates = [
            $tagsLc['com.apple.quicktime.creationdate'] ?? null,
            $tagsLc['creation_time'] ?? null,
            $videoTagsLc['creation_time'] ?? null,
        ];
        foreach ($dateCandidates as $rawDate) {
            if (is_scalar($rawDate) && !is_bool($rawDate)) {
                $parsedDate = MetadataFormatter::parseSafeDate((string) $rawDate);
                if ($parsedDate !== null) {
                    $dateCreationUtc = $parsedDate;
                    break;
                }
            }
        }

        // ISO-6709 GPS (supports QuickTime tags, preserves 0.0, rejects human place names)
        $gps = MetadataFormatter::firstText($tagsLc, ['location', 'location-eng', 'com.apple.quicktime.location.iso6709']);
        if ($gps !== '') {
            $parsedGps = MetadataFormatter::parseIso6709($gps);
            if ($parsedGps !== null) {
                $latitude = $parsedGps['lat'];
                $longitude = $parsedGps['lon'];
                if ($parsedGps['alt'] !== null) {
                    $extended['GPSAltitude'] = $parsedGps['alt'];
                }
            }
        }

        // Author, name, comment, and tags
        if (($authorVal = MetadataFormatter::firstText($tagsLc, ['author', 'artist', 'com.apple.quicktime.author'])) !== '') {
            $author = $authorVal;
        }
        if (($titleVal = MetadataFormatter::firstText($tagsLc, ['title'])) !== '') {
            $title = $titleVal;
        }
        if (($commentVal = MetadataFormatter::firstText($tagsLc, ['description', 'comment', 'synopsis'])) !== '') {
            $comment = $commentVal;
        }
        $rawKeywords = MetadataFormatter::firstText($tagsLc, ['keywords', 'category']);
        if ($rawKeywords !== '') {
            $tags = MetadataFormatter::splitKeywords($rawKeywords);
        }

        // Duration and overall bitrate
        if (isset($general['duration']) && is_numeric($general['duration'])) {
            $durSec = (float) $general['duration'];
            if ($durSec > 0.0 && is_finite($durSec)) {
                $durationSeconds = round($durSec, 3);
            }
        }
        if (isset($general['bit_rate']) && is_numeric($general['bit_rate'])) {
            $extended['AvgBitrate'] = MetadataFormatter::formatBitRate((float) $general['bit_rate']);
        }

        // Video stream details
        if (isset($video['bit_rate']) && is_scalar($video['bit_rate']) && !is_bool($video['bit_rate'])) {
            $val = trim((string) $video['bit_rate']);
            if ($val !== '') {
                $extended['VideoBitrate'] = $val;
            }
        }

        // Frame rate: avg_frame_rate -> r_frame_rate -> nb_frames / duration (guarded against 0/0 and N/0)
        foreach (['avg_frame_rate', 'r_frame_rate'] as $rateField) {
            if (
                !isset($extended['VideoFrameRate'])
                && isset($video[$rateField])
                && (is_string($video[$rateField]) || is_int($video[$rateField]) || is_float($video[$rateField]))
            ) {
                $rate = MetadataFormatter::parseRational($video[$rateField]);
                if ($rate !== null && $rate > 0.0 && $rate <= 1000.0) {
                    $extended['VideoFrameRate'] = round($rate, 2) . ' fps';
                }
            }
        }
        if (
            !isset($extended['VideoFrameRate'])
            && isset($general['duration'], $video['nb_frames'])
            && is_numeric($general['duration']) && (float) $general['duration'] > 0.0
            && is_numeric($video['nb_frames']) && (int) $video['nb_frames'] > 0
        ) {
            $rate = ((int) $video['nb_frames']) / (float) $general['duration'];
            if (is_finite($rate) && $rate > 0.0 && $rate <= 1000.0) {
                $extended['VideoFrameRate'] = round($rate, 2) . ' fps';
            }
        }

        $videoCodecTag = (isset($video['codec_tag_string']) && is_scalar($video['codec_tag_string']))
            ? trim((string) $video['codec_tag_string'])
            : '';
        $videoCodecName = (isset($video['codec_name']) && is_scalar($video['codec_name']))
            ? trim((string) $video['codec_name'])
            : '';
        if ($videoCodecTag !== '' && $videoCodecTag !== '[0][0][0][0]') {
            $extended['VideoCodecID'] = $videoCodecTag;
        } elseif ($videoCodecName !== '' && strtolower($videoCodecName) !== 'unknown') {
            $extended['VideoCodecID'] = $videoCodecName;
        }
        if (isset($video['codec_long_name']) && is_scalar($video['codec_long_name']) && !is_bool($video['codec_long_name'])) {
            $val = trim((string) $video['codec_long_name']);
            if ($val !== '') {
                $extended['VideoCodecInfo'] = $val;
            }
        }

        // Audio stream details
        $audioCodecTag = (isset($audio['codec_tag_string']) && is_scalar($audio['codec_tag_string']))
            ? trim((string) $audio['codec_tag_string'])
            : '';
        $audioCodecName = (isset($audio['codec_name']) && is_scalar($audio['codec_name']))
            ? trim((string) $audio['codec_name'])
            : '';
        if ($audioCodecTag !== '' && $audioCodecTag !== '[0][0][0][0]') {
            $extended['AudioCodecID'] = $audioCodecTag;
        } elseif ($audioCodecName !== '' && strtolower($audioCodecName) !== 'unknown') {
            $extended['AudioCodecID'] = $audioCodecName;
        }
        if (isset($audio['codec_long_name']) && is_scalar($audio['codec_long_name']) && !is_bool($audio['codec_long_name'])) {
            $val = trim((string) $audio['codec_long_name']);
            if ($val !== '') {
                $extended['AudioCodecInfo'] = $val;
            }
        }
        if (isset($audio['channels']) && is_scalar($audio['channels']) && !is_bool($audio['channels'])) {
            $val = trim((string) $audio['channels']);
            if ($val !== '') {
                $extended['AudioChannels'] = $val;
            }
        }
        if (isset($audio['sample_rate']) && is_numeric($audio['sample_rate'])) {
            $extended['AudioSampleRate'] = round(((float) $audio['sample_rate']) / 1000.0, 2) . ' kHz';
        }

        // Display tags (case-insensitive for MKV/WebM/OGV uppercase tags)
        foreach (['title' => 'Title', 'genre' => 'Genre', 'artist' => 'Artist', 'description' => 'Description', 'copyright' => 'Copyright'] as $srcKey => $dstKey) {
            if (($val = MetadataFormatter::firstText($tagsLc, [$srcKey])) !== '') {
                $extended[$dstKey] = $val;
            }
        }

        // Display & sample aspect ratio (guarded against 0:0 / N:0 / 0/0 / N/0 / N/A)
        if (isset($video['display_aspect_ratio']) && is_scalar($video['display_aspect_ratio']) && !is_bool($video['display_aspect_ratio'])) {
            $darStr = trim((string) $video['display_aspect_ratio']);
            if ($darStr !== '') {
                $darRatio = MetadataFormatter::parseRational(str_replace(':', '/', $darStr));
                if ($darRatio !== null && $darRatio > 0.0) {
                    $extended['AspectRatio'] = $darStr;
                }
            }
        }
        if (isset($video['sample_aspect_ratio']) && is_scalar($video['sample_aspect_ratio']) && !is_bool($video['sample_aspect_ratio'])) {
            $sarStr = trim((string) $video['sample_aspect_ratio']);
            if ($sarStr !== '') {
                MetadataFormatter::parseRational(str_replace(':', '/', $sarStr));
            }
        }

        // Profile & level (H.264/VP9 divide by 10, HEVC divides by 30)
        if (isset($video['profile']) && is_scalar($video['profile']) && !is_bool($video['profile'])) {
            $profileStr = trim((string) $video['profile']);
            if ($profileStr !== '' && strtolower($profileStr) !== 'unknown') {
                $extended['VideoProfile'] = $profileStr;
                if (isset($video['level']) && is_numeric($video['level']) && (int) $video['level'] > 0) {
                    $codecLc = strtolower($videoCodecName);
                    $divisor = ($codecLc === 'hevc') ? 30 : (($codecLc === 'h264' || $codecLc === 'vp9') ? 10 : 1);
                    $extended['VideoProfile'] .= ' @ L' . round((int) $video['level'] / $divisor, 1);
                }
            }
        }

        // Pixel format, chroma subsampling, bit depth
        if (isset($video['pix_fmt']) && is_string($video['pix_fmt']) && trim($video['pix_fmt']) !== '') {
            $pixFmt = trim($video['pix_fmt']);
            $extended['PixelFormat'] = $pixFmt;
            if (preg_match('/^(?:yuvj?|yuva)(4(?:20|22|44))/', $pixFmt, $matches) === 1) {
                $extended['ChromaSubsampling'] = implode(':', str_split($matches[1]));
            } elseif (preg_match('/^(?:nv12|nv21|p010)/i', $pixFmt) === 1) {
                $extended['ChromaSubsampling'] = '4:2:0';
            } elseif (preg_match('/^(?:yuyv422|uyvy422)/i', $pixFmt) === 1) {
                $extended['ChromaSubsampling'] = '4:2:2';
            }
        }
        if (isset($video['bits_per_raw_sample']) && is_numeric($video['bits_per_raw_sample']) && (int) $video['bits_per_raw_sample'] > 0) {
            $extended['VideoBitDepth'] = (string) (int) $video['bits_per_raw_sample'];
        } elseif (isset($extended['PixelFormat']) && preg_match('/(?:p|p0)(10|12|16)(?:le|be)?$/i', $extended['PixelFormat'], $depthMatch) === 1) {
            $extended['VideoBitDepth'] = $depthMatch[1];
        }

        // Scan type
        if (isset($video['field_order']) && is_string($video['field_order'])) {
            $fieldOrder = strtolower(trim($video['field_order']));
            if ($fieldOrder !== '' && $fieldOrder !== 'unknown') {
                $extended['ScanType'] = ($fieldOrder === 'progressive') ? 'Progressive' : 'Interlaced';
            }
        }

        // Color metadata & HDR (including full side_data_list DOVI scan)
        foreach ([
            'color_primaries' => 'ColorPrimaries',
            'color_transfer' => 'TransferCharacteristics',
            'color_space' => 'MatrixCoefficients',
        ] as $srcKey => $dstKey) {
            if (isset($video[$srcKey]) && is_scalar($video[$srcKey]) && !is_bool($video[$srcKey])) {
                $colorVal = trim((string) $video[$srcKey]);
                if ($colorVal !== '' && !in_array(strtolower($colorVal), ['unknown', 'reserved', 'unspecified'], true)) {
                    $extended[$dstKey] = $colorVal;
                }
            }
        }

        $dolbyVision = false;
        if (isset($video['side_data_list']) && is_array($video['side_data_list'])) {
            foreach ($video['side_data_list'] as $sideData) {
                if (
                    is_array($sideData)
                    && isset($sideData['side_data_type'])
                    && is_string($sideData['side_data_type'])
                    && stripos($sideData['side_data_type'], 'DOVI') !== false
                ) {
                    $dolbyVision = true;
                }
            }
        }
        $transferRaw = isset($video['color_transfer']) && is_scalar($video['color_transfer'])
            ? (string) $video['color_transfer']
            : '';
        if (($hdr = MetadataFormatter::hdrLabel($transferRaw, $dolbyVision)) !== '') {
            $extended['HDR'] = $hdr;
        }

        // Audio/subtitle tracks and chapters
        $audioLanguages = [];
        $subtitleLanguages = [];
        if (isset($output['streams']) && is_array($output['streams'])) {
            foreach ($output['streams'] as $stream) {
                if (!is_array($stream)) {
                    continue;
                }
                $codecType = isset($stream['codec_type']) && is_scalar($stream['codec_type'])
                    ? (string) $stream['codec_type']
                    : '';
                $streamTagsLc = (isset($stream['tags']) && is_array($stream['tags']))
                    ? array_change_key_case($stream['tags'], CASE_LOWER)
                    : [];
                $language = (isset($streamTagsLc['language']) && is_scalar($streamTagsLc['language']))
                    ? (string) $streamTagsLc['language']
                    : '';
                if ($codecType === 'audio') {
                    $audioLanguages[] = $language;
                }
                if ($codecType === 'subtitle') {
                    $subtitleLanguages[] = $language;
                }
            }
        }
        if ($audioLanguages !== []) {
            $extended['AudioTracks'] = MetadataFormatter::trackSummary($audioLanguages);
        }
        if ($subtitleLanguages !== []) {
            $extended['SubtitleTracks'] = MetadataFormatter::trackSummary($subtitleLanguages);
        }
        if (isset($output['chapters']) && is_array($output['chapters']) && $output['chapters'] !== []) {
            $extended['Chapters'] = (string) count($output['chapters']);
        }

        // Camera & software
        if (($make = MetadataFormatter::firstText($tagsLc, ['com.apple.quicktime.make'])) !== '') {
            $extended['Make'] = $make;
        }
        if (($model = MetadataFormatter::firstText($tagsLc, ['com.apple.quicktime.model'])) !== '') {
            $extended['Model'] = $model;
        }
        if (($software = MetadataFormatter::firstText($tagsLc, ['com.apple.quicktime.software'])) !== '') {
            $extended['Software'] = $software;
        }

        return [
            'metadata' => new VideoMetadata(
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
            ),
            'warnings' => $warnings,
            'errors' => $errors,
        ];
    }
}
