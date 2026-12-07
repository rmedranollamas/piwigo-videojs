<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Security;

/**
 * Immutable execution result returned by ProcessRunner.
 */
final class ProcessResult
{
    public function __construct(
        public readonly string $tool,
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly bool $timedOut,
        public readonly float $durationMs,
        public readonly ?string $error = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->error === null && !$this->timedOut && $this->exitCode === 0;
    }
}
