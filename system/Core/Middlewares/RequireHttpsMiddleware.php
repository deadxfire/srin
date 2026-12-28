<?php

namespace Core\Middlewares;

use Core\Middleware;

/**
 * Requires HTTPS transport (forwarded proto trusted only from APP_TRUSTED_PROXIES).
 * Usage: ->middleware('https')
 */
class RequireHttpsMiddleware extends Middleware
{
    public function handle(): mixed
    {
        $this->requireHttps();
        return $this->allow();
    }
}
