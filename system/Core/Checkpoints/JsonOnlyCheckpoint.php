<?php

namespace Core\Checkpoints;

use Core\Checkpoint;

/**
 * Requires Content-Type: application/json on real state-changing API requests (HTTP 415).
 * Usage: ->checkpoint('json')
 */
class JsonOnlyCheckpoint extends Checkpoint
{
    public function enter(): mixed
    {
        $this->requireJson();
        return $this->allow();
    }
}
