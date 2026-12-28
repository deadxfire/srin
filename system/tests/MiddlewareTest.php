<?php

/**
 * ============================================================================
 * Srin Engine - Secure Middleware Regression & Security Test Suite
 * ============================================================================
 * Run via CLI: php tests/MiddlewareTest.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('SRIN_SECURE', true);
define('SRIN_ROOT', dirname(__DIR__, 2));
require_once SRIN_ROOT . '/system/Others/autoload.php';

$passed = 0;
$failed = 0;

$assert = function (bool $condition, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$sessDir = sys_get_temp_dir() . '/srin_mw_sess_' . getmypid();
if (!is_dir($sessDir)) {
    @mkdir($sessDir, 0700, true);
}

$rateDir = SRIN_ROOT . '/system/Others/cache/rates';
$existingRateFiles = is_dir($rateDir) ? array_flip(glob($rateDir . '/*') ?: []) : [];

/**
 * Execute an isolated PHP snippet and return ['code' => int, 'output' => string].
 */
$runIsolated = function (string $code) use ($sessDir): array {
    $bootstrap = "<?php\n"
        . "define('SRIN_SECURE', true);\n"
        . "ini_set('session.save_path', " . var_export($sessDir, true) . ");\n"
        . "ini_set('session.use_cookies', '0');\n"
        . "require " . var_export(SRIN_ROOT . '/system/Others/autoload.php', true) . ";\n";
    $tmp = tempnam(sys_get_temp_dir(), 'srin_mw_test_');
    file_put_contents($tmp, $bootstrap . $code);

    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1';
    $output = [];
    $exitCode = 0;
    exec($cmd, $output, $exitCode);
    @unlink($tmp);

    return [
        'code'   => $exitCode,
        'output' => implode("\n", $output),
    ];
};

$createdMiddlewareFile = SRIN_ROOT . '/Middleware/CheckApiKeyMiddleware.php';

try {
    echo "\n=== Srin Engine Secure Middleware Test Suite ===\n\n";

    // -----------------------------------------------------------------------
    // 1. Fail-Closed Core\Middleware Contract
    // -----------------------------------------------------------------------
    echo "1. Fail-Closed Middleware Return Contract\n";

    foreach (['false', 'null', "'yes'", '1', '[]'] as $retExpr) {
        $res = $runIsolated(<<<PHP
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_SERVER['REQUEST_URI'] = '/api/test';
\$mw = new class extends \Core\Middleware {
    public function handle(): mixed { return {$retExpr}; }
};
\Core\Checkpoint::run([\$mw], function () { echo 'SHOULD_NOT_RUN'; });
PHP);
        $assert(
            !str_contains($res['output'], 'SHOULD_NOT_RUN') && str_contains($res['output'], '"status": 403'),
            "Returning {$retExpr} from handle() fails closed with 403",
            $res['output']
        );
    }

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/test';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { return $this->allow(); }
};
echo \Core\Checkpoint::run([$mw], fn() => 'ALLOWED_OK');
PHP);
    $assert(str_contains($res['output'], 'ALLOWED_OK'), 'Returning $this->allow() permits handler execution', $res['output']);

    // -----------------------------------------------------------------------
    // 2. Built-in Alias: throttle:max,decay (including _method spoofing defense)
    // -----------------------------------------------------------------------
    echo "\n2. Built-in Middleware: throttle\n";

    $uniqueIp = '198.51.100.' . random_int(10, 240);
    $uniquePath = '/api/mw-throttle-' . bin2hex(random_bytes(4));

    for ($i = 1; $i <= 3; $i++) {
        $spoof = ($i === 3) ? "\$_POST['_method'] = 'PUT';\n" : '';
        $res = $runIsolated(<<<PHP
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REQUEST_URI'] = '{$uniquePath}';
\$_SERVER['REMOTE_ADDR'] = '{$uniqueIp}';
{$spoof}anylink('{$uniquePath}', fn() => 'HIT_{$i}')->public()->middleware('throttle:2,60');
\Core\Router::dispatch();
PHP);
        if ($i <= 2) {
            $assert(str_contains($res['output'], "HIT_{$i}"), "throttle:2,60 allows request #{$i}", $res['output']);
        } else {
            $assert(
                !str_contains($res['output'], "HIT_{$i}") && str_contains($res['output'], '429'),
                "throttle:2,60 blocks request #3 with 429 (even with spoofed _method=PUT)",
                $res['output']
            );
        }
    }

    // -----------------------------------------------------------------------
    // 3. Built-in Alias: role:admin,editor
    // -----------------------------------------------------------------------
    echo "\n3. Built-in Middleware: role\n";

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/manage';
getlink('/api/manage', fn() => 'MANAGE_OK')->middleware('role:admin,editor');
\Core\Router::dispatch();
PHP);
    $assert(
        !str_contains($res['output'], 'MANAGE_OK') && str_contains($res['output'], '"status": 401'),
        'role:admin,editor rejects guest with 401 JSON',
        $res['output']
    );

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/manage';
getlink('/api/manage', fn() => 'MANAGE_OK')->middleware('role:');
\Core\Router::dispatch();
PHP);
    $assert(
        !str_contains($res['output'], 'MANAGE_OK') && str_contains($res['output'], '"status": 403'),
        'Empty role: specification fails closed with 403',
        $res['output']
    );

    $roleTestCode = function (string $role): string {
        return <<<PHP
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_SERVER['REQUEST_URI'] = '/api/manage';
\$user = new class('{$role}') {
    public int \$id = 77;
    public string \$role;
    public int \$is_active = 1;
    public function __construct(string \$role) { \$this->role = \$role; }
};
\$ref = new \ReflectionProperty(\Core\Auth::class, 'cachedUser');
\$ref->setValue(null, \$user);
getlink('/api/manage', fn() => 'MANAGE_OK')->middleware('role:admin,editor');
\Core\Router::dispatch();
PHP;
    };

    $res = $runIsolated($roleTestCode('viewer'));
    $assert(!str_contains($res['output'], 'MANAGE_OK') && str_contains($res['output'], '"status": 403'), 'role:admin,editor blocks viewer with 403', $res['output']);

    $res = $runIsolated($roleTestCode('editor'));
    $assert(str_contains($res['output'], 'MANAGE_OK'), 'role:admin,editor allows editor', $res['output']);

    $res = $runIsolated($roleTestCode('admin'));
    $assert(str_contains($res['output'], 'MANAGE_OK'), 'role:admin,editor allows admin', $res['output']);

    // -----------------------------------------------------------------------
    // 4. Built-in Alias: csrf (including spoofed _method=GET defense)
    // -----------------------------------------------------------------------
    echo "\n4. Built-in Middleware: csrf\n";

    $res = $runIsolated(<<<'PHP'
session_start();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/submit';
postlink('/api/submit', fn() => 'CSRF_OK')->public()->middleware('csrf');
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'CSRF_OK') && str_contains($res['output'], '419'), 'csrf rejects POST without token with 419', $res['output']);

    $res = $runIsolated(<<<'PHP'
session_start();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/submit';
$_POST['_method'] = 'GET';
postlink('/api/submit', fn() => 'CSRF_OK')->public()->middleware('csrf');
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'CSRF_OK') && str_contains($res['output'], '419'), 'csrf cannot be bypassed by spoofed _method=GET', $res['output']);

    $res = $runIsolated(<<<'PHP'
session_start();
$token = \Core\Security::csrfToken();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/submit';
$_POST['_token'] = $token;
postlink('/api/submit', fn() => 'CSRF_OK')->public()->middleware('csrf');
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'CSRF_OK'), 'csrf allows POST with valid token', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/read';
getlink('/api/read', fn() => 'GET_OK')->public()->middleware('csrf');
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'GET_OK'), 'csrf allows safe GET request', $res['output']);

    // -----------------------------------------------------------------------
    // 5. Built-in Alias: json & https
    // -----------------------------------------------------------------------
    echo "\n5. Built-in Middlewares: json & https\n";

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/data';
$_SERVER['CONTENT_TYPE'] = 'text/plain';
postlink('/api/data', fn() => 'JSON_OK')->public()->middleware('json');
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'JSON_OK') && str_contains($res['output'], '"status": 415'), 'json blocks non-JSON POST with 415', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/data';
$_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
postlink('/api/data', fn() => 'JSON_OK')->public()->middleware('json');
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'JSON_OK'), 'json allows application/json POST', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/data';
getlink('/api/data', fn() => 'JSON_GET_OK')->public()->middleware('json');
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'JSON_GET_OK'), 'json allows GET request without Content-Type', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/secure';
unset($_SERVER['HTTPS']);
getlink('/api/secure', fn() => 'HTTPS_OK')->public()->middleware('https');
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'HTTPS_OK') && str_contains($res['output'], '"status": 403'), 'https blocks plain HTTP request with 403', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/secure';
$_SERVER['HTTPS'] = 'on';
getlink('/api/secure', fn() => 'HTTPS_OK')->public()->middleware('https');
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'HTTPS_OK'), 'https allows HTTPS request', $res['output']);

    // -----------------------------------------------------------------------
    // 6. Custom Subclass Helpers (allowIps, requireMethod, requireAjax, after)
    // -----------------------------------------------------------------------
    echo "\n6. Custom Middleware Helpers & after()\n";

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/internal';
$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { $this->allowIps(['10.0.0.1']); return $this->allow(); }
};
getlink('/api/internal', fn() => 'INTERNAL_OK')->middleware($mw);
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'INTERNAL_OK') && str_contains($res['output'], '"status": 403'), 'allowIps blocks unlisted IP with 403', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/internal';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { $this->allowIps(['10.0.0.1']); return $this->allow(); }
};
getlink('/api/internal', fn() => 'INTERNAL_OK')->middleware($mw);
\Core\Router::dispatch();
PHP);
    $assert(str_contains($res['output'], 'INTERNAL_OK'), 'allowIps permits listed IP', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/action';
$_POST['_method'] = 'POST';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { $this->requireMethod('POST'); return $this->allow(); }
};
anylink('/api/action', fn() => 'ACTION_OK')->middleware($mw);
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'ACTION_OK') && str_contains($res['output'], '"status": 405'), 'requireMethod enforces real HTTP verb (405, ignores _method spoof)', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/ajax-only';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { $this->requireAjax(); return $this->allow(); }
};
getlink('/api/ajax-only', fn() => 'AJAX_OK')->middleware($mw);
\Core\Router::dispatch();
PHP);
    $assert(!str_contains($res['output'], 'AJAX_OK') && str_contains($res['output'], '"status": 403'), 'requireAjax blocks non-AJAX request with 403', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/after';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { return $this->allow(); }
    public function after(mixed $result): mixed { return is_string($result) ? $result . '_TAGGED' : $result; }
};
echo \Core\Checkpoint::run([$mw], fn() => 'BODY');
PHP);
    $assert(str_contains($res['output'], 'BODY_TAGGED'), 'after() transforms controller response', $res['output']);

    // -----------------------------------------------------------------------
    // 7. Global Igniter::middleware() Pipeline
    // -----------------------------------------------------------------------
    echo "\n7. Global Igniter::middleware() Pipeline\n";

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/global';
unset($_SERVER['HTTPS']);
\Core\Igniter::middleware('https');
$ref = new \ReflectionMethod(\Core\Igniter::class, 'runPipeline');
$ref->invoke(null, function () { echo 'DEST_RAN'; });
PHP);
    $assert(!str_contains($res['output'], 'DEST_RAN') && str_contains($res['output'], '"status": 403'), 'Igniter::middleware("https") blocks HTTP globally with 403', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/global';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { return $this->allow(); }
    public function after(mixed $result): mixed { echo '_AFTER'; return $result; }
};
\Core\Igniter::middleware($mw);
$ref = new \ReflectionMethod(\Core\Igniter::class, 'runPipeline');
$ref->invoke(null, function () { echo 'DEST'; });
PHP);
    $assert(str_contains($res['output'], 'DEST_AFTER'), 'Igniter::middleware($instance) runs handle() and after()', $res['output']);

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/global';
$mw = new class extends \Core\Middleware {
    public function handle(): mixed { return null; }
};
\Core\Igniter::middleware($mw);
$ref = new \ReflectionMethod(\Core\Igniter::class, 'runPipeline');
$ref->invoke(null, function () { echo 'DEST_RAN'; });
PHP);
    $assert(!str_contains($res['output'], 'DEST_RAN') && str_contains($res['output'], '"status": 403'), 'Igniter::middleware() fails closed on null return', $res['output']);

    // -----------------------------------------------------------------------
    // 8. Group Inheritance & Non-Bypassability
    // -----------------------------------------------------------------------
    echo "\n8. Route Groups & Non-Bypassable Middleware\n";

    $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/v2/secret';
grouplink(['prefix' => '/api/v2', 'middleware' => ['auth', 'throttle:5,60']], function () {
    getlink('/secret', fn() => 'GROUP_SECRET')->public();
});
\Core\Router::dispatch();
PHP);
    $assert(
        !str_contains($res['output'], 'GROUP_SECRET') && str_contains($res['output'], '"status": 401'),
        'Child ->public() cannot bypass inherited grouplink middleware',
        $res['output']
    );

    \Core\Router::reset();
    $route = getlink('/mw-policy-check', fn() => 'ok')->middleware('csrf');
    $assert($route->hasAccessPolicy(), 'Route with ->middleware(...) satisfies deny-by-default access policy');
    \Core\Router::reset();

    // -----------------------------------------------------------------------
    // 9. Resolver Security Guards
    // -----------------------------------------------------------------------
    echo "\n9. Checkpoint/Middleware Resolver Security\n";

    $threw = false;
    try {
        \Core\Checkpoint::resolve('../Core/App');
    } catch (\Throwable $e) {
        $threw = true;
    }
    $assert($threw, 'Resolver rejects path-traversal middleware names');

    $threw = false;
    try {
        \Core\Checkpoint::resolve(new \stdClass());
    } catch (\Throwable $e) {
        $threw = true;
    }
    $assert($threw, 'Resolver rejects objects not extending Core\\Checkpoint/Middleware');

    // -----------------------------------------------------------------------
    // 10. CLI Scaffolding: srin add middleware CheckApiKey
    // -----------------------------------------------------------------------
    echo "\n10. CLI Generator (srin add middleware)\n";

    if (file_exists($createdMiddlewareFile)) {
        @unlink($createdMiddlewareFile);
    }

    $cliOut = [];
    $cliCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SRIN_ROOT . '/srin') . ' add middleware CheckApiKey 2>&1', $cliOut, $cliCode);
    $cliText = implode("\n", $cliOut);
    $assert($cliCode === 0 && file_exists($createdMiddlewareFile), 'srin add middleware CheckApiKey creates Middleware/CheckApiKeyMiddleware.php', $cliText);

    if (file_exists($createdMiddlewareFile)) {
        $lintOut = [];
        $lintCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($createdMiddlewareFile) . ' 2>&1', $lintOut, $lintCode);
        $assert($lintCode === 0, 'Generated CheckApiKeyMiddleware.php passes php -l', implode("\n", $lintOut));

        $res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/cli-mw';
getlink('/api/cli-mw', fn() => 'CLI_MW_OK')->middleware('checkApiKey');
\Core\Router::dispatch();
PHP);
        $assert(str_contains($res['output'], 'CLI_MW_OK'), 'Generated middleware resolves via alias "checkApiKey"', $res['output']);
    }

    // -----------------------------------------------------------------------
    // 11. Security Boundaries (.htaccess, Autoloaders, Upload Root Blocking)
    // -----------------------------------------------------------------------
    echo "\n11. Infrastructure Security Boundaries\n";

    $htaccess = (string) file_get_contents(SRIN_ROOT . '/.htaccess');
    $assert(str_contains($htaccess, 'Middleware/'), '.htaccess blocks direct HTTP access to Middleware/');

    $composer = (string) file_get_contents(SRIN_ROOT . '/composer.json');
    $assert(str_contains($composer, '"Middleware\\\\": "Middleware/"'), 'composer.json registers Middleware\\ PSR-4 namespace');

    $indexPhp = (string) file_get_contents(SRIN_ROOT . '/index.php');
    $assert(str_contains($indexPhp, "'Middleware\\\\'"), 'index.php fallback autoloader registers Middleware\\ namespace');

    $baseController = (string) file_get_contents(SRIN_ROOT . '/system/Core/BaseController.php');
    $assert(str_contains($baseController, "'middleware'"), 'BaseController blocks uploads into Middleware/');

    echo "\n--------------------------------------------------\n";
    echo "Middleware Test Results: {$passed} passed, {$failed} failed\n";
    echo "--------------------------------------------------\n\n";
} finally {
    // Clean up scaffolded test middleware file
    if (file_exists($createdMiddlewareFile)) {
        @unlink($createdMiddlewareFile);
    }

    // Clean up temp session dir
    if (is_dir($sessDir)) {
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($sessDir);
    }

    // Clean up any rate-limit cache files created during test
    if (is_dir($rateDir)) {
        foreach (glob($rateDir . '/*') ?: [] as $f) {
            if (!isset($existingRateFiles[$f])) {
                @unlink($f);
            }
        }
    }
}

exit($failed > 0 ? 1 : 0);
