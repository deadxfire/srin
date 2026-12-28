<?php

/**
 * ============================================================================
 * Srin Engine - Object-Level Authorization (BOLA/IDOR) & Cross-Account Tests
 * ============================================================================
 * Run via CLI: php tests/ObjectLevelAuthTest.php
 *
 * Uses a real temporary SQLite database with two regular accounts (A & B),
 * an admin account, a deactivated account, orders, documents, and orphan
 * rows (user_id = NULL) to prove strict cross-account isolation end-to-end.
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

$testDb = sys_get_temp_dir() . '/srin_ola_test_' . getmypid() . '.sqlite';
$sessDir = sys_get_temp_dir() . '/srin_ola_sess_' . getmypid();
if (!is_dir($sessDir)) {
    @mkdir($sessDir, 0700, true);
}

$q = var_export($testDb, true);
$setupDbCode = <<<PHP
\$_ENV['DB_CONNECTION'] = 'sqlite';
\$_ENV['DB_DATABASE'] = {$q};
\$_SERVER['DB_CONNECTION'] = 'sqlite';
\$_SERVER['DB_DATABASE'] = {$q};
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . {$q});

class TestOrder extends \Core\Model {
    protected static string \$table = 'orders';
    protected static string \$ownerColumn = 'user_id';
    protected array \$fillable = ['user_id', 'item', 'total', 'status'];
    public bool \$timestamps = false;
}

class TestDocument extends \Core\Model {
    protected static string \$table = 'documents';
    protected static string \$ownerColumn = 'owner_id';
    protected array \$fillable = ['owner_id', 'title', 'content'];
    public bool \$timestamps = false;
}
PHP;

// Initialize schema and seed isolated test data
$initDb = function () use ($testDb): void {
    @unlink($testDb);
    $pdo = new PDO("sqlite:{$testDb}");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "user",
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT,
            updated_at TEXT
        );
        CREATE TABLE orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NULL,
            item TEXT NOT NULL,
            total INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT "pending"
        );
        CREATE TABLE documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id INTEGER NULL,
            title TEXT NOT NULL,
            content TEXT NOT NULL
        );
    ');

    $hash = password_hash('SecretPass123!', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO users (id, name, email, password, role, is_active) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([1, 'Alice', 'alice@example.com', $hash, 'user', 1]);
    $stmt->execute([2, 'Bob', 'bob@example.com', $hash, 'user', 1]);
    $stmt->execute([3, 'Disabled', 'disabled@example.com', $hash, 'user', 0]);
    $stmt->execute([99, 'Admin', 'admin@example.com', $hash, 'admin', 1]);

    $pdo->exec("
        INSERT INTO orders (id, user_id, item, total, status) VALUES
            (101, 1, 'Alice Laptop', 1200, 'paid'),
            (102, 1, 'Alice Mouse', 40, 'pending'),
            (201, 2, 'Bob Server', 4500, 'paid'),
            (301, 3, 'Disabled Order', 99, 'pending'),
            (999, NULL, 'Orphan Order', 777, 'secret');

        INSERT INTO documents (id, owner_id, title, content) VALUES
            (11, 1, 'Alice Tax Return', 'ALICE_SECRET_DOC'),
            (22, 2, 'Bob Contract', 'BOB_SECRET_DOC'),
            (99, NULL, 'Orphan Internal Memo', 'ORPHAN_SECRET_DOC');
    ");
};

$runIsolated = function (string $code) use ($sessDir, $setupDbCode): array {
    $bootstrap = "<?php\n"
        . "define('SRIN_SECURE', true);\n"
        . "ini_set('session.save_path', " . var_export($sessDir, true) . ");\n"
        . "ini_set('session.use_cookies', '0');\n"
        . "require " . var_export(SRIN_ROOT . '/system/Others/autoload.php', true) . ";\n"
        . $setupDbCode . "\n"
        . "\\Core\\Auth::useModel(\\Model\\Account::class);\n";

    $tmp = tempnam(sys_get_temp_dir(), 'srin_ola_case_');
    file_put_contents($tmp, $bootstrap . $code);

    $output = [];
    $exitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $output, $exitCode);
    @unlink($tmp);

    return ['code' => $exitCode, 'output' => implode("\n", $output)];
};

echo "\n=== Srin Engine Object-Level Authorization & Cross-Account Isolation Suite ===\n\n";

$initDb();

// ---------------------------------------------------------------------------
// 1. Account A reading own vs Account B's resources via API endpoints
// ---------------------------------------------------------------------------
echo "1. Cross-Account Read Isolation (Users, Orders, Documents)\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/orders/101';
getlink('/api/orders/{id}', function ($id) {
    $order = TestOrder::findOwnedOrFail($id);
    json(['item' => $order->item]);
})->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(str_contains($res['output'], 'Alice Laptop'), 'Alice can read her own order (101)', $res['output']);

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/orders/201';
getlink('/api/orders/{id}', function ($id) {
    $order = TestOrder::findOwnedOrFail($id);
    echo 'LEAKED:' . $order->item;
})->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'Bob Server'), 'Alice CANNOT read Bob\'s order (201)');
$assert(str_contains($res['output'], '"status": 403'), 'Alice receives 403 Forbidden reading Bob\'s order', $res['output']);

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/documents/22';
getlink('/api/documents/{id}', function ($id) {
    $ctrl = new class extends \Core\BaseController {
        public function show($docId): void {
            $doc = $this->findOwnedOrFail(TestDocument::class, $docId);
            echo 'LEAKED:' . $doc->content;
        }
    };
    $ctrl->show($id);
})->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'BOB_SECRET_DOC'), 'Alice CANNOT read Bob\'s document (22) via BaseController::findOwnedOrFail');
$assert(str_contains($res['output'], '"status": 403'), 'Alice receives 403 Forbidden reading Bob\'s document', $res['output']);

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/users/2';
getlink('/api/users/{id}', function ($id) {
    $acc = \Model\Account::findOwnedOrFail($id);
    echo 'LEAKED:' . $acc->email;
})->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(!str_contains($res['output'], 'bob@example.com'), 'Alice CANNOT read Bob\'s account profile (self-ownership)');
$assert(str_contains($res['output'], '"status": 403'), 'Alice receives 403 Forbidden reading Bob\'s profile', $res['output']);

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/users/1';
getlink('/api/users/{id}', function ($id) {
    $acc = \Model\Account::findOwnedOrFail($id);
    json(['email' => $acc->email]);
})->checkpoint('auth');
\Core\Router::dispatch();
PHP);
$assert(str_contains($res['output'], 'alice@example.com'), 'Alice CAN read her own account profile', $res['output']);

// ---------------------------------------------------------------------------
// 2. Listing queries strictly isolate tenant rows & never leak orphan rows
// ---------------------------------------------------------------------------
echo "\n2. Collection Scoping & Orphan (NULL Owner) Isolation\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$orders = TestOrder::forUser()->get();
$docs = TestDocument::forUser()->get();
echo json_encode([
    'order_ids' => array_map(fn($o) => (int) $o->id, $orders),
    'doc_ids'   => array_map(fn($d) => (int) $d->id, $docs),
]);
PHP);
$data = json_decode(trim($res['output']), true);
$assert(($data['order_ids'] ?? null) === [101, 102], 'Order::forUser() returns ONLY Alice\'s orders [101, 102]', $res['output']);
$assert(($data['doc_ids'] ?? null) === [11], 'Document::forUser() returns ONLY Alice\'s documents [11]', $res['output']);

$res = $runIsolated(<<<'PHP'
// Unauthenticated guest — MUST NOT match orphan rows with user_id IS NULL!
$orders = TestOrder::forUser()->get();
$byNull = TestOrder::query()->ownedBy(null)->get();
$byEmpty = TestOrder::query()->ownedBy('   ')->get();
$byArray = TestDocument::query()->ownedBy([1, 2], 'owner_id')->get();
echo json_encode([
    'forUser' => count($orders),
    'null'    => count($byNull),
    'empty'   => count($byEmpty),
    'array'   => count($byArray),
]);
PHP);
$data = json_decode(trim($res['output']), true);
$assert(($data['forUser'] ?? -1) === 0, 'Guest Order::forUser() returns 0 rows (no orphan leak)', $res['output']);
$assert(($data['null'] ?? -1) === 0, 'ownedBy(null) returns 0 rows (does not translate to IS NULL)', $res['output']);
$assert(($data['empty'] ?? -1) === 0, 'ownedBy("   ") returns 0 rows', $res['output']);
$assert(($data['array'] ?? -1) === 0, 'ownedBy(array) fails closed with 0 rows', $res['output']);

// ---------------------------------------------------------------------------
// 3. Cross-account update, delete & ownership-transfer prevention
// ---------------------------------------------------------------------------
echo "\n3. Cross-Account Write/Delete & Ownership Transfer Prevention\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice tries to mutate Bob's order & doc and reassign her own order
$updatedBob = TestOrder::modifyOwned(201, ['item' => 'HACKED_BY_ALICE', 'total' => 0]);
$deletedBobDoc = TestDocument::destroyOwned(22);
$deletedOrphan = TestOrder::destroyOwned(999);
$updatedAliceTransfer = TestOrder::modifyOwned(101, ['user_id' => 2, 'item' => 'Alice Laptop Pro']);

// Verify Bob's records untouched & Alice's order NOT transferred to Bob
$bobOrder = TestOrder::find(201);
$bobDoc = TestDocument::find(22);
$orphan = TestOrder::find(999);
$aliceOrder = TestOrder::find(101);

echo json_encode([
    'updatedBob'          => $updatedBob,
    'deletedBobDoc'       => $deletedBobDoc,
    'deletedOrphan'       => $deletedOrphan,
    'updatedAliceTransfer'=> $updatedAliceTransfer,
    'bobOrderItem'        => $bobOrder?->item,
    'bobDocExists'        => $bobDoc !== null,
    'orphanExists'        => $orphan !== null,
    'aliceOrderOwner'     => (int) ($aliceOrder?->user_id ?? 0),
    'aliceOrderItem'      => $aliceOrder?->item,
]);
PHP);
$data = json_decode(trim($res['output']), true);
$assert(($data['updatedBob'] ?? true) === false && ($data['bobOrderItem'] ?? '') === 'Bob Server', 'Alice CANNOT modify Bob\'s order', $res['output']);
$assert(($data['deletedBobDoc'] ?? true) === false && ($data['bobDocExists'] ?? false) === true, 'Alice CANNOT delete Bob\'s document', $res['output']);
$assert(($data['deletedOrphan'] ?? true) === false && ($data['orphanExists'] ?? false) === true, 'Alice CANNOT delete orphan record (NULL owner)', $res['output']);
$assert(($data['updatedAliceTransfer'] ?? false) === true && ($data['aliceOrderOwner'] ?? 0) === 1 && ($data['aliceOrderItem'] ?? '') === 'Alice Laptop Pro', 'modifyOwned() updates Alice\'s item while blocking user_id ownership transfer', $res['output']);

// ---------------------------------------------------------------------------
// 4. Orphan record read protection, missing record 404, unauth 401
// ---------------------------------------------------------------------------
echo "\n4. Orphan Record, Non-Existent ID & Unauthenticated Handling\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_URI'] = '/api/orders/999';
TestOrder::findOwnedOrFail(999);
PHP);
$assert(str_contains($res['output'], '"status": 403'), 'Alice CANNOT read orphan order with NULL user_id (403)', $res['output']);

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 1; // Alice
$_SERVER['REQUEST_URI'] = '/api/orders/999999';
TestOrder::findOwnedOrFail(999999);
PHP);
$assert(str_contains($res['output'], '"status": 404'), 'Non-existent order ID returns 404 Not Found', $res['output']);

$res = $runIsolated(<<<'PHP'
$_SERVER['REQUEST_URI'] = '/api/orders/101';
TestOrder::findOwnedOrFail(101);
PHP);
$assert(str_contains($res['output'], '"status": 401'), 'Unauthenticated findOwnedOrFail() returns 401 Unauthorized', $res['output']);

// ---------------------------------------------------------------------------
// 5. Admin least-privilege default & explicit opt-in
// ---------------------------------------------------------------------------
echo "\n5. Administrator Least-Privilege Default vs Explicit Opt-In\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 99; // Admin
$_SERVER['REQUEST_URI'] = '/api/orders/201';
$deniedByDefault = TestOrder::findOwned(201); // allowAdmin defaults to false
$allowedExplicit = TestOrder::findOwned(201, null, null, true); // explicit allowAdmin = true
echo json_encode([
    'deniedByDefault' => $deniedByDefault === null,
    'allowedExplicit' => $allowedExplicit?->item === 'Bob Server',
]);
PHP);
$data = json_decode(trim($res['output']), true);
$assert(($data['deniedByDefault'] ?? false) === true, 'findOwned() denies even admin when allowAdmin is false (least privilege)', $res['output']);
$assert(($data['allowedExplicit'] ?? false) === true, 'findOwned() allows admin when allowAdmin is explicitly true', $res['output']);

// ---------------------------------------------------------------------------
// 6. Deactivated user cannot access even their own prior records
// ---------------------------------------------------------------------------
echo "\n6. Deactivated Account Self-Access Revocation\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 3; // Disabled user owning order 301
$_SERVER['REQUEST_URI'] = '/api/orders/301';
$list = TestOrder::forUser()->get();
echo 'COUNT=' . count($list) . "\n";
TestOrder::findOwnedOrFail(301);
PHP);
$assert(str_contains($res['output'], 'COUNT=0'), 'Deactivated user gets 0 rows from forUser()', $res['output']);
$assert(str_contains($res['output'], '"status": 401'), 'Deactivated user receives 401 on findOwnedOrFail(ownOrder)', $res['output']);

// ---------------------------------------------------------------------------
// 7. Privilege escalation via Account::modifyOwned() blocked
// ---------------------------------------------------------------------------
echo "\n7. Account Privilege Escalation Prevention\n";

$res = $runIsolated(<<<'PHP'
session_start();
$_SESSION['_srin_auth_id'] = 2; // Bob tries to elevate role & activate disabled flag
\Model\Account::modifyOwned(2, ['name' => 'Bob Updated', 'role' => 'admin', 'is_active' => 1, 'id' => 1]);
$bob = \Model\Account::find(2);
echo json_encode(['name' => $bob?->name, 'role' => $bob?->role, 'id' => (int) $bob?->id]);
PHP);
$data = json_decode(trim($res['output']), true);
$assert(
    ($data['name'] ?? '') === 'Bob Updated' && ($data['role'] ?? '') === 'user' && ($data['id'] ?? 0) === 2,
    'Account::modifyOwned() updates name while blocking role and id escalation',
    $res['output']
);

// Cleanup temp DB and session directory
@unlink($testDb);
if (is_dir($sessDir)) {
    array_map('unlink', glob($sessDir . '/*') ?: []);
    @rmdir($sessDir);
}

echo "\n------------------------------------------------------------\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "------------------------------------------------------------\n\n";

exit($failed > 0 ? 1 : 0);
