<?php

namespace Core\Middlewares;

use Core\Middleware;

/**
 * Requires Content-Type: application/json on state-changing API requests (HTTP 415).
 * Usage: ->middleware('json')
 */
class JsonOnlyMiddleware extends Middleware
{
    public function handle(): mixed
    {
        $this->requireJson();
        return $this->allow();
    }
}
