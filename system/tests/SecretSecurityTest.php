<?php

/**
 * ============================================================================
 * Srin Engine - Secret Scanning, Log Redaction & Env Hygiene Tests
 * ============================================================================
 * Run via CLI: php tests/SecretSecurityTest.php
 *
 * NOTE: All test credential shapes are constructed dynamically at runtime so
 * this file never contains literal secret strings that trigger scanners.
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

echo "\n=== Srin Engine Secret Security & Env Hygiene Suite ===\n\n";

// ---------------------------------------------------------------------------
// 1. Log Secret Redaction (Core\Log)
// ---------------------------------------------------------------------------
echo "1. Automatic Log Secret Redaction\n";

$fakeAws = 'AKIA' . 'IOSFODNN7EXAMPLE';
$fakeGh = 'ghp_' . str_repeat('A1b2', 9);
$fakeB64 = 'base64:' . base64_encode(str_repeat('K', 32));
$fakeBearer = 'Bearer ' . str_repeat('z9', 15);
$fakeDsn = 'mysql://' . 'appuser:SuperHidden99@db.internal:3306/app';
$fakePrivKey = '-----BEGIN ' . 'PRIVATE KEY-----' . "\nMIIFAKE\n" . '-----END ' . 'PRIVATE KEY-----';

$redactedMsg = \Core\Log::redactText("auth failed {$fakeAws} {$fakeGh} {$fakeB64} {$fakeBearer} {$fakeDsn}");
$assert(!str_contains($redactedMsg, $fakeAws), 'redactText() masks AWS access key IDs');
$assert(!str_contains($redactedMsg, $fakeGh), 'redactText() masks GitHub tokens');
$assert(!str_contains($redactedMsg, $fakeB64), 'redactText() masks base64 APP_KEY values');
$assert(!str_contains($redactedMsg, str_repeat('z9', 15)), 'redactText() masks Bearer tokens');
$assert(!str_contains($redactedMsg, 'SuperHidden99'), 'redactText() masks DSN connection passwords');

$redactedKey = \Core\Log::redactText($fakePrivKey);
$assert(!str_contains($redactedKey, 'MIIFAKE'), 'redactText() masks PEM private key blocks');

$ctx = \Core\Log::redactContext([
    'user_id' => 42,
    'password' => 'MyPlainPassword!',
    'nested' => [
        'api_key' => 'secret-api-value',
        'authorization' => 'Bearer abcdef',
        'safe_field' => 'hello',
    ],
]);
$assert($ctx['user_id'] === 42, 'redactContext() preserves non-sensitive fields');
$assert($ctx['password'] === '[REDACTED]', 'redactContext() redacts password key');
$assert($ctx['nested']['api_key'] === '[REDACTED]', 'redactContext() redacts nested api_key');
$assert($ctx['nested']['authorization'] === '[REDACTED]', 'redactContext() redacts nested authorization');
$assert($ctx['nested']['safe_field'] === 'hello', 'redactContext() preserves nested safe fields');

// ---------------------------------------------------------------------------
// 2. Hardened .env Loader (Core\App::loadEnv)
// ---------------------------------------------------------------------------
echo "\n2. Hardened Environment Loader (Core\\App::loadEnv)\n";

$tmpEnv = tempnam(sys_get_temp_dir(), 'srin_env_');
$testPrefix = 'SRIN_SECRETS_TEST_' . bin2hex(random_bytes(3)) . '_';
file_put_contents($tmpEnv, implode("\n", [
    '# comment',
    "export {$testPrefix}EXPORTED=yes",
    "{$testPrefix}INLINE=alpha # trailing comment",
    "{$testPrefix}QUOTED=\"keep # hash\"",
    "INVALID-KEY=should_not_load",
    "1BADKEY=should_not_load",
    "{$testPrefix}EXISTING=from_file",
]));
$_ENV["{$testPrefix}EXISTING"] = 'from_server';
$_SERVER["{$testPrefix}EXISTING"] = 'from_server';

\Core\App::loadEnv($tmpEnv);
@unlink($tmpEnv);

$assert(($_ENV["{$testPrefix}EXPORTED"] ?? null) === 'yes', 'loadEnv() supports export KEY=VAL syntax');
$assert(($_ENV["{$testPrefix}INLINE"] ?? null) === 'alpha', 'loadEnv() strips unquoted inline comments');
$assert(($_ENV["{$testPrefix}QUOTED"] ?? null) === 'keep # hash', 'loadEnv() preserves # inside quoted values');
$assert(!isset($_ENV['INVALID-KEY']) && !isset($_ENV['1BADKEY']), 'loadEnv() rejects invalid env variable names');
$assert(($_ENV["{$testPrefix}EXISTING"] ?? null) === 'from_server', 'loadEnv() does not overwrite existing server environment vars');

foreach (["{$testPrefix}EXPORTED", "{$testPrefix}INLINE", "{$testPrefix}QUOTED", "{$testPrefix}EXISTING"] as $k) {
    unset($_ENV[$k], $_SERVER[$k]);
    putenv($k);
}

// ---------------------------------------------------------------------------
// 3. Redacted Secret Scanner (Core\SecretScanner)
// ---------------------------------------------------------------------------
echo "\n3. Secret Scanner Detection & Redaction\n";

$hits1 = \Core\SecretScanner::scanLine("APP_KEY={$fakeB64}", 'config.php');
$assert(in_array('Srin APP_KEY (base64)', $hits1, true), 'SecretScanner detects base64 APP_KEY');

$hits2 = \Core\SecretScanner::scanLine('MAIL_PASS' . 'WORD=' . 'RealSmtp' . 'Pass987', 'deploy.sh');
$assert(in_array('Secret Assignment', $hits2, true), 'SecretScanner detects non-placeholder MAIL_PASSWORD assignment');

$hits3 = \Core\SecretScanner::scanLine("MAIL_PASSWORD=your_app_password", '.env.example');
$assert(empty($hits3), 'SecretScanner ignores placeholder value in .env.example');

$hits4 = \Core\SecretScanner::scanLine('DB_PASS' . 'WORD=$inputPass', 'Controller/Db.php');
$assert(empty($hits4), 'SecretScanner ignores variable assignment references');

$wtHits = \Core\SecretScanner::scanDirectory(SRIN_ROOT);
$assert(empty($wtHits), 'Current working tree has 0 secret scanner findings', json_encode($wtHits));

$histHits = \Core\SecretScanner::scanHistory(SRIN_ROOT);
$assert(empty($histHits), 'Full Git history has 0 secret scanner findings', json_encode($histHits));

// ---------------------------------------------------------------------------
// 4. Repository Security Controls & CI/CD Configuration
// ---------------------------------------------------------------------------
echo "\n4. Secret Scanning Config, Hooks & Protections\n";

$gitignore = (string) file_get_contents(SRIN_ROOT . '/.gitignore');
$assert(str_contains($gitignore, '.env.*') && str_contains($gitignore, '!.env.example'), '.gitignore excludes .env.* while keeping .env.example');
$assert(str_contains($gitignore, '*.pem') && str_contains($gitignore, '*.key'), '.gitignore excludes private keys and certificates');
$assert(str_contains($gitignore, '*.sql') && str_contains($gitignore, '*.bak'), '.gitignore excludes SQL dumps and backup files');

$htaccess = (string) file_get_contents(SRIN_ROOT . '/.htaccess');
$assert(str_contains($htaccess, 'pem|key|p12|pfx') && str_contains($htaccess, 'toml'), '.htaccess denies direct HTTP access to keys, certs, and TOML configs');

$assert(file_exists(SRIN_ROOT . '/.gitleaks.toml'), '.gitleaks.toml secret scanning config exists');
$assert(file_exists(SRIN_ROOT . '/.github/workflows/secret-scan.yml'), 'GitHub Actions secret-scan workflow exists');
$assert(file_exists(SRIN_ROOT . '/.githooks/pre-commit'), 'Git pre-commit secret scanning hook exists');

$wf = (string) file_get_contents(SRIN_ROOT . '/.github/workflows/secret-scan.yml');
$assert(str_contains($wf, 'fetch-depth: 0') && str_contains($wf, 'gitleaks-action') && str_contains($wf, 'contents: read'), 'CI workflow scans full history with least-privilege permissions');

$installer = (string) file_get_contents(SRIN_ROOT . '/system/Core/Installer.php');
$assert(str_contains($installer, 'writePrivateFile') && str_contains($installer, 'umask(0077)'), 'Installer writes .env atomically with restricted 0600 permissions');

echo "\n--------------------------------------------------\n";
echo "Secret Security Test Results: {$passed} passed, {$failed} failed\n";
echo "--------------------------------------------------\n\n";

exit($failed > 0 ? 1 : 0);
