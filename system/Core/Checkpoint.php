<?php

namespace Core;

use Exception;

/**
 * ============================================================================
 * Srin Engine - Unified Fail-Closed Checkpoint Security Gate
 * ============================================================================
 * Developed by Arindam Makar
 *
 * One single, clean, powerful request verification system for Srin Engine.
 * Works identically on:
 *   - Routes:  ->checkpoint('auth') / ->checkpoint(['auth', 'json', 'throttle:30,60'])
 *   - Groups:  grouplink(['prefix' => '/api', 'checkpoint' => ['https', 'auth']], ...)
 *   - Global:  Igniter::checkpoint('https') / Igniter::checkpoint(new MyCheckpoint())
 *
 * Security Contract:
 *   - Strict fail-closed: ONLY returning exact boolean `true` (or `$this->allow()`)
 *     from enter() allows passage. Returning false, null, void, or any other value
 *     halts execution immediately with HTTP 403 Forbidden.
 *   - Built-in security helpers enforce server-side auth, RBAC, CSRF, honeypot,
 *     rate limiting, HTTPS, real HTTP methods, AJAX, JSON content-type, and IP
 *     allowlists — checking real $_SERVER['REQUEST_METHOD'] to prevent _method spoofing.
 * ============================================================================
 */
abstract class Checkpoint
{
    /**
     * Built-in and custom registered checkpoint aliases.
     * @var array<string, string>
     */
    protected static array $registry = [
        'auth'     => \Checkpoint\AuthCheckpoint::class,
        'guest'    => \Checkpoint\GuestCheckpoint::class,
        'admin'    => \Checkpoint\AdminCheckpoint::class,
        'csrf'     => \Core\Checkpoints\CsrfCheckpoint::class,
        'throttle' => \Core\Checkpoints\ThrottleCheckpoint::class,
        'role'     => \Core\Checkpoints\RoleCheckpoint::class,
        'json'     => \Core\Checkpoints\JsonOnlyCheckpoint::class,
        'https'    => \Core\Checkpoints\RequireHttpsCheckpoint::class,
    ];

    /**
     * Register a custom checkpoint alias.
     * Example: Checkpoint::register('verified', \Checkpoint\VerifiedEmailCheckpoint::class);
     */
    public static function register(string $alias, string $className): void
    {
        self::$registry[strtolower(trim($alias))] = $className;
    }

    /**
     * Get all registered checkpoint aliases.
     */
    public static function getRegistry(): array
    {
        return self::$registry;
    }

    /**
     * Inspect the incoming request before the route handler executes.
     * Return strictly `true` (or `$this->allow()`) to permit passage.
     */
    abstract public function enter(): mixed;

    /**
     * Optional post-controller filter executed after the route handler finishes.
     * Receives the controller's returned output and can modify or enrich it.
     */
    public function leave(mixed $result): mixed
    {
        return $result;
    }

    /**
     * Execute this checkpoint around a global Igniter::checkpoint() pipeline step.
     */
    final public function runGlobal(string $uri, callable $next): mixed
    {
        $status = $this->enter();
        if ($status !== true) {
            Response::renderError(403, 'Forbidden');
            return false;
        }

        $result = $next();
        return $this->leave($result);
    }

    // ========================================================================
    // Expressive Fail-Closed Security Helpers
    // ========================================================================

    /**
     * Explicitly allow the request to proceed.
     */
    protected function allow(): bool
    {
        return true;
    }

    /**
     * Deny the request with an HTTP status (JSON on API/AJAX, error page on browser).
     */
    protected function deny(string $message = 'Forbidden', int $status = 403): bool
    {
        if (function_exists('log_warning')) {
            log_warning('Checkpoint denied request', [
                'checkpoint' => static::class,
                'status'     => $status,
                'path'       => Request::uri(),
                'ip'         => Request::ip(),
                'reason'     => $message,
            ]);
        }

        Response::renderError($status, $message);
        return false;
    }

    /**
     * Require an active authenticated user.
     * Returns 401 JSON for API/AJAX requests or redirects browser guests to login.
     */
    protected function requireAuth(?string $redirectUrl = null): object
    {
        $user = Auth::user();
        if (!$user || !Auth::isActive($user)) {
            if ($user) {
                Auth::logout();
            }

            if (Response::expectsJson()) {
                Response::renderError(401, 'Authentication required.');
                exit;
            }

            if (function_exists('flash')) {
                flash('error', 'Please sign in to access this page.');
            }

            $target = $redirectUrl ?? (function_exists('config') ? (string) config('auth.login_url', '/login') : '/login');
            Response::redirect($target);
            exit;
        }

        return $user;
    }

    /**
     * Require an active authenticated user holding at least one of the specified roles.
     */
    protected function requireRole(string|array $roles, ?string $message = null): object
    {
        $user = $this->requireAuth();
        if (!Auth::hasRole($roles, $user)) {
            $this->deny($message ?? 'Forbidden: insufficient permissions.', 403);
            exit;
        }
        return $user;
    }

    /**
     * Require an active authenticated administrator.
     */
    protected function requireAdmin(): object
    {
        return $this->requireRole('admin', 'Forbidden: Administrator privileges required.');
    }

    /**
     * Enforce CSRF verification on real state-changing HTTP methods (ignores spoofed _method).
     */
    protected function requireCsrf(): void
    {
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($realMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            Security::enforceCsrf();
        }
    }

    /**
     * Enforce honeypot anti-bot verification on real state-changing HTTP methods.
     */
    protected function verifyHoneypot(string $field = '_srin_hp_check'): void
    {
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($realMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            Security::enforceHoneypot($field);
        }
    }

    /**
     * Enforce isolated per-IP rate limiting (HTTP 429).
     */
    protected function rateLimit(string $key, int $maxAttempts = 60, int $decaySeconds = 60): void
    {
        Security::enforceRateLimit($key, $maxAttempts, $decaySeconds);
    }

    /**
     * Enforce HTTPS transport (forwarded proto trusted only from APP_TRUSTED_PROXIES).
     */
    protected function requireHttps(): void
    {
        if (!Request::isSecure()) {
            $this->deny('HTTPS connection required.', 403);
            exit;
        }
    }

    /**
     * Restrict request to specific real HTTP method(s) (HTTP 405).
     */
    protected function requireMethod(string|array $methods): void
    {
        $allowed = array_map(fn($m) => strtoupper(trim((string) $m)), is_array($methods) ? $methods : [$methods]);
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($realMethod, $allowed, true)) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $allowed));
            }
            $this->deny('Method not allowed.', 405);
            exit;
        }
    }

    /**
     * Restrict request to AJAX (XMLHttpRequest) callers.
     */
    protected function requireAjax(): void
    {
        if (!Request::isAjax()) {
            $this->deny('AJAX request required.', 403);
            exit;
        }
    }

    /**
     * Require Content-Type: application/json on real state-changing HTTP methods (HTTP 415).
     */
    protected function requireJson(): void
    {
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($realMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }

        $contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '')));
        if (!str_contains($contentType, 'application/json')) {
            $this->deny('Content-Type must be application/json.', 415);
            exit;
        }
    }

    /**
     * Restrict access to an explicit allowlist of client IP addresses.
     */
    protected function allowIps(array $allowedIps): void
    {
        $clientIp = Request::ip();
        $normalized = array_map(fn($ip) => trim((string) $ip), $allowedIps);
        if (!in_array($clientIp, $normalized, true)) {
            $this->deny('Access denied from your IP address.', 403);
            exit;
        }
    }

    // ========================================================================
    // Resolution & Execution Pipeline
    // ========================================================================

    /**
     * Resolve a checkpoint instance by alias, parameterized alias
     * (e.g. "throttle:10,60", "role:admin,editor"), class name, or object instance.
     */
    public static function resolve(string|object $checkpoint): Checkpoint
    {
        if (is_object($checkpoint)) {
            if ($checkpoint instanceof Checkpoint) {
                return $checkpoint;
            }
            throw new Exception("Object of class [" . get_class($checkpoint) . "] must extend Core\\Checkpoint.");
        }

        $spec = trim($checkpoint);
        if ($spec === '') {
            throw new Exception("Empty checkpoint specification.");
        }

        $rawName = $spec;
        $params = [];
        if (str_contains($spec, ':')) {
            [$rawName, $rawArgs] = explode(':', $spec, 2);
            $rawName = trim($rawName);
            $rawArgs = trim($rawArgs);
            if ($rawArgs !== '') {
                $params = array_map('trim', explode(',', $rawArgs));
            }
        }

        $alias = strtolower($rawName);
        $className = self::$registry[$alias] ?? $rawName;

        if (!class_exists($className)) {
            // Only allow safe identifier names when probing Checkpoint\ namespace
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $rawName)) {
                $base = ucfirst($rawName);
                $candidates = [
                    "Checkpoint\\{$base}Checkpoint",
                    "Checkpoint\\{$base}",
                ];

                $resolved = null;
                foreach ($candidates as $candidate) {
                    if (class_exists($candidate)) {
                        $resolved = $candidate;
                        break;
                    }
                }

                if ($resolved !== null) {
                    $className = $resolved;
                } else {
                    throw new Exception("Checkpoint [{$checkpoint}] could not be resolved. Class [{$className}] not found.");
                }
            } else {
                throw new Exception("Checkpoint [{$checkpoint}] could not be resolved.");
            }
        }

        $instance = empty($params) ? new $className() : new $className(...$params);
        if (!($instance instanceof Checkpoint)) {
            throw new Exception("Class [{$className}] must extend Core\\Checkpoint.");
        }

        return $instance;
    }

    /**
     * Run a sequence of checkpoints around an action.
     * Strict fail-closed policy: ONLY boolean `true` allows passage.
     * Any other return value (false, null, string, int, etc.) halts execution with 403 Forbidden.
     */
    public static function run(array $checkpoints, callable $action): mixed
    {
        $instances = [];

        // 1. Execute enter() phase
        foreach ($checkpoints as $cp) {
            $instance = self::resolve($cp);
            $instances[] = $instance;

            $status = $instance->enter();

            // Strict deny-by-default: ONLY exact boolean true allows passage
            if ($status !== true) {
                Response::renderError(403, 'Forbidden');
                return null;
            }
        }

        // 2. Execute target action (controller method or closure)
        $result = $action();

        // 3. Execute leave() phase in reverse order (LIFO)
        for ($i = count($instances) - 1; $i >= 0; $i--) {
            $result = $instances[$i]->leave($result);
        }

        return $result;
    }
}
