<?php

/**
 * ============================================================================
 * Srin Engine - Broken Access Control & Deny-by-Default Regression Tests
 * ============================================================================
 * Run via CLI: php tests/AccessControlTest.php
 *
 * Tests real production code paths (Router, Route, Checkpoint, Auth,
 * AuthCheckpoint, AdminCheckpoint, GuestCheckpoint, BaseController, Model,
 * Request, and Routes/link.php). Isolated subprocesses capture real exit/HTTP
 * status behavior for unauthorized requests without introducing test hooks.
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

/**
 * Execute an isolated PHP snippet and return ['code' => int, 'output' => string].
 */
$runIsolated = function (string $code): array {
    $sessDir = sys_get_temp_dir() . '/srin_acl_sess_' . getmypid();
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    $bootstrap = "<?php\n"
        . "define('SRIN_SECURE', true);\n"
        . "ini_set('session.save_path', " . var_export($sessDir, true) . ");\n"
        . "ini_set('session.use_cookies', '0');\n"
        . "require " . var_export(SRIN_ROOT . '/system/Others/autoload.php', true) . ";\n";
    $tmp = tempnam(sys_get_temp_dir(), 'srin_acl_test_');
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

echo "\n=== Srin Engine Access Control Regression Suite ===\n\n";

// ---------------------------------------------------------------------------
// 1. Routes/link.php Audit: every active route declares explicit access policy
// ---------------------------------------------------------------------------
echo "1. Route Access Policy Audit (Routes/link.php)\n";
\Core\Router::reset();
require SRIN_ROOT . '/Routes/link.php';
$registered = \Core\Router::getRoutes();
$assert(!empty($registered), 'Routes/link.php registers at least one route');
foreach ($registered as $r) {
    $assert(
        $r->hasAccessPolicy(),
        "Route [{$r->getMethod()} {$r->getPath()}] declares explicit access policy"
    );
}
\Core\Router::reset();

// ---------------------------------------------------------------------------
// 2. Deny-by-default blocks routes without ->public() / ->checkpoint() / ->role()
// ---------------------------------------------------------------------------
echo "\n2. Deny-by-Default Route Enforcement\n";

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/secret';
getlink('/api/secret', function () {
    echo 'LEAKED_SECRET_DATA';
});
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'LEAKED_SECRET_DATA'), 'Unconfigured API route handler never executes');
$assert(str_contains($res['output'], '"status": 403'), 'Unconfigured API route returns JSON 403', $res['output']);

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/internal-page';
getlink('/internal-page', function () {
    echo 'LEAKED_INTERNAL_PAGE';
});
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'LEAKED_INTERNAL_PAGE'), 'Unconfigured web route handler never executes');
$assert(str_contains($res['output'], '403'), 'Unconfigured web route renders 403 Forbidden', $res['output']);

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/public-ping';
getlink('/api/public-ping', function () {
    echo 'PUBLIC_OK';
})->public();
\Core\Router::dispatch();
PHP);
$assert(str_contains($res['output'], 'PUBLIC_OK'), 'Explicitly ->public() route allows anonymous access', $res['output']);

// ---------------------------------------------------------------------------
// 3. Group checkpoints cannot be bypassed by child ->public()
// ---------------------------------------------------------------------------
echo "\n3. Route Group Inheritance & Non-Bypassability\n";

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/admin/users';
grouplink(['prefix' => '/api/admin', 'checkpoint' => ['auth', 'admin']], function () {
    getlink('/users', function () {
        echo 'ADMIN_USERS_LEAKED';
    })->public();
});
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'ADMIN_USERS_LEAKED'), 'Child ->public() cannot bypass inherited group checkpoints');
$assert(str_contains($res['output'], '"status": 401'), 'Unauthenticated request to admin API group returns 401 JSON', $res['output']);

// ---------------------------------------------------------------------------
// 4. AuthCheckpoint blocks guests & deactivated accounts
// ---------------------------------------------------------------------------
echo "\n4. AuthCheckpoint Server-Side Enforcement\n";

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/profile';
getlink('/api/profile', fn() => 'PROFILE_LEAKED')->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'PROFILE_LEAKED'), 'Guest blocked from auth-protected API endpoint');
$assert(str_contains($res['output'], '"status": 401'), 'Guest receives HTTP 401 JSON on auth-protected API endpoint', $res['output']);

$res = $runIsolated(<<<'PHP'
class InactiveUserModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'user';
        $u->is_active = 0;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 42;
\Core\Auth::useModel(InactiveUserModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/profile';
getlink('/api/profile', fn() => 'DEACTIVATED_LEAKED')->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'DEACTIVATED_LEAKED'), 'Deactivated user with valid session blocked by AuthCheckpoint');
$assert(str_contains($res['output'], '"status": 401'), 'Deactivated user receives 401 JSON', $res['output']);

// ---------------------------------------------------------------------------
// 5. AdminCheckpoint blocks guests, standard users, missing roles & inactive admins
// ---------------------------------------------------------------------------
echo "\n5. AdminCheckpoint Authorization Enforcement\n";

$res = $runIsolated(<<<'PHP'
class RegularUserModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'user';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 7;
\Core\Auth::useModel(RegularUserModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/admin/settings';
getlink('/api/admin/settings', fn() => 'ADMIN_SETTINGS_LEAKED')->checkpoint(['auth', 'admin']);
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'ADMIN_SETTINGS_LEAKED'), 'Regular user blocked from admin endpoint');
$assert(str_contains($res['output'], '"status": 403'), 'Regular user receives 403 Forbidden JSON on admin endpoint', $res['output']);

$res = $runIsolated(<<<'PHP'
class NoRoleUserModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 8;
\Core\Auth::useModel(NoRoleUserModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/admin/settings';
getlink('/api/admin/settings', fn() => 'NOROLE_LEAKED')->checkpoint('admin');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'NOROLE_LEAKED'), 'User without role fails closed on AdminCheckpoint');
$assert(str_contains($res['output'], '"status": 403'), 'User without role receives 403 Forbidden', $res['output']);

$res = $runIsolated(<<<'PHP'
class ActiveAdminModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'ADMIN';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 1;
\Core\Auth::useModel(ActiveAdminModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/admin/settings';
getlink('/api/admin/settings', fn() => 'ADMIN_ACCESS_GRANTED')->checkpoint(['auth', 'admin']);
\Core\Router::dispatch();
PHP);
$assert(str_contains($res['output'], 'ADMIN_ACCESS_GRANTED'), 'Active admin granted access to admin endpoint', $res['output']);

$res = $runIsolated(<<<'PHP'
class InactiveAdminModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'admin';
        $u->is_active = 0;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 2;
\Core\Auth::useModel(InactiveAdminModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/admin/settings';
getlink('/api/admin/settings', fn() => 'INACTIVE_ADMIN_LEAKED')->checkpoint('admin');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'INACTIVE_ADMIN_LEAKED'), 'Deactivated admin blocked from admin endpoint');

// ---------------------------------------------------------------------------
// 6. Route ->role() RBAC enforcement
// ---------------------------------------------------------------------------
echo "\n6. Route ->role() Server-Side RBAC\n";

$res = $runIsolated(<<<'PHP'
class ViewerModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'viewer';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 12;
\Core\Auth::useModel(ViewerModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/editor/posts';
getlink('/api/editor/posts', fn() => 'EDITOR_POSTS_LEAKED')->role(['admin', 'editor']);
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'EDITOR_POSTS_LEAKED'), 'Viewer blocked from editor/admin route');
$assert(str_contains($res['output'], '"status": 403'), 'Viewer receives 403 Forbidden JSON', $res['output']);

$res = $runIsolated(<<<'PHP'
class EditorModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'editor';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 13;
\Core\Auth::useModel(EditorModel::class);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/editor/posts';
getlink('/api/editor/posts', fn() => 'EDITOR_ACCESS_OK')->role(['admin', 'editor']);
\Core\Router::dispatch();
PHP);
$assert(str_contains($res['output'], 'EDITOR_ACCESS_OK'), 'Editor granted access to editor/admin route', $res['output']);

// ---------------------------------------------------------------------------
// 7. Checkpoint::run() fail-closed on non-boolean-true return values
// ---------------------------------------------------------------------------
echo "\n7. Checkpoint Fail-Closed Return Value Enforcement\n";

$res = $runIsolated(<<<'PHP'
class SloppyStringCheckpoint extends \Core\Checkpoint {
    public function enter(): mixed { return 'truthy-string-should-fail-closed'; }
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/sloppy';
getlink('/api/sloppy', fn() => 'SLOPPY_BYPASS_LEAKED')->checkpoint(SloppyStringCheckpoint::class);
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'SLOPPY_BYPASS_LEAKED'), 'Non-true checkpoint return never executes handler');
$assert(str_contains($res['output'], '"status": 403'), 'Non-true checkpoint return fails closed with 403', $res['output']);

$res = $runIsolated(<<<'PHP'
class NullCheckpoint extends \Core\Checkpoint {
    public function enter(): mixed { return null; }
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/nullcp';
getlink('/api/nullcp', fn() => 'NULL_BYPASS_LEAKED')->checkpoint(NullCheckpoint::class);
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'NULL_BYPASS_LEAKED'), 'Null checkpoint return fails closed');

// ---------------------------------------------------------------------------
// 8. BaseController IDOR Protection (authorizeOwner) & authorize()
// ---------------------------------------------------------------------------
echo "\n8. BaseController IDOR & Authorization Helpers\n";

$res = $runIsolated(<<<'PHP'
class OwnerUserModel {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'user';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 10;
\Core\Auth::useModel(OwnerUserModel::class);
$_SERVER['REQUEST_URI'] = '/api/docs/99';
$ctrl = new class extends \Core\BaseController {
    public function viewOther(): void {
        $this->authorizeOwner(['user_id' => 99]);
        echo 'IDOR_LEAKED';
    }
};
$ctrl->viewOther();
PHP);
$assert(!str_contains($res['output'], 'IDOR_LEAKED'), 'authorizeOwner() blocks access to another user resource (IDOR)');
$assert(str_contains($res['output'], '"status": 403'), 'authorizeOwner() returns 403 Forbidden JSON', $res['output']);

$res = $runIsolated(<<<'PHP'
class OwnerUserModel2 {
    public static function find($id) {
        $u = new stdClass();
        $u->id = $id;
        $u->role = 'user';
        $u->is_active = 1;
        return $u;
    }
}
session_start();
$_SESSION['_srin_auth_id'] = 10;
\Core\Auth::useModel(OwnerUserModel2::class);
$ctrl = new class extends \Core\BaseController {
    public function viewOwn(): void {
        $this->authorizeOwner(['user_id' => 10]);
        echo 'OWNER_OK';
    }
};
$ctrl->viewOwn();
PHP);
$assert(str_contains($res['output'], 'OWNER_OK'), 'authorizeOwner() allows actual resource owner', $res['output']);

// ---------------------------------------------------------------------------
// 9. Auth::attempt() credential hygiene & tampered session handling
// ---------------------------------------------------------------------------
echo "\n9. Authentication Edge Cases & CSRF Hygiene\n";

$assert(\Core\Auth::attempt([]) === false, 'Auth::attempt() rejects empty credentials array');
$assert(\Core\Auth::attempt(['password' => 'secret']) === false, 'Auth::attempt() rejects password-only array (prevents matching row #1)');
$assert(\Core\Auth::attempt(['email' => null, 'password' => 'secret']) === false, 'Auth::attempt() rejects null identifier');
$assert(\Core\Auth::attempt(['email' => '', 'password' => 'secret']) === false, 'Auth::attempt() rejects empty email');
$assert(\Core\Auth::attempt(['bad;col' => 'a', 'password' => 'secret']) === false, 'Auth::attempt() rejects invalid column identifier');

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = ['tampered' => true];
$user = \Core\Auth::user();
echo $user === null ? 'TAMPERED_REJECTED' : 'TAMPERED_ACCEPTED';
PHP);
$assert(str_contains($res['output'], 'TAMPERED_REJECTED'), 'Auth::user() rejects non-scalar tampered session ID');

// ---------------------------------------------------------------------------
// 10. URI normalization, route regex escaping, and Model mass-assignment protection
// ---------------------------------------------------------------------------
echo "\n10. URI Normalization, Route Regex & Model Privilege Protection\n";

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '//admin//users?foo=1';
$assert(\Core\Request::uri() === '/admin/users', 'Request::uri() collapses duplicate slashes');

$_SERVER['REQUEST_URI'] = '/%61dmin/settings';
$assert(\Core\Request::uri() === '/admin/settings', 'Request::uri() decodes percent-encoded path segments');

$_SERVER['REQUEST_URI'] = '/admin%00/settings';
$assert(\Core\Request::uri() === '/', 'Request::uri() rejects NUL bytes safely');

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/adminXjson';
getlink('/admin.json', fn() => 'REGEX_BYPASS_LEAKED')->public();
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'REGEX_BYPASS_LEAKED'), 'Static dot in route path is escaped (does not match arbitrary char)');
$assert(str_contains($res['output'], '404'), 'Mismatched route path returns 404', $res['output']);

$unrestrictedModel = new class extends \Core\Model {
    protected static string $table = 'items';
};
$assert(!$unrestrictedModel->isFillable('role'), 'Model without $fillable blocks mass assignment of role');
$assert(!$unrestrictedModel->isFillable('is_admin'), 'Model without $fillable blocks mass assignment of is_admin');
$assert(!$unrestrictedModel->isFillable('permissions'), 'Model without $fillable blocks mass assignment of permissions');
$assert(!$unrestrictedModel->isFillable('is_active'), 'Model without $fillable blocks mass assignment of is_active');
$assert($unrestrictedModel->isFillable('title'), 'Model without $fillable still allows safe fields like title');

// ---------------------------------------------------------------------------
// 11. CSRF enforcement on method-spoofed cross-site POST (_method=PUT)
// ---------------------------------------------------------------------------
echo "\n11. CSRF Protection Against HTTP Method Spoofing\n";

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/account';
$_POST = ['_method' => 'PUT', 'name' => 'Mallory'];
$ctrl = new class extends \Core\BaseController {
    public function update(): void {
        $this->guard(['name' => 'required']);
        echo 'CSRF_BYPASSED';
    }
};
$ctrl->update();
PHP);
$assert(!str_contains($res['output'], 'CSRF_BYPASSED'), 'guard() enforces CSRF on POST spoofing _method=PUT');
$assert(str_contains($res['output'], '"status": 419'), 'guard() returns 419 on missing CSRF token', $res['output']);

// ---------------------------------------------------------------------------
// 12. Router rejects non-public controller methods
// ---------------------------------------------------------------------------
echo "\n12. Controller Method Visibility Enforcement\n";

$res = $runIsolated(<<<'PHP'
class SecretMethodController extends \Core\BaseController {
    protected function internalHelper(): string { return 'INTERNAL_LEAKED'; }
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/internal';
getlink('/api/internal', [SecretMethodController::class, 'internalHelper'])->public();
try {
    \Core\Router::dispatch();
} catch (\Throwable $e) {
    echo 'BLOCKED_NON_PUBLIC';
}
PHP);
$assert(str_contains($res['output'], 'BLOCKED_NON_PUBLIC'), 'Router refuses to dispatch protected/private controller methods');

echo "\n------------------------------------------------------------\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "------------------------------------------------------------\n\n";

$sessCleanup = sys_get_temp_dir() . '/srin_acl_sess_' . getmypid();
if (is_dir($sessCleanup)) {
    array_map('unlink', glob($sessCleanup . '/*') ?: []);
    @rmdir($sessCleanup);
}

exit($failed > 0 ? 1 : 0);
