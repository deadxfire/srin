<?php

namespace Core;

class Route
{
    protected string $method;
    protected string $path;
    protected mixed $handler;
    protected ?string $name = null;

    /**
     * Checkpoints assigned to this route.
     * @var array<string|object>
     */
    protected array $checkpoints = [];

    /**
     * Allowed roles assigned to this route (server-side RBAC).
     * @var array<int, string>
     */
    protected array $roles = [];

    /**
     * Whether this route is explicitly marked public (anonymous access allowed).
     */
    protected bool $isPublic = false;

    public function __construct(string $method, string $path, mixed $handler)
    {
        $this->method = strtoupper($method);
        $this->path = '/' . trim($path, '/');
        $this->handler = $handler;
    }

    /**
     * Explicitly mark this route as publicly accessible without authentication.
     * Note: If the route also has checkpoints or roles (e.g. inherited from a group),
     * those restrictions remain enforced.
     */
    public function public(bool $public = true): self
    {
        $this->isPublic = $public;
        return $this;
    }

    /**
     * Determine whether this route was explicitly marked public.
     */
    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    /**
     * Require one or more roles on this route (server-side authorization).
     * Example: getlink('/panel', 'Panel@index')->role(['admin', 'editor']);
     */
    public function role(string|array $roles): self
    {
        $list = is_array($roles) ? $roles : func_get_args();
        foreach ($list as $role) {
            if (is_string($role) && trim($role) !== '') {
                $this->roles[] = strtolower(trim($role));
            }
        }
        $this->roles = array_values(array_unique($this->roles));
        return $this;
    }

    /**
     * Alias for role().
     */
    public function allow(string|array $roles): self
    {
        return $this->role($roles);
    }

    /**
     * Get required roles attached to this route.
     *
     * @return array<int, string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    /**
     * Check whether this route declares an explicit access policy
     * (either marked public, protected by at least one checkpoint, or gated by role).
     */
    public function hasAccessPolicy(): bool
    {
        return $this->isPublic || !empty($this->checkpoints) || !empty($this->roles);
    }

    /**
     * Attach one or more checkpoints (gates) to this route.
     * Example: getlink('/admin', 'Admin@index')->checkpoint('auth');
     * Example: getlink('/reports', 'Report@index')->checkpoint(['auth', 'admin']);
     */
    public function checkpoint(string|array|object $checkpoints): self
    {
        $list = is_array($checkpoints) ? $checkpoints : func_get_args();
        foreach ($list as $cp) {
            $this->checkpoints[] = $cp;
        }
        return $this;
    }

    /**
     * Attach one or more secure middlewares to this route.
     * Alias of checkpoint() so deny-by-default and access policy enforcement remain unified.
     * Example: getlink('/api/items', 'ItemController@store')->middleware(['auth', 'csrf', 'throttle:30,60']);
     */
    public function middleware(string|array|object $middleware): self
    {
        $list = is_array($middleware) ? $middleware : func_get_args();
        return $this->checkpoint($list);
    }

    /**
     * Get checkpoints attached to this route.
     */
    public function getCheckpoints(): array
    {
        return $this->checkpoints;
    }

    /**
     * Assign a unique name to this route.
     * Example: getlink('/about', 'HomeController@about')->name('about');
     */
    public function name(string $name): self
    {
        $this->name = $name;
        Router::addNamedRoute($name, $this);
        return $this;
    }

    /**
     * Get the HTTP method.
     */
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * Get the URL path.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Get the action handler.
     */
    public function getHandler(): mixed
    {
        return $this->handler;
    }

    /**
     * Get the route name.
     */
    public function getName(): ?string
    {
        return $this->name;
    }
}

