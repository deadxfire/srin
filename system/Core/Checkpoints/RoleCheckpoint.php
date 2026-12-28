<?php

namespace Core\Checkpoints;

use Core\Checkpoint;

/**
 * Enforces active authentication and server-side RBAC role authorization.
 * Fails closed with 403 when no role argument is provided.
 * Usage: ->checkpoint('role:admin') or ->checkpoint('role:admin,editor')
 */
class RoleCheckpoint extends Checkpoint
{
    /** @var array<int, string> */
    protected array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = array_values(array_filter(array_map('trim', $roles), fn($r) => $r !== ''));
    }

    public function enter(): mixed
    {
        if (empty($this->roles)) {
            return $this->deny('Forbidden: no role policy configured.', 403);
        }

        $this->requireRole($this->roles);
        return $this->allow();
    }
}
