<?php

use Core\View;
use Core\Response;
use Core\Security;

if (!function_exists('env')) {
    /**
     * Get the value of an environment variable with default fallback.
     * Supports boolean, null, and empty string conversions.
     *
     * Example:
     *   env('APP_DEBUG', true)
     *   env('MAIL_HOST', 'smtp.gmail.com')
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return $default;
        }

        if (is_string($value)) {
            $lower = strtolower($value);
            return match ($lower) {
                'true', '(true)'   => true,
                'false', '(false)' => false,
                'empty', '(empty)' => '',
                'null', '(null)'   => null,
                default            => $value,
            };
        }

        return $value;
    }
}

if (!function_exists('config')) {
    /**
     * Get a configuration value using dot notation or direct key.
     * Config/app.php is the primary/main configuration file.
     *
     * Examples:
     *   config('name')         => looks in Config/app.php ['name']
     *   config('app.name')     => looks in Config/app.php ['name']
     *   config('mail.driver')  => looks in Config/mail.php ['driver']
     *   config()               => returns entire array from Config/app.php
     *   config('app')          => returns entire array from Config/app.php
     */
    function config(?string $key = null, mixed $default = null): mixed
    {
        static $configs = [];

        $loadConfig = function (string $file) use (&$configs): array {
            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $file)) {
                return [];
            }
            if (!isset($configs[$file])) {
                $path = dirname(__DIR__, 2) . "/system/Config/{$file}.php";
                if (file_exists($path)) {
                    $data = require $path;
                    $configs[$file] = is_array($data) ? $data : [];
                } else {
                    $configs[$file] = [];
                }
            }
            return $configs[$file];
        };

        // If no key is passed, return all main app configuration
        if ($key === null) {
            return $loadConfig('app');
        }

        // If requesting a complete configuration array (e.g. config('app') or config('mail'))
        if (preg_match('/^[a-zA-Z0-9_-]+$/', $key)) {
            $directFile = dirname(__DIR__, 2) . "/system/Config/{$key}.php";
            if (file_exists($directFile)) {
                return $loadConfig($key);
            }
        }

        // If key contains dot notation (e.g. 'app.name', 'mail.smtp.host')
        if (str_contains($key, '.')) {
            $parts = explode('.', $key);
            $file = array_shift($parts);
            $current = $loadConfig($file);

            foreach ($parts as $part) {
                if (!is_array($current) || !array_key_exists($part, $current)) {
                    return $default;
                }
                $current = $current[$part];
            }

            return $current;
        }

        // If no dot is present in key, Config/app.php is the MAIN configuration!
        $appConfig = $loadConfig('app');
        if (array_key_exists($key, $appConfig)) {
            return $appConfig[$key];
        }

        return $default;
    }
}

if (!function_exists('view')) {
    /**
     * Render a view from the Pages directory.
     */
    function view(string $page, array $data = []): string
    {
        return View::render($page, $data);
    }
}

if (!function_exists('redirect')) {
    /**
     * Redirect to another URL or path.
     */
    function redirect(string $url, int $statusCode = 302): void
    {
        Response::redirect($url, $statusCode);
    }
}

if (!function_exists('back')) {
    /**
     * Redirect back to the previous URL or referer.
     */
    function back(int $statusCode = 302, string $fallback = '/'): void
    {
        Response::back($statusCode, $fallback);
    }
}

if (!function_exists('json')) {
    /**
     * Send a JSON response.
     */
    function json(mixed $data, int $statusCode = 200): void
    {
        Response::json($data, $statusCode);
    }
}

if (!function_exists('db')) {
    /**
     * Convenient database gateway or table query builder.
     * Example: db('posts')->where('is_published', true)->get();
     * Example: db()->select("SELECT * FROM users WHERE active = ?", [1]);
     * Example: db()->scalar("SELECT COUNT(*) FROM posts");
     */
    function db(?string $table = null): mixed
    {
        if ($table !== null) {
            return \Core\Database::table($table);
        }
        return \Core\Database::gateway();
    }
}

if (!function_exists('app_origin')) {
    /**
     * Get the base origin (scheme + host + optional subfolder) of the application.
     * Automatically handles HTTPS and subdirectories.
     *
     * Reverse Proxies:
     * X-Forwarded-Host is deliberately ignored to prevent host-header poisoning.
     * When running behind a reverse proxy or load balancer, configure APP_BASE_URL
     * in your .env (e.g. APP_BASE_URL="https://example.com") to set the canonical URL.
     */
    function app_origin(): string
    {
        $configured = '';
        if (function_exists('config')) {
            $configured = (string) (config('base_url') ?: config('app.base_url', ''));
        }
        if (($configured === '' || !preg_match('#^https?://#i', $configured)) && function_exists('env')) {
            $envBase = (string) env('APP_BASE_URL', '');
            if (preg_match('#^https?://#i', $envBase)) {
                $configured = $envBase;
            }
        }

        // Subdirectory detection from SCRIPT_NAME (e.g. /my-subfolder)
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $baseDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($baseDir === '.' || $baseDir === '/') {
            $baseDir = '';
        }

        // If a full absolute URL is specified in APP_BASE_URL, use it
        if (preg_match('#^https?://#i', $configured)) {
            $url = rtrim($configured, '/');
            if ($baseDir !== '' && !str_ends_with($url, $baseDir)) {
                $url .= $baseDir;
            }
            return $url;
        }

        // Dynamic scheme detection (forwarded headers trusted only from APP_TRUSTED_PROXIES)
        $isHttps = \Core\Request::isSecure();

        $scheme = $isHttps ? 'https' : 'http';

        // Host detection: X-Forwarded-Host is deliberately ignored to defend against host header injection.
        // For reverse proxies, configure APP_BASE_URL (e.g. https://example.com).
        $rawHost = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        if (str_contains($rawHost, ',')) {
            $parts = explode(',', $rawHost);
            $rawHost = trim($parts[0]);
        }

        // Defend against Host Header Injection: accept only strict host[:port] pattern
        if ($rawHost !== '' && preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*(?::[0-9]{1,5})?$/', $rawHost)) {
            $host = $rawHost;
        } else {
            $host = 'localhost:8000';
        }

        return "{$scheme}://{$host}" . $baseDir;
    }
}

if (!function_exists('asset')) {
    /**
     * Generate a direct, absolute URL for an asset.
     * Automatically maps image filenames directly to assets/images/ without requiring the folder location path.
     * Subfolder and HTTPS safe on all production web servers.
     *
     * Examples:
     *   asset('logo.png')                      => http://localhost:8000/assets/images/logo.png
     *   asset('banner.jpg')                    => http://localhost:8000/assets/images/banner.jpg
     *   asset('images/logo.png')               => http://localhost:8000/assets/images/logo.png
     *   asset('/assets/images/logo.png')       => http://localhost:8000/assets/images/logo.png
     *   asset('css/style.css')                 => http://localhost:8000/assets/css/style.css
     *   asset('')                              => http://localhost:8000/assets/
     *   asset('https://cdn.com/pic.jpg')       => https://cdn.com/pic.jpg
     */
    function asset(string $path = ''): string
    {
        $trimmed = trim($path);

        // 1. If empty, return base assets URL
        if ($trimmed === '') {
            return app_origin() . '/assets/';
        }

        // 2. Return external or protocol-relative URLs as-is
        if (preg_match('#^(https?:)?//#i', $trimmed)) {
            return $trimmed;
        }

        // 3. Normalize slashes
        $cleanPath = str_replace('\\', '/', $trimmed);
        $cleanPath = ltrim($cleanPath, '/');

        // 4. Strip redundant leading 'assets/' prefix if passed
        if (preg_match('#^assets/(.*)$#i', $cleanPath, $matches)) {
            $cleanPath = $matches[1];
        }

        // 5. Separate query string (?v=1.0) and fragment (#anchor) for extension/file checks
        $queryString = '';
        $fragment = '';
        if (($hashPos = strpos($cleanPath, '#')) !== false) {
            $fragment = substr($cleanPath, $hashPos);
            $cleanPath = substr($cleanPath, 0, $hashPos);
        }
        if (($queryPos = strpos($cleanPath, '?')) !== false) {
            $queryString = substr($cleanPath, $queryPos);
            $cleanPath = substr($cleanPath, 0, $queryPos);
        }

        // 6. Automatic image folder resolution:
        // If the path doesn't already start with an asset category folder (images/, css/, js/, downloads/, fonts/),
        // check if it is an image or exists in assets/images/.
        $imageExtensions = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'ico', 'bmp', 'tiff'];
        $ext = strtolower(pathinfo($cleanPath, PATHINFO_EXTENSION));

        $categoryPrefixes = ['images/', 'css/', 'js/', 'downloads/', 'fonts/'];
        $hasCategoryPrefix = false;
        foreach ($categoryPrefixes as $prefix) {
            if (str_starts_with(strtolower($cleanPath), $prefix)) {
                $hasCategoryPrefix = true;
                break;
            }
        }

        if (!$hasCategoryPrefix) {
            $baseDirLocal = dirname(__DIR__, 2);
            $assetsRoot = $baseDirLocal . DIRECTORY_SEPARATOR . 'assets';
            $normalizedRelative = str_replace('/', DIRECTORY_SEPARATOR, $cleanPath);

            $directAssetFile = $assetsRoot . DIRECTORY_SEPARATOR . $normalizedRelative;
            $imageAssetFile  = $assetsRoot . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $normalizedRelative;

            // If file does not exist directly in assets/ root, but exists in assets/images/ OR has an image extension:
            if (!file_exists($directAssetFile) && (file_exists($imageAssetFile) || in_array($ext, $imageExtensions, true))) {
                $cleanPath = 'images/' . $cleanPath;
            }
        }

        // Re-attach query string and fragment
        $cleanPath .= $queryString . $fragment;

        return app_origin() . '/assets/' . $cleanPath;
    }
}

if (!function_exists('assets')) {
    /**
     * Expressive alias for asset().
     */
    function assets(string $path = ''): string
    {
        return asset($path);
    }
}

if (!function_exists('url')) {
    /**
     * Generate an application URL.
     * Automatically handles subfolders on any production server.
     */
    function url(string $path = ''): string
    {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $baseDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($baseDir === '.' || $baseDir === '/') {
            $baseDir = '';
        }
        $cleanPath = ltrim($path, '/');

        $prefix = ($baseDir !== '' ? $baseDir : '');
        return ($cleanPath === '' ? ($prefix ?: '/') : $prefix . '/' . $cleanPath);
    }
}

if (!function_exists('route')) {
    /**
     * Generate a URL for a named route.
     * Example: route('home') or route('post.show', ['id' => 5])
     */
    function route(string $name, array|string|int $params = []): string
    {
        return \Core\Router::getUrlByName($name, $params);
    }
}

if (!function_exists('getlink')) {
    /**
     * Register a GET route link.
     *
     * Example:
     *   getlink('/', 'HomeController@index')->name('home');
     */
    function getlink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::get($path, $handler, $name);
    }
}

if (!function_exists('getLink')) {
    function getLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::get($path, $handler, $name);
    }
}

if (!function_exists('postlink')) {
    /**
     * Register a POST route link.
     *
     * Example:
     *   postlink('/submit', 'FormController@submit')->name('form.submit');
     */
    function postlink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::post($path, $handler, $name);
    }
}

if (!function_exists('postLink')) {
    function postLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::post($path, $handler, $name);
    }
}

if (!function_exists('putlink')) {
    /**
     * Register a PUT route link.
     */
    function putlink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::put($path, $handler, $name);
    }
}

if (!function_exists('putLink')) {
    function putLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::put($path, $handler, $name);
    }
}

if (!function_exists('deletelink')) {
    /**
     * Register a DELETE route link.
     */
    function deletelink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::delete($path, $handler, $name);
    }
}

if (!function_exists('deleteLink')) {
    function deleteLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::delete($path, $handler, $name);
    }
}

if (!function_exists('patchlink')) {
    /**
     * Register a PATCH route link.
     */
    function patchlink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::patch($path, $handler, $name);
    }
}

if (!function_exists('patchLink')) {
    function patchLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::patch($path, $handler, $name);
    }
}

if (!function_exists('optionslink')) {
    /**
     * Register an OPTIONS route link.
     */
    function optionslink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::options($path, $handler, $name);
    }
}

if (!function_exists('optionsLink')) {
    function optionsLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::options($path, $handler, $name);
    }
}

if (!function_exists('anylink')) {
    /**
     * Register a route link responding to any HTTP verb.
     */
    function anylink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::any($path, $handler, $name);
    }
}

if (!function_exists('anyLink')) {
    function anyLink(string $path, mixed $handler, ?string $name = null): \Core\Route
    {
        return \Core\Link::any($path, $handler, $name);
    }
}

if (!function_exists('grouplink')) {
    /**
     * Register a group of route links sharing attributes.
     *
     * Example:
     *   grouplink(['prefix' => '/admin', 'checkpoint' => 'auth'], function() {
     *       getlink('/dashboard', 'AdminController@dashboard');
     *   });
     */
    function grouplink(array $attributes, \Closure $callback): void
    {
        \Core\Link::group($attributes, $callback);
    }
}

if (!function_exists('groupLink')) {
    function groupLink(array $attributes, \Closure $callback): void
    {
        \Core\Link::group($attributes, $callback);
    }
}

if (!function_exists('csrf_token')) {
    /**
     * Retrieve or generate CSRF token.
     */
    function csrf_token(): string
    {
        return Security::csrfToken();
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Return hidden input field with CSRF token.
     */
    function csrf_field(): string
    {
        return Security::csrfField();
    }
}

if (!function_exists('csrf_verify')) {
    /**
     * Verify submitted CSRF token.
     */
    function csrf_verify(?string $token = null): bool
    {
        return Security::verifyCsrf($token);
    }
}

if (!function_exists('honeypot_field')) {
    /**
     * Generate invisible anti-bot honeypot field.
     */
    function honeypot_field(string $name = '_srin_hp_check'): string
    {
        return Security::honeypotField($name);
    }
}

if (!function_exists('honeypot_verify')) {
    /**
     * Verify honeypot was left blank (human check).
     */
    function honeypot_verify(string $name = '_srin_hp_check'): bool
    {
        return Security::verifyHoneypot($name);
    }
}

if (!function_exists('rate_limit')) {
    /**
     * Check rate limit for an action.
     */
    function rate_limit(string $key, int $max = 5, int $decaySeconds = 60): bool
    {
        return Security::rateLimit($key, $max, $decaySeconds);
    }
}

if (!function_exists('flash')) {
    /**
     * Set or get a flash message in session.
     */
    function flash(string $key, ?string $message = null): ?string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        if ($message !== null) {
            $_SESSION['_flash'][$key] = $message;
            return null;
        }

        if (isset($_SESSION['_flash'][$key])) {
            $msg = $_SESSION['_flash'][$key];
            unset($_SESSION['_flash'][$key]);
            return $msg;
        }

        return null;
    }
}

if (!function_exists('has_flash')) {
    /**
     * Check if a flash message exists in session without clearing it.
     */
    function has_flash(string $key): bool
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        return !empty($_SESSION['_flash'][$key]);
    }
}

if (!function_exists('old')) {
    /**
     * Get old input value flashed from previous request.
     */
    function old(string $key, mixed $default = ''): mixed
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $old = is_array($_SESSION['_old'] ?? null) ? $_SESSION['_old'] : [];
        if (array_key_exists($key, $old)) {
            return $old[$key];
        }

        // Support dot notation safely: e.g. old('users.0')
        if (str_contains($key, '.')) {
            $current = $old;
            foreach (explode('.', $key) as $segment) {
                if (is_array($current) && array_key_exists($segment, $current)) {
                    $current = $current[$segment];
                } else {
                    return $default;
                }
            }
            return $current;
        }

        return $default;
    }
}

if (!function_exists('flash_inputs')) {
    /**
     * Flash current request inputs for the next request.
     */
    function flash_inputs(array $inputs): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        // Do not preserve sensitive data like passwords, tokens, confirmations, or HTTP method spoofing
        unset(
            $inputs['_csrf'],
            $inputs['_token'],
            $inputs['_method'],
            $inputs['password'],
            $inputs['password_confirmation'],
            $inputs['current_password'],
            $inputs['new_password']
        );
        $_SESSION['_old'] = $inputs;
    }
}

if (!function_exists('clear_old_inputs')) {
    /**
     * Clear flashed old inputs.
     */
    function clear_old_inputs(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        unset($_SESSION['_old']);
    }
}

if (!function_exists('e')) {
    /**
     * Escape HTML output safely (XSS protection).
     */
    function e(mixed $value): string
    {
        return Security::escape($value);
    }
}

if (!function_exists('e_attr')) {
    /**
     * Escape value strictly for HTML attribute context.
     */
    function e_attr(mixed $value): string
    {
        return Security::escapeAttr($value);
    }
}

if (!function_exists('e_js')) {
    /**
     * Encode value safely for JavaScript / JSON context.
     */
    function e_js(mixed $value): string
    {
        return Security::escapeJs($value);
    }
}

if (!function_exists('safe_url')) {
    /**
     * Validate a URL for safe use in href/src attributes.
     */
    function safe_url(mixed $url, string $fallback = '#'): string
    {
        return Security::safeUrl($url, $fallback);
    }
}

if (!function_exists('e_url')) {
    /**
     * Validate and HTML-attribute-escape a URL for href/src attributes.
     */
    function e_url(mixed $url, string $fallback = '#'): string
    {
        return Security::escapeUrl($url, $fallback);
    }
}

if (!function_exists('clean_html')) {
    /**
     * Sanitize untrusted user-generated HTML using strict DOMDocument allowlisting.
     */
    function clean_html(string $html): string
    {
        return Security::sanitizeHtml($html);
    }
}

if (!function_exists('csp_nonce')) {
    /**
     * Get the current request's Content Security Policy cryptographic nonce.
     */
    function csp_nonce(): string
    {
        return Security::cspNonce();
    }
}

if (!function_exists('favicon_tags')) {
    /**
     * Render the default Srin light-logo favicon HTML tags.
     * Optionally pass a custom favicon path to override the default.
     */
    function favicon_tags(?string $customPath = null): string
    {
        if ($customPath !== null && trim($customPath) !== '') {
            $url = Security::escapeUrl(asset($customPath));
            return '<link rel="icon" href="' . $url . '">';
        }

        $svgUrl = Security::escapeUrl(asset('/favicon.svg'), '/assets/favicon.svg');
        $icoUrl = Security::escapeUrl(asset('/favicon.ico'), '/assets/favicon.ico');
        return "<link rel=\"icon\" type=\"image/svg+xml\" href=\"{$svgUrl}\">\n    <link rel=\"alternate icon\" href=\"{$icoUrl}\">";
    }
}

if (!function_exists('abort')) {
    /**
     * Abort request with an HTTP status code and optional message.
     * Automatically renders Pages/errors/{code}.srin.php if it exists.
     */
    function abort(int $code = 404, string $message = ''): void
    {
        Response::renderError($code, $message);
    }
}

if (!function_exists('download')) {
    /**
     * Download a file securely from the assets/ folder.
     * Enforces strict isolation: non-asset folders (like Pages/) are blocked.
     */
    function download(string $assetPath, ?string $downloadName = null): void
    {
        Response::download($assetPath, $downloadName);
    }
}

if (!function_exists('is_home')) {
    /**
     * Check if the current page is the homepage ('/' or route named 'home' / 'index').
     *
     * Example:
     *   [if !is_home()]
     *       <div class="subpage-banner">...</div>
     *   [end]
     */
    function is_home(): bool
    {
        $uri = \Core\Request::uri();
        if ($uri === '/' || $uri === '' || $uri === '/index.php') {
            return true;
        }

        $routeName = \Core\Router::currentRouteName();
        return $routeName === 'home' || $routeName === 'index';
    }
}

if (!function_exists('is_route')) {
    /**
     * Check if the current route matches a given name or URI pattern.
     * Supports wildcards e.g. is_route('blog.*') or is_route('contact').
     *
     * Example:
     *   [if !is_route('home')]
     *       <div class="breadcrumb">...</div>
     *   [end]
     */
    function is_route(string|array $patterns): bool
    {
        return \Core\Router::is($patterns);
    }
}

if (!function_exists('is_route_active')) {
    /**
     * Check if the current route matches a pattern and return an active CSS class string.
     * Example: <a class="<?= is_route_active('docs.*') ?>">Docs</a>
     */
    function is_route_active(string|array $patterns, string $activeClass = 'active'): string
    {
        return \Core\Router::is($patterns) ? $activeClass : '';
    }
}

if (!function_exists('request_uri')) {
    /**
     * Get the current request URI without query string.
     */
    function request_uri(): string
    {
        return \Core\Request::uri();
    }
}

if (!function_exists('request_path')) {
    /**
     * Get the current request path (alias of request_uri).
     */
    function request_path(): string
    {
        return \Core\Request::uri();
    }
}

if (!function_exists('srin')) {
    /**
     * Access the Srin Igniter engine or resolve a service from the dynamic container.
     *
     * Examples:
     *   srin('mailer')             => resolves 'mailer' service from container
     *   srin()->elapsed()          => "1.85 ms"
     *   srin()->memory()           => "2.10 MB"
     *   srin()->bench()            => performance benchmark array
     *   srin()->bind('key', $fn)   => dynamic service binding
     *   srin()->on('boot', $fn)    => dynamic lifecycle event hook
     */
    function srin(?string $service = null, mixed ...$params): mixed
    {
        if ($service !== null) {
            return \Core\Igniter::make($service, $params);
        }

        static $proxy = null;
        if ($proxy === null) {
            $proxy = new class {
                public function __call(string $method, array $args): mixed
                {
                    return \Core\Igniter::$method(...$args);
                }
            };
        }

        return $proxy;
    }
}

if (!function_exists('auth')) {
    /**
     * Get the currently authenticated identity model instance, or null.
     */
    function auth(): ?object
    {
        return \Core\Auth::user();
    }
}

if (!function_exists('auth_check')) {
    /**
     * Determine if current visitor is authenticated.
     */
    function auth_check(): bool
    {
        return \Core\Auth::check();
    }
}

if (!function_exists('auth_id')) {
    /**
     * Get the authenticated user ID.
     */
    function auth_id(): ?int
    {
        return \Core\Auth::id();
    }
}

if (!function_exists('auth_guest')) {
    /**
     * Determine if current visitor is a guest (not authenticated).
     */
    function auth_guest(): bool
    {
        return \Core\Auth::guest();
    }
}

if (!function_exists('auth_user')) {
    /**
     * Alias for auth().
     */
    function auth_user(): ?object
    {
        return \Core\Auth::user();
    }
}

if (!function_exists('log_info')) {
    /**
     * Write an info message to Others/logs/srin.log.
     */
    function log_info(string $message, array $context = []): void
    {
        \Core\Log::info($message, $context);
    }
}

if (!function_exists('log_error')) {
    /**
     * Write an error message to Others/logs/srin.log.
     */
    function log_error(string $message, array $context = []): void
    {
        \Core\Log::error($message, $context);
    }
}

if (!function_exists('log_warning')) {
    /**
     * Write a warning message to Others/logs/srin.log.
     */
    function log_warning(string $message, array $context = []): void
    {
        \Core\Log::warning($message, $context);
    }
}

if (!function_exists('log_debug')) {
    /**
     * Write a debug message to Others/logs/srin.log.
     */
    function log_debug(string $message, array $context = []): void
    {
        \Core\Log::debug($message, $context);
    }
}

if (!function_exists('hash_password')) {
    /**
     * Hash a plain-text password using the configured powerful algorithm (Argon2id by default).
     */
    function hash_password(string $password, ?string $algo = null, array $options = []): string
    {
        return \Core\Auth::hash($password, $algo, $options);
    }
}

if (!function_exists('verify_password')) {
    /**
     * Verify a plain-text password against a stored cryptographic hash.
     */
    function verify_password(string $password, string $hash): bool
    {
        return \Core\Auth::verify($password, $hash);
    }
}

if (!function_exists('encrypt')) {
    /**
     * Encrypt a string using military-grade AES-256-GCM authenticated encryption.
     */
    function encrypt(string $value, ?string $key = null): string
    {
        return \Core\Crypt::encrypt($value, $key);
    }
}

if (!function_exists('decrypt')) {
    /**
     * Decrypt an AES-256-GCM authenticated payload, returning null if invalid or tampered.
     */
    function decrypt(string $payload, ?string $key = null): ?string
    {
        return \Core\Crypt::decrypt($payload, $key);
    }
}




