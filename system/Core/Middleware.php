<?php

namespace Core;

/**
 * ============================================================================
 * Srin Engine - Secure Middleware Base Class
 * ============================================================================
 * Developed by Arindam Makar
 *
 * Clean, fail-closed middleware base class extending Core\Checkpoint so every
 * middleware works identically on routes (->middleware() / ->checkpoint()),
 * groups (grouplink(['middleware' => ...])), and global Igniter::middleware().
 *
 * Security Contract:
 *   - Fail-closed: ONLY returning strict boolean `true` from handle() allows
 *     the request to proceed. Returning false, null, void, or any other value
 *     halts execution with HTTP 403 Forbidden.
 *   - Built-in security helpers enforce server-side auth, RBAC, CSRF,
 *     rate limiting, HTTPS, HTTP methods, JSON content-type, IP allowlists,
 *     and honeypot verification using real (non-spoofed) request metadata.
 *
 * Example:
 *   class ApiKeyMiddleware extends \Core\Middleware
 *   {
 *       public function handle(): mixed
 *       {
 *           $this->rateLimit('api', 60, 60);
 *           $this->requireHttps();
 *           $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
 *           if (!hash_equals((string) env('API_KEY', ''), $key)) {
 *               return $this->deny('Invalid API key.', 401);
 *           }
 *           return $this->allow();
 *       }
 *   }
 */
abstract class Middleware extends Checkpoint
{
    /**
     * Evaluate the incoming request before the route handler runs.
     * Return strictly `true` (or `$this->allow()`) to permit passage.
     */
    abstract public function handle(): mixed;

    /**
     * Optional post-controller filter executed after the route handler finishes.
     */
    public function after(mixed $result): mixed
    {
        return $result;
    }

    /**
     * Checkpoint enter() bridge (delegates to handle()).
     */
    final public function enter(): mixed
    {
        return $this->handle();
    }

    /**
     * Checkpoint leave() bridge (delegates to after()).
     */
    final public function leave(mixed $result): mixed
    {
        return $this->after($result);
    }

    /**
     * Global Igniter::middleware() bridge.
     */
    final public function runGlobal(string $uri, callable $next): mixed
    {
        $status = $this->handle();
        if ($status !== true) {
            Response::renderError(403, 'Forbidden');
            return false;
        }

        $result = $next();
        return $this->after($result);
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
     * Deny the request with an HTTP error (JSON on API/AJAX, error page on browser).
     */
    protected function deny(string $message = 'Forbidden', int $status = 403): bool
    {
        if (function_exists('log_warning')) {
            log_warning('Middleware denied request', [
                'middleware' => static::class,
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
     * Require an active authenticated user holding at least one of the given roles.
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
     * Enforce CSRF verification on real state-changing HTTP methods.
     * Uses $_SERVER['REQUEST_METHOD'] so spoofed _method overrides cannot skip checks.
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
     * Enforce isolated rate limiting per client IP and action key (HTTP 429).
     */
    protected function rateLimit(string $key, int $maxAttempts = 60, int $decaySeconds = 60): void
    {
        Security::enforceRateLimit($key, $maxAttempts, $decaySeconds);
    }

    /**
     * Enforce HTTPS transport (only trusts forwarded proto from APP_TRUSTED_PROXIES).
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
     * Require JSON Content-Type header on real state-changing HTTP methods (HTTP 415).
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
}
