<?php

namespace Core;

class BaseController
{
    /**
     * Render a view from the Pages directory (.srin.php).
     */
    protected function render(string $page, array $data = []): string
    {
        return View::render($page, $data);
    }

    /**
     * Expressive alias for render().
     * Example: return $this->view('blog/index', ['posts' => $posts]);
     */
    protected function view(string $page, array $data = []): string
    {
        return $this->render($page, $data);
    }

    /**
     * Send a JSON response.
     */
    protected function json(mixed $data, int $statusCode = 200): void
    {
        Response::json($data, $statusCode);
    }

    /**
     * Redirect to another URL (CRLF injection protected).
     */
    protected function redirect(string $url, int $statusCode = 302): void
    {
        Response::redirect($url, $statusCode);
    }

    /**
     * Redirect back to previous URL (HTTP_REFERER) or a fallback route.
     */
    protected function back(int $statusCode = 302, string $fallback = '/'): void
    {
        Response::back($statusCode, $fallback);
    }

    /**
     * Generate URL for a named route.
     */
    protected function route(string $name, array|string|int $params = []): string
    {
        return route($name, $params);
    }

    /**
     * Redirect to a named route.
     */
    protected function redirectToRoute(string $name, array|string|int $params = [], int $statusCode = 302): void
    {
        $this->redirect(route($name, $params), $statusCode);
    }

    /**
     * Get an input value from the request (sanitized and trimmed if string).
     */
    protected function input(string $key, mixed $default = null): mixed
    {
        $val = Request::input($key, $default);
        return is_string($val) ? trim($val) : $val;
    }

    /**
     * Get a sanitized, trimmed string parameter from GET query.
     * Example: $search = $this->get('q');
     */
    protected function get(string $key = '', mixed $default = ''): mixed
    {
        if ($key === '') {
            return Security::cleanArray($_GET);
        }
        $val = $_GET[$key] ?? $default;
        if (is_string($val)) {
            return trim(Security::cleanString($val));
        }
        return is_array($val) ? Security::cleanArray($val) : $val;
    }

    /**
     * Get a sanitized, trimmed parameter from POST body.
     * Example: $title = $this->post('title');
     */
    protected function post(string $key = '', mixed $default = ''): mixed
    {
        if ($key === '') {
            return Security::cleanArray($_POST);
        }
        $val = $_POST[$key] ?? $default;
        if (is_string($val)) {
            return trim(Security::cleanString($val));
        }
        return is_array($val) ? Security::cleanArray($val) : $val;
    }

    /**
     * Check if a specific input key is present and not empty.
     */
    protected function has(string $key): bool
    {
        $val = $this->input($key, null);
        if ($val === null) {
            return false;
        }
        if (is_string($val)) {
            return trim($val) !== '';
        }
        if (is_array($val)) {
            return !empty($val);
        }
        return true;
    }

    /**
     * Alias for has().
     */
    protected function filled(string $key): bool
    {
        return $this->has($key);
    }

    /**
     * Get input strictly as an integer.
     */
    protected function int(string $key, int $default = 0): int
    {
        return Request::int($key, $default);
    }

    /**
     * Get input strictly as a boolean.
     */
    protected function bool(string $key, bool $default = false): bool
    {
        return Request::bool($key, $default);
    }

    /**
     * Quick shortcut to retrieve a sanitized search keyword.
     */
    protected function search(string $key = 'q', string $default = ''): string
    {
        return (string) $this->get($key, $default);
    }

    /**
     * Get an uploaded file from the request.
     */
    protected function file(string $key): ?array
    {
        return Request::file($key);
    }

    /**
     * Get all uploaded files from the request.
     */
    protected function files(): array
    {
        return Request::files();
    }

    /**
     * Check if request has a valid uploaded file.
     */
    protected function hasFile(string $key): bool
    {
        return Request::hasFile($key);
    }

    /**
     * Move an uploaded file safely into isolated, non-executable storage (defaults to assets/uploads).
     * Validates filename, real disk size, magic-byte signature, MIME type, and malware/polyglot checks.
     * Note: For sensitive/user-private files (documents, invoices, attachments), prefer storePrivateFile().
     * Returns the relative path on success, or null on failure.
     */
    protected function storeFile(string $key, string $destinationDir = 'assets/uploads', array $allowedExtensions = [], ?int $maxBytes = null): ?string
    {
        return $this->persistUploadedFile($key, $destinationDir, $allowedExtensions, $maxBytes, false);
    }

    /**
     * Store an uploaded file inside isolated, non-executable private storage (storage/uploads/...).
     * Files stored here CANNOT be accessed directly via HTTP and must be streamed via
     * $this->downloadPrivate() with server-side authentication and ownership checks.
     */
    protected function storePrivateFile(string $key, string $subDir = 'uploads', array $allowedExtensions = [], ?int $maxBytes = null): ?string
    {
        $cleanSub = trim(str_replace('\\', '/', $subDir), '/');
        if (str_starts_with($cleanSub, 'storage/')) {
            $cleanSub = substr($cleanSub, 8);
        }
        $destinationDir = 'storage/' . ($cleanSub !== '' ? $cleanSub : 'uploads');
        return $this->persistUploadedFile($key, $destinationDir, $allowedExtensions, $maxBytes, true);
    }

    /**
     * Shared validated upload persistence pipeline using Core\FileGuard.
     */
    private function persistUploadedFile(string $key, string $destinationDir, array $allowedExtensions, ?int $maxBytes, bool $isPrivate): ?string
    {
        if (!$this->hasFile($key)) {
            return null;
        }

        $file = $this->file($key);
        if (!is_array($file) || !isset($file['tmp_name']) || !is_string($file['tmp_name'])) {
            return null;
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            return null;
        }

        $originalName = (string) ($file['name'] ?? '');
        $validation = FileGuard::validateUpload($file['tmp_name'], $originalName, $allowedExtensions, $maxBytes);
        if (!$validation['valid']) {
            return null;
        }
        $ext = $validation['ext'];

        // Destination: reject traversal segments and protected core/system directories outright.
        $baseDir = realpath(dirname(__DIR__, 2));
        $normalized = trim(str_replace('\\', '/', $destinationDir), '/');
        $segments = explode('/', $normalized);
        $blockedRoots = ['system', 'core', 'config', 'controller', 'model', 'checkpoint', 'middleware', 'command', 'routes', 'pages', 'others', 'database', 'tests'];
        if (!$isPrivate) {
            $blockedRoots[] = 'storage';
        }
        if (empty($segments) || in_array(strtolower($segments[0]), $blockedRoots, true)) {
            return null;
        }
        if ($isPrivate && strtolower($segments[0]) !== 'storage') {
            return null;
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                return null;
            }
        }
        $targetPath = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);

        if (!FileGuard::ensureProtectedDirectory($targetPath, $isPrivate)) {
            return null;
        }

        $realTarget = realpath($targetPath);
        if ($realTarget === false || !str_starts_with($realTarget . DIRECTORY_SEPARATOR, $baseDir . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $safeName = bin2hex(random_bytes(16)) . '.' . $ext;
        $destination = $realTarget . DIRECTORY_SEPARATOR . $safeName;

        if (move_uploaded_file($file['tmp_name'], $destination)) {
            @chmod($destination, $isPrivate ? 0640 : 0644);
            return $normalized . '/' . $safeName;
        }

        return null;
    }

    /**
     * Check if request is AJAX / Fetch.
     */
    protected function isAjax(): bool
    {
        return Request::isAjax();
    }

    /**
     * Get currently authenticated identity model instance.
     */
    protected function auth(): ?object
    {
        return Auth::user();
    }

    /**
     * Check if visitor is authenticated.
     */
    protected function authCheck(): bool
    {
        return Auth::check();
    }

    /**
     * Get authenticated user ID.
     */
    protected function userId(): ?int
    {
        return Auth::id();
    }

    /**
     * Require visitor to be authenticated, or return 401 JSON (API/AJAX) / redirect to login.
     */
    protected function requireAuth(?string $redirectRoute = null): object
    {
        $user = Auth::user();
        if (!$user) {
            if (Response::expectsJson()) {
                Response::renderError(401, 'Authentication required.');
                exit;
            }
            $route = $redirectRoute ?? (function_exists('config') ? (string) config('auth.login_route', 'auth.login') : 'auth.login');
            $fallbackUrl = function_exists('config') ? (string) config('auth.login_url', '/login') : '/login';
            $this->flashError('Please sign in to access this page.');
            try {
                $this->redirectToRoute($route);
            } catch (\Throwable) {
                $this->redirect($fallbackUrl);
            }
            exit;
        }
        return $user;
    }

    /**
     * Require visitor to be authenticated AND hold one of the specified roles.
     * Returns 401 if unauthenticated, 403 Forbidden if role check fails.
     */
    protected function requireRole(string|array $roles, ?string $message = null): object
    {
        $user = $this->requireAuth();
        if (!Auth::hasRole($roles, $user)) {
            $this->abort(403, $message ?? 'Forbidden: insufficient permissions.');
            exit;
        }
        return $user;
    }

    /**
     * Require visitor to be an authenticated administrator.
     */
    protected function requireAdmin(): object
    {
        return $this->requireRole('admin', 'Forbidden: Administrator privileges required.');
    }

    /**
     * Enforce an explicit server-side authorization condition (fail-closed 403).
     */
    protected function authorize(bool $allowed, string $message = 'Forbidden: You do not have permission to perform this action.'): void
    {
        if (!$allowed) {
            $this->abort(403, $message);
            exit;
        }
    }

    /**
     * Prevent Broken Object Level Authorization (IDOR): ensure the authenticated user owns the resource.
     * Automatically respects Model::getOwnerColumn() when a Core\Model instance is passed.
     * Optionally allows administrators when $allowAdmin is true.
     */
    protected function authorizeOwner(object|array $resource, ?string $ownerColumn = null, bool $allowAdmin = false): object
    {
        $user = $this->requireAuth();
        if ($allowAdmin && Auth::hasRole('admin', $user)) {
            return $user;
        }

        $col = $ownerColumn ?? ($resource instanceof Model ? $resource::getOwnerColumn() : 'user_id');
        $ownerId = is_array($resource) ? ($resource[$col] ?? null) : ($resource->{$col} ?? null);
        $userId = $user->id ?? null;

        if ($ownerId === null || $ownerId === '' || $userId === null || $userId === '' || (string) $ownerId !== (string) $userId) {
            if (function_exists('log_warning')) {
                log_warning('Object-level authorization denied (BOLA/IDOR)', [
                    'owner_column' => $col,
                    'actor_id'     => $userId,
                    'path'         => Request::uri(),
                    'ip'           => Request::ip(),
                ]);
            }
            $this->abort(403, 'Forbidden: You do not have permission to access this resource.');
            exit;
        }

        return $user;
    }

    /**
     * Load a model record by identifier and enforce server-side object-level ownership.
     * Returns 401 if unauthenticated, 404 if missing, 403 if owned by another account.
     *
     * Example:
     *   $order = $this->findOwnedOrFail(\Model\Order::class, $orderId);
     */
    protected function findOwnedOrFail(string $modelClass, mixed $id, ?string $ownerColumn = null, bool $allowAdmin = false): Model
    {
        $user = $this->requireAuth();

        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new \InvalidArgumentException("Model class [{$modelClass}] must extend Core\\Model.");
        }

        return $modelClass::findOwnedOrFail($id, $user, $ownerColumn, $allowAdmin);
    }

    /**
     * Strip ownership and identity fields from request input arrays before saving.
     */
    protected function stripOwnerFields(array $data, array $fields = ['id', 'user_id', 'account_id', 'owner_id']): array
    {
        foreach ($fields as $field) {
            unset($data[$field]);
        }
        return $data;
    }

    /**
     * Require visitor to be a guest, or redirect away.
     */
    protected function requireGuest(?string $redirectRoute = null): void
    {
        if (Auth::check()) {
            $route = $redirectRoute ?? (function_exists('config') ? (string) config('auth.home_route', 'home') : 'home');
            $fallbackUrl = function_exists('config') ? (string) config('auth.home_url', '/') : '/';
            try {
                $this->redirectToRoute($route);
            } catch (\Throwable) {
                $this->redirect($fallbackUrl);
            }
            exit;
        }
    }

    /**
     * Get input strictly as string (prevents array injection).
     */
    protected function stringInput(string $key, string $default = ''): string
    {
        return Request::string($key, $default);
    }

    /**
     * Get all inputs from GET and POST (sanitized).
     */
    protected function allInputs(): array
    {
        return Request::all();
    }

    /**
     * Whitelist specific input fields (Mass Assignment protection).
     */
    protected function onlyInputs(array $keys): array
    {
        return Request::only($keys);
    }

    /**
     * Check if request method is POST.
     */
    protected function isPost(): bool
    {
        return Request::isPost();
    }

    /**
     * Check if request method is GET.
     */
    protected function isGet(): bool
    {
        return Request::isGet();
    }

    /**
     * Set a flash message.
     */
    protected function flash(string $key, string $message): self
    {
        flash($key, $message);
        return $this;
    }

    /**
     * Set a success flash message.
     */
    protected function flashSuccess(string $message): self
    {
        return $this->flash('success', $message);
    }

    /**
     * Set an error flash message.
     */
    protected function flashError(string $message): self
    {
        return $this->flash('error', $message);
    }

    /**
     * Set an info flash message.
     */
    protected function flashInfo(string $message): self
    {
        return $this->flash('info', $message);
    }

    /**
     * Set a warning flash message.
     */
    protected function flashWarning(string $message): self
    {
        return $this->flash('warning', $message);
    }

    /**
     * Enforce CSRF token verification.
     * Aborts with HTTP 419 Page Expired if verification fails.
     */
    protected function validateCsrf(): void
    {
        Security::enforceCsrf();
    }

    /**
     * Enforce Honeypot bot protection.
     * Aborts with HTTP 400 Bad Request if a bot submitted the field.
     */
    protected function validateHoneypot(string $field = '_srin_hp_check'): void
    {
        Security::enforceHoneypot($field);
    }

    /**
     * Enforce rate limiting on an action (e.g. form submission, login).
     * Aborts with HTTP 429 Too Many Requests if exceeded.
     */
    protected function rateLimit(string $key, int $maxAttempts = 5, int $decaySeconds = 60): void
    {
        Security::enforceRateLimit($key, $maxAttempts, $decaySeconds);
    }

    /**
     * Input validation helper with comprehensive rule set.
     *
     * Example rules:
     *   [
     *       'name'     => 'required|min:3|max:100',
     *       'email'    => 'required|email',
     *       'message'  => 'required|min:10',
     *       'age'      => 'numeric',
     *       'website'  => 'url',
     *   ]
     *
     * Returns array of error messages indexed by field name.
     */
    protected function validate(array $data, array $rules): array
    {
        $errors = [];

        foreach ($rules as $field => $ruleString) {
            $ruleList = explode('|', $ruleString);
            $raw = $data[$field] ?? '';
            $value = is_string($raw) ? trim($raw) : $raw;

            foreach ($ruleList as $rule) {
                // required
                if ($rule === 'required') {
                    if ($value === '' || $value === null || (is_array($value) && empty($value))) {
                        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required.';
                        break;
                    }
                }

                // If not required and empty, skip remaining validations
                if ($value === '' || $value === null) {
                    continue;
                }

                // Reject non-scalar values on string/scalar rules to prevent type-confusion warnings
                if (!is_scalar($value) && in_array(explode(':', $rule)[0], ['email', 'numeric', 'url', 'min', 'max', 'alpha', 'alphanumeric', 'in'], true)) {
                    $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a valid value.';
                    break;
                }

                // email
                if ($rule === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $errors[$field] = 'Please provide a valid email address.';
                    break;
                }

                // numeric
                if ($rule === 'numeric' && !is_numeric($value)) {
                    $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a number.';
                    break;
                }

                // url
                if ($rule === 'url') {
                    $scheme = parse_url((string) $value, PHP_URL_SCHEME);
                    if (!filter_var($value, FILTER_VALIDATE_URL) || !in_array(strtolower((string) $scheme), ['http', 'https'], true)) {
                        $errors[$field] = 'Please provide a valid URL.';
                        break;
                    }
                }

                // min:N
                if (str_starts_with($rule, 'min:')) {
                    $min = (float) substr($rule, 4);
                    $isNumeric = in_array('numeric', $ruleList, true);
                    if ($isNumeric) {
                        if ((float) $value < $min) {
                            $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at least {$min}.";
                            break;
                        }
                    } else {
                        $len = mb_strlen((string) $value);
                        if ($len < (int) $min) {
                            $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at least " . (int)$min . " characters.";
                            break;
                        }
                    }
                }

                // max:N
                if (str_starts_with($rule, 'max:')) {
                    $max = (float) substr($rule, 4);
                    $isNumeric = in_array('numeric', $ruleList, true);
                    if ($isNumeric) {
                        if ((float) $value > $max) {
                            $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " cannot exceed {$max}.";
                            break;
                        }
                    } else {
                        $len = mb_strlen((string) $value);
                        if ($len > (int) $max) {
                            $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " cannot exceed " . (int)$max . " characters.";
                            break;
                        }
                    }
                }

                // alpha
                if ($rule === 'alpha' && !preg_match('/^[a-zA-Z]+$/', (string) $value)) {
                    $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' may only contain letters.';
                    break;
                }

                // alphanumeric
                if ($rule === 'alphanumeric' && !preg_match('/^[a-zA-Z0-9]+$/', (string) $value)) {
                    $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' may only contain letters and numbers.';
                    break;
                }

                // in:foo,bar,baz
                if (str_starts_with($rule, 'in:')) {
                    $allowed = explode(',', substr($rule, 3));
                    if (!in_array((string) $value, $allowed, true)) {
                        $errors[$field] = 'The selected ' . str_replace('_', ' ', $field) . ' is invalid.';
                        break;
                    }
                }

                // confirmed (e.g. password matches password_confirmation)
                if ($rule === 'confirmed') {
                    $confirmField = $field . '_confirmation';
                    $confirmVal = $data[$confirmField] ?? '';
                    if ($value !== $confirmVal) {
                        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' confirmation does not match.';
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Srin Action Guard - All-in-one defense, validation, and safe data extraction.
     * Automatically verifies CSRF and Honeypot on POST/PUT/DELETE, sanitizes inputs,
     * and redirects back with flashed errors on validation failure.
     *
     * Example:
     *   $data = $this->guard([
     *       'title'   => 'required|min:5|max:200',
     *       'slug'    => ['required', 'min:3'],
     *       'content' => 'required|min:20',
     *       'summary', 'price', 'is_published' // optional whitelisted fields
     *   ]);
     */
    protected function guard(array $schema, ?string $throttleKey = null, int $maxAttempts = 5, int $decaySeconds = 60): array
    {
        // 1. Optional rate limiting
        if ($throttleKey !== null) {
            $this->rateLimit($throttleKey, $maxAttempts, $decaySeconds);
        }

        // 2. Automated security verification on every state-changing request.
        // IMPORTANT: use the REAL HTTP method. Request::method() honours the `_method`
        // override, which would let a cross-site POST masquerade as PUT/PATCH/DELETE
        // and skip these checks.
        $realMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($realMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $this->validateCsrf();
            $this->validateHoneypot();
        }

        // 3. Separate whitelist keys from validation rules
        $rules = [];
        $allowedKeys = [];

        foreach ($schema as $key => $rule) {
            if (is_int($key)) {
                // Positional string: 'summary', 'price'
                $allowedKeys[] = $rule;
            } else {
                // Associative: 'title' => 'required|min:5' or 'slug' => ['required', 'min:3']
                $allowedKeys[] = $key;
                $rules[$key] = is_array($rule) ? implode('|', $rule) : (string) $rule;
                // `confirmed` needs the matching "<field>_confirmation" input to be readable.
                if (in_array('confirmed', explode('|', $rules[$key]), true)) {
                    $allowedKeys[] = $key . '_confirmation';
                }
            }
        }

        $allowedKeys = array_values(array_unique($allowedKeys));

        // 4. Extract only allowed inputs (mass-assignment protection)
        $data = $this->onlyInputs($allowedKeys);

        // 5. Run validation if rules exist
        if (!empty($rules)) {
            $errors = $this->validate($data, $rules);
            if (!empty($errors)) {
                if (function_exists('flash_inputs')) {
                    flash_inputs($data);
                }
                $firstError = reset($errors);
                $this->flash('errors', is_array($errors) ? implode(' ', $errors) : (string) $errors);
                $this->flash('error', (string) $firstError);
                $this->back();
                exit;
            }
        }

        return $data;
    }

    /**
     * Enforce CSRF token and anti-bot Honeypot verification simultaneously.
     */
    protected function secure(): void
    {
        $this->validateCsrf();
        $this->validateHoneypot();
    }

    /**
     * Expressive success flash shortcut.
     * Example: return $this->success('Saved!')->go('articles.index');
     */
    protected function success(string $message): self
    {
        return $this->flashSuccess($message);
    }

    /**
     * Expressive error flash shortcut.
     * Example: return $this->fail('Invalid submission')->back();
     */
    protected function fail(string $message): self
    {
        return $this->flashError($message);
    }

    /**
     * Expressive route redirect shortcut.
     * Example: return $this->success('Done')->go('articles.show', ['slug' => $slug]);
     */
    protected function go(string $name, array|string|int $params = [], int $statusCode = 302): void
    {
        $this->redirectToRoute($name, $params, $statusCode);
    }

    /**
     * Expressive JSON API responder.
     * Example: $this->respond(['status' => 'ok', 'data' => $items]);
     */
    protected function respond(mixed $data, int $statusCode = 200): void
    {
        $this->json($data, $statusCode);
    }

    /**
     * Abort request with an HTTP error code.
     * Automatically renders Pages/errors/{code}.srin.php if present.
     */
    protected function abort(int $code = 404, string $message = ''): void
    {
        Response::renderError($code, $message);
    }

    /**
     * Download a file securely from the assets/ directory.
     * Non-asset directories like Pages/ are strictly blocked.
     */
    protected function download(string $assetPath, ?string $downloadName = null): void
    {
        Response::download($assetPath, $downloadName);
    }

    /**
     * Download a private file from isolated storage/ directory with mandatory
     * server-side authentication and optional authorization callback (e.g. ownership check).
     */
    protected function downloadPrivate(string $storagePath, ?string $downloadName = null, ?callable $authorizer = null): void
    {
        $this->requireAuth();
        if ($authorizer !== null && $authorizer() !== true) {
            $this->abort(403, 'Forbidden: You do not have permission to download this file.');
            exit;
        }
        Response::downloadPrivate($storagePath, $downloadName);
    }
}
