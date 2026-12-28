<?php

namespace Core\Middlewares;

use Core\Middleware;

/**
 * Enforces CSRF token verification on all real state-changing HTTP requests.
 * Usage: ->middleware('csrf')
 */
class CsrfMiddleware extends Middleware
{
    public function handle(): mixed
    {
        $this->requireCsrf();
        return $this->allow();
    }
}
