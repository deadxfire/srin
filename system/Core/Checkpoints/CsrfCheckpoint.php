<?php

namespace Core\Checkpoints;

use Core\Checkpoint;

/**
 * Enforces CSRF token verification on all real state-changing HTTP requests.
 * Usage: ->checkpoint('csrf')
 */
class CsrfCheckpoint extends Checkpoint
{
    public function enter(): mixed
    {
        $this->requireCsrf();
        return $this->allow();
    }
}
