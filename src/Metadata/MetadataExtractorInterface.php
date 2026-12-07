<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

/**
 * Contract implemented by FfprobeExtractor, ExiftoolExtractor, MediainfoExtractor,
 * and CompositeMetadataExtractor.
 */
interface MetadataExtractorInterface
{
    public function getName(): string;

    public function isAvailable(): bool;

    /**
     * Extracts normalized metadata from a verified local video file.
     * Must never call die(), mutate global state, or return uncast SimpleXMLElement objects.
     *
     * @throws \RuntimeException on unrecoverable tool/parse failure for this extractor
     */
    public function extract(string $localVideoPath): VideoMetadata;
}
