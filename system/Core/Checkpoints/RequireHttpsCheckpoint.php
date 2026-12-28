<?php

namespace Core\Checkpoints;

use Core\Checkpoint;

/**
 * Requires HTTPS transport (forwarded proto trusted only from APP_TRUSTED_PROXIES).
 * Usage: ->checkpoint('https')
 */
class RequireHttpsCheckpoint extends Checkpoint
{
    public function enter(): mixed
    {
        $this->requireHttps();
        return $this->allow();
    }
}
