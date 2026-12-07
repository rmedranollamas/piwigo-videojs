<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use LogicException;

/**
 * Explicit finite state machine states for atomic per-video synchronization.
 * Enforces deterministic, acyclic lifecycle transitions and prevents illegal skips
 * (such as bypassing Probing or Committing, or mutating terminal states).
 */
enum VideoSyncState: string
{
    case Unsynced = 'unsynced';
    case Probing = 'probing';
    case AdoptingPoster = 'adopting_poster';
    case ExtractingPoster = 'extracting_poster';
    case GeneratingThumbs = 'generating_thumbs';
    case Committing = 'committing';
    case Synced = 'synced';
    case Simulated = 'simulated';
    case Failed = 'failed';

    /**
     * Returns all states legally reachable in a single step from this state.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Unsynced => [
                self::Probing,
                self::Failed,
            ],
            self::Probing => [
                self::ExtractingPoster,
                self::AdoptingPoster,
                self::GeneratingThumbs,
                self::Committing,
                self::Simulated,
                self::Failed,
            ],
            self::ExtractingPoster => [
                self::AdoptingPoster,
                self::GeneratingThumbs,
                self::Committing,
                self::Failed,
            ],
            self::AdoptingPoster => [
                self::GeneratingThumbs,
                self::Committing,
                self::Failed,
            ],
            self::GeneratingThumbs => [
                self::Committing,
                self::Failed,
            ],
            self::Committing => [
                self::Synced,
                self::Failed,
            ],
            self::Synced,
            self::Simulated,
            self::Failed => [],
        };
    }

    /**
     * Returns true iff transitioning directly from this state to $next is permitted.
     */
    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * Validates and returns $next, or throws LogicException on any illegal transition.
     *
     * @throws LogicException
     */
    public function assertTransition(self $next): self
    {
        if (!$this->canTransitionTo($next)) {
            throw new LogicException(sprintf(
                'Illegal VideoSyncState transition: %s -> %s',
                $this->value,
                $next->value
            ));
        }

        return $next;
    }

    /**
     * Returns true for terminal lifecycle states (Synced, Simulated, Failed).
     */
    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
