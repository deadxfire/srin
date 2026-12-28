<?php

namespace Core\Middlewares;

use Core\Middleware;

/**
 * Enforces active authentication and server-side RBAC role authorization.
 * Usage: ->middleware('role:admin') or ->middleware('role:admin,editor')
 */
class RoleMiddleware extends Middleware
{
    /** @var array<int, string> */
    protected array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = array_values(array_filter(array_map('trim', $roles), fn($r) => $r !== ''));
    }

    public function handle(): mixed
    {
        if (empty($this->roles)) {
            // Fail closed when no role argument is provided
            return $this->deny('Forbidden: no role policy configured.', 403);
        }

        $this->requireRole($this->roles);
        return $this->allow();
    }
}
