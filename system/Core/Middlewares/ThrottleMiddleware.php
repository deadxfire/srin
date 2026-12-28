<?php

namespace Core\Middlewares;

use Core\Middleware;
use Core\Request;

/**
 * Enforces isolated per-IP rate limiting (HTTP 429).
 * Usage: ->middleware('throttle') or ->middleware('throttle:10,60')
 */
class ThrottleMiddleware extends Middleware
{
    protected int $maxAttempts;
    protected int $decaySeconds;

    public function __construct(int|string $maxAttempts = 60, int|string $decaySeconds = 60)
    {
        $this->maxAttempts = max(1, (int) $maxAttempts);
        $this->decaySeconds = max(1, (int) $decaySeconds);
    }

    public function handle(): mixed
    {
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $key = 'mw_throttle:' . $realMethod . ':' . Request::uri();
        $this->rateLimit($key, $this->maxAttempts, $this->decaySeconds);
        return $this->allow();
    }
}
