<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

use RuntimeException;

/**
 * Deterministic multi-tool metadata extractor orchestrating available extractors
 * in priority order (default: ffprobe -> exiftool -> mediainfo).
 *
 * Merges results via VideoMetadata::mergeMissing() so lower-priority tools only
 * fill gaps without clobbering richer upstream fields, and isolates per-extractor
 * RuntimeException failures so valid metadata from earlier tools is never discarded.
 */
final class CompositeMetadataExtractor implements MetadataExtractorInterface
{
    /** @var list<MetadataExtractorInterface> */
    private readonly array $extractors;

    /**
     * @param list<MetadataExtractorInterface> $extractors Ordered by priority (e.g. [ffprobe, exiftool, mediainfo])
     */
    public function __construct(array $extractors = [])
    {
        $this->extractors = array_values($extractors);
    }

    /**
     * Builds the canonical deterministic extractor pipeline (ffprobe -> exiftool -> mediainfo)
     * from a discovered tool binary map (such as ProcessRunner::discoverTools()['binaries']).
     *
     * @param array<string, mixed> $binaries
     */
    public static function fromBinaries(array $binaries, int $timeoutSeconds = 30): self
    {
        return new self([
            new FfprobeExtractor(
                isset($binaries['ffprobe']) && is_string($binaries['ffprobe']) ? $binaries['ffprobe'] : null,
                $timeoutSeconds
            ),
            new ExiftoolExtractor(
                isset($binaries['exiftool']) && is_string($binaries['exiftool']) ? $binaries['exiftool'] : null,
                $timeoutSeconds
            ),
            new MediainfoExtractor(
                isset($binaries['mediainfo']) && is_string($binaries['mediainfo']) ? $binaries['mediainfo'] : null,
                $timeoutSeconds
            ),
        ]);
    }

    public function getName(): string
    {
        return 'composite';
    }

    /**
     * @return list<MetadataExtractorInterface>
     */
    public function getExtractors(): array
    {
        return $this->extractors;
    }

    public function isAvailable(): bool
    {
        foreach ($this->extractors as $extractor) {
            if ($extractor->isAvailable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs all available extractors in priority order, merging only missing fields and
     * isolating per-tool RuntimeException failures. Never throws; returns complete diagnostics.
     *
     * @return array{
     *     metadata: VideoMetadata,
     *     warnings: list<string>,
     *     errors: list<string>,
     *     usedTools: list<string>
     * }
     */
    public function extractWithDiagnostics(string $localVideoPath): array
    {
        $merged = new VideoMetadata();
        $warnings = [];
        $errors = [];
        $usedTools = [];

        foreach ($this->extractors as $extractor) {
            if (!$extractor->isAvailable()) {
                continue;
            }

            try {
                if ($extractor instanceof MediainfoExtractor) {
                    $miRes = $extractor->extractWithWarnings($localVideoPath);
                    $partial = $miRes['metadata'];
                    foreach ($miRes['warnings'] as $w) {
                        $warnings[] = $w;
                    }
                } else {
                    $partial = $extractor->extract($localVideoPath);
                }

                $merged = $merged->mergeMissing($partial);
                $usedTools[] = $extractor->getName();
            } catch (RuntimeException $e) {
                // Isolate per-tool failure: never wipe valid data already extracted by earlier tools
                $errors[] = $extractor->getName() . ': ' . $e->getMessage();
            }
        }

        if (!$merged->isEmpty() && $errors !== []) {
            foreach ($errors as $err) {
                $warnings[] = 'Partial metadata extractor warning — ' . $err;
            }
        }

        return [
            'metadata' => $merged,
            'warnings' => $warnings,
            'errors' => $errors,
            'usedTools' => $usedTools,
        ];
    }

    /**
     * Extracts merged metadata from available extractors in priority order.
     * Throws RuntimeException ONLY if every attempted extractor failed and no metadata was extracted.
     *
     * @throws RuntimeException when all attempted extractors fail and produce no metadata
     */
    public function extract(string $localVideoPath): VideoMetadata
    {
        $diag = $this->extractWithDiagnostics($localVideoPath);
        if ($diag['metadata']->isEmpty() && $diag['errors'] !== []) {
            throw new RuntimeException(implode(' | ', $diag['errors']));
        }
        return $diag['metadata'];
    }
}
