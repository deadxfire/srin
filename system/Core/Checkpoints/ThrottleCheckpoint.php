<?php

namespace Core\Checkpoints;

use Core\Checkpoint;
use Core\Request;

/**
 * Enforces isolated per-IP rate limiting (HTTP 429).
 * Uses real $_SERVER['REQUEST_METHOD'] so spoofed _method overrides cannot split buckets.
 * Usage: ->checkpoint('throttle') or ->checkpoint('throttle:10,60')
 */
class ThrottleCheckpoint extends Checkpoint
{
    protected int $maxAttempts;
    protected int $decaySeconds;

    public function __construct(int|string $maxAttempts = 60, int|string $decaySeconds = 60)
    {
        $this->maxAttempts = max(1, (int) $maxAttempts);
        $this->decaySeconds = max(1, (int) $decaySeconds);
    }

    public function enter(): mixed
    {
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $key = 'cp_throttle:' . $realMethod . ':' . Request::uri();
        $this->rateLimit($key, $this->maxAttempts, $this->decaySeconds);
        return $this->allow();
    }
}
