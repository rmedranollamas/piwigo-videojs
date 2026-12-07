<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use PiwigoVideoJs\Metadata\VideoMetadata;

/**
 * Immutable per-video synchronization result DTO capturing terminal state,
 * recorded state transitions, diagnostics, metadata, and created artifact counts.
 */
final class VideoSyncResult
{
    /**
     * @param list<VideoSyncState> $transitions
     * @param list<string>         $errors
     * @param list<string>         $warnings
     * @param list<string>         $infos
     * @param array<string, mixed> $syncInfos
     * @param list<string>         $thumbs
     */
    public function __construct(
        public readonly int $imageId,
        public readonly VideoSyncState $state,
        public readonly array $transitions = [],
        public readonly array $errors = [],
        public readonly array $warnings = [],
        public readonly array $infos = [],
        public readonly array $syncInfos = [],
        public readonly ?VideoMetadata $metadata = null,
        public readonly ?string $posterPath = null,
        public readonly ?string $representativeExt = null,
        public readonly array $thumbs = [],
        public readonly bool $posterCreated = false,
        public readonly int $thumbsCreated = 0,
        public readonly bool $metadataUpdated = false,
    ) {}

    public function succeeded(): bool
    {
        return $this->state === VideoSyncState::Synced || $this->state === VideoSyncState::Simulated;
    }

    public function isFailed(): bool
    {
        return $this->state === VideoSyncState::Failed;
    }

    public function isSimulated(): bool
    {
        return $this->state === VideoSyncState::Simulated;
    }
}
