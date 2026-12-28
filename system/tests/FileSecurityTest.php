<?php

/**
 * ============================================================================
 * Srin Engine - File Upload, Signature, Malware & Download Security Tests
 * ============================================================================
 * Run via CLI: php tests/FileSecurityTest.php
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

$tmpDir = sys_get_temp_dir() . '/srin_file_sec_' . getmypid();
@mkdir($tmpDir, 0700, true);
$makeTemp = function (string $name, string $content) use ($tmpDir): string {
    $path = $tmpDir . '/' . $name;
    file_put_contents($path, $content);
    return $path;
};

// Minimal valid 1x1 PNG binary
$validPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
// Minimal valid PDF
$validPdf = "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<< /Root 1 0 R >>\n%%EOF\n";

echo "\n=== Srin Engine File Upload, Malware & Download Security Suite ===\n\n";

// ---------------------------------------------------------------------------
// 1. Filename Validation
// ---------------------------------------------------------------------------
echo "1. Filename Validation\n";

$assert(!\Core\FileGuard::validateFilename("evil.php")['valid'], 'Blocks .php extension');
$assert(!\Core\FileGuard::validateFilename("shell.php.jpg")['valid'], 'Blocks double extension shell.php.jpg');
$assert(!\Core\FileGuard::validateFilename("pic.svg")['valid'], 'Blocks .svg uploads (stored XSS risk)');
$assert(!\Core\FileGuard::validateFilename("doc.html")['valid'], 'Blocks .html uploads');
$assert(!\Core\FileGuard::validateFilename(".htaccess")['valid'], 'Blocks hidden dotfile .htaccess');
$assert(!\Core\FileGuard::validateFilename("invoice.pdf.")['valid'], 'Blocks trailing dot bypass');
$assert(!\Core\FileGuard::validateFilename("invoice.pdf ")['valid'], 'Blocks trailing space bypass');
$assert(!\Core\FileGuard::validateFilename("a\x00.png")['valid'], 'Blocks NUL byte in filename');
$assert(!\Core\FileGuard::validateFilename("report\u{202E}fdp.exe")['valid'], 'Blocks Unicode RTL BiDi override spoofing');
$assert(!\Core\FileGuard::validateFilename("../escape.pdf")['valid'], 'Blocks path separator in filename');
$assert(\Core\FileGuard::validateFilename("invoice-2026.pdf", ['pdf'])['valid'], 'Allows clean valid filename');

$san = \Core\FileGuard::sanitizeDownloadFilename("..\\evil\r\n\";name.pdf");
$assert(!str_contains($san, "\r") && !str_contains($san, '"') && !str_contains($san, ';') && !str_contains($san, '..'), 'sanitizeDownloadFilename() strips header-injection chars', $san);

// ---------------------------------------------------------------------------
// 2. Signature, MIME & Real Size Validation
// ---------------------------------------------------------------------------
echo "\n2. File Signature, MIME & Real Size Validation\n";

$pngPath = $makeTemp('ok.png', $validPng);
$assert(\Core\FileGuard::validateUpload($pngPath, 'avatar.png')['valid'], 'Accepts genuine 1x1 PNG');

$pdfPath = $makeTemp('ok.pdf', $validPdf);
$assert(\Core\FileGuard::validateUpload($pdfPath, 'invoice.pdf', ['pdf'])['valid'], 'Accepts genuine clean PDF');

$txtPath = $makeTemp('ok.txt', "Hello, clean text file.\nLine two.\n");
$assert(\Core\FileGuard::validateUpload($txtPath, 'notes.txt', ['txt'])['valid'], 'Accepts genuine plain text file');

$emptyPath = $makeTemp('empty.txt', '');
$assert(!\Core\FileGuard::validateUpload($emptyPath, 'empty.txt', ['txt'])['valid'], 'Rejects empty 0-byte file');

$bigPath = $makeTemp('big.txt', str_repeat('A', 2048));
$assert(!\Core\FileGuard::validateUpload($bigPath, 'big.txt', ['txt'], 1024)['valid'], 'Enforces real disk filesize() limit');

$fakeJpg = $makeTemp('fake.jpg', '<?php system("id"); ?>');
$assert(!\Core\FileGuard::validateUpload($fakeJpg, 'photo.jpg', ['jpg'])['valid'], 'Rejects PHP script disguised as .jpg');

$fakePdf = $makeTemp('fake.pdf', 'MZ' . str_repeat("\x00", 64));
$assert(!\Core\FileGuard::validateUpload($fakePdf, 'invoice.pdf', ['pdf'])['valid'], 'Rejects PE executable disguised as .pdf');

// ---------------------------------------------------------------------------
// 3. Malware, Polyglot, PDF Active Content & Archive Inspection
// ---------------------------------------------------------------------------
echo "\n3. Malware, Polyglot, PDF & Archive Scanning\n";

// Verify EICAR scanner rule exists without writing live EICAR string (avoids Windows Defender quarantine during CI/local runs)
$guardSrc = (string) file_get_contents(SRIN_ROOT . '/system/Core/FileGuard.php');
$assert(str_contains($guardSrc, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE'), 'FileGuard includes EICAR malware signature check');

$elfPath = $makeTemp('elf.txt', "\x7FELF" . str_repeat("\x01", 32));
$assert(!\Core\FileGuard::validateUpload($elfPath, 'notes.txt', ['txt'])['valid'], 'Blocks ELF executable binary disguised as .txt');

$shebangPath = $makeTemp('shebang.txt', "#!/bin/bash\nrm -rf /\n");
$assert(!\Core\FileGuard::validateUpload($shebangPath, 'notes.txt', ['txt'])['valid'], 'Blocks shell shebang script disguised as .txt');

$polyglotPng = $makeTemp('poly.png', $validPng . '<?php echo "owned"; ?>');
$res = \Core\FileGuard::validateUpload($polyglotPng, 'poly.png', ['png']);
$assert(!$res['valid'], 'Blocks PHP polyglot appended inside valid PNG', $res['error']);

$scriptTxt = $makeTemp('xss.txt', "hi <script>alert(1)</script>");
$assert(!\Core\FileGuard::validateUpload($scriptTxt, 'notes.txt', ['txt'])['valid'], 'Blocks <script> tag inside .txt');

$jsPdf = $makeTemp('js.pdf', "%PDF-1.4\n1 0 obj<< /Type /Catalog /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >>endobj\n%%EOF");
$res = \Core\FileGuard::validateUpload($jsPdf, 'form.pdf', ['pdf']);
$assert(!$res['valid'], 'Blocks PDF containing embedded /JavaScript action', $res['error']);

$launchPdf = $makeTemp('launch.pdf', "%PDF-1.4\n1 0 obj<< /Type /Action /S /Launch /F (cmd.exe) >>endobj\n%%EOF");
$assert(!\Core\FileGuard::validateUpload($launchPdf, 'form.pdf', ['pdf'])['valid'], 'Blocks PDF containing /Launch action');

if (class_exists(\ZipArchive::class)) {
    $cleanZip = $tmpDir . '/clean.zip';
    $z = new \ZipArchive();
    $z->open($cleanZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('readme.txt', 'hello world');
    $z->close();
    $assert(\Core\FileGuard::validateUpload($cleanZip, 'bundle.zip', ['zip'])['valid'], 'Accepts clean safe ZIP archive');

    $slipZip = $tmpDir . '/slip.zip';
    $z = new \ZipArchive();
    $z->open($slipZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('../evil.txt', 'traversal');
    $z->close();
    $assert(!\Core\FileGuard::validateUpload($slipZip, 'slip.zip', ['zip'])['valid'], 'Blocks zip-slip traversal inside ZIP');

    $phpZip = $tmpDir . '/php.zip';
    $z = new \ZipArchive();
    $z->open($phpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('nested/shell.php', '<?php ?>');
    $z->close();
    $assert(!\Core\FileGuard::validateUpload($phpZip, 'php.zip', ['zip'])['valid'], 'Blocks forbidden .php file inside ZIP');

    $fakeDocx = $tmpDir . '/fake.docx';
    $z = new \ZipArchive();
    $z->open($fakeDocx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('hello.txt', 'not a docx');
    $z->close();
    $assert(!\Core\FileGuard::validateUpload($fakeDocx, 'doc.docx', ['docx'])['valid'], 'Rejects generic ZIP pretending to be .docx');

    $macroDocx = $tmpDir . '/macro.docx';
    $z = new \ZipArchive();
    $z->open($macroDocx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<Types/>');
    $z->addFromString('word/document.xml', '<document/>');
    $z->addFromString('word/vbaProject.bin', 'macro-bytes');
    $z->close();
    $assert(!\Core\FileGuard::validateUpload($macroDocx, 'macro.docx', ['docx'])['valid'], 'Blocks .docx containing Office macro (vbaProject.bin)');

    $validDocx = $tmpDir . '/ok.docx';
    $z = new \ZipArchive();
    $z->open($validDocx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<Types/>');
    $z->addFromString('word/document.xml', '<document/>');
    $z->close();
    $assert(\Core\FileGuard::validateUpload($validDocx, 'ok.docx', ['docx'])['valid'], 'Accepts valid macro-free .docx');
}

// ---------------------------------------------------------------------------
// 4. Isolated Private Storage Protection & Access-Controlled Downloads
// ---------------------------------------------------------------------------
echo "\n4. Isolated Storage & Access-Controlled Private Downloads\n";

$privDir = SRIN_ROOT . '/storage/uploads';
$assert(\Core\FileGuard::ensureProtectedDirectory($privDir, true), 'Creates hardened storage/uploads directory');
$htContent = (string) @file_get_contents($privDir . '/.htaccess');
$assert(str_contains($htContent, 'Require all denied') && str_contains($htContent, 'php_flag engine off'), 'Private storage .htaccess denies HTTP & disables PHP');
$assert(file_exists($privDir . '/index.html'), 'Private storage contains index.html');

$rootHt = (string) @file_get_contents(SRIN_ROOT . '/.htaccess');
$assert(str_contains($rootHt, 'storage/'), 'Root .htaccess blocks direct HTTP access to storage/');

$sessDir = sys_get_temp_dir() . '/srin_fsec_sess_' . getmypid();
@mkdir($sessDir, 0700, true);
$runIsolated = function (string $code) use ($sessDir): string {
    $boot = "<?php\ndefine('SRIN_SECURE', true);\n"
        . "ini_set('session.save_path', " . var_export($sessDir, true) . ");\n"
        . "ini_set('session.use_cookies', '0');\n"
        . "require " . var_export(SRIN_ROOT . '/system/Others/autoload.php', true) . ";\n";
    $tmp = tempnam(sys_get_temp_dir(), 'srin_fsec_case_');
    file_put_contents($tmp, $boot . $code);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
    @unlink($tmp);
    return implode("\n", $out);
};

// Guest cannot download private file (401)
$testPrivFile = $privDir . '/_audit_private_test.txt';
file_put_contents($testPrivFile, 'CONFIDENTIAL_PAYLOAD');
$out = $runIsolated("\$_SERVER['REQUEST_URI']='/api/files/1'; \\Core\\Response::downloadPrivate('uploads/_audit_private_test.txt');");
$assert(!str_contains($out, 'CONFIDENTIAL_PAYLOAD') && str_contains($out, '"status": 401'), 'Guest blocked from private download (401)', $out);

// Unauthorized authenticated user cannot download another user's private file (403)
$out = $runIsolated(<<<'PHP'
class PrivUser { public static function find($id) { $u = new stdClass(); $u->id = $id; $u->role = 'user'; $u->is_active = 1; return $u; } }
session_start(); $_SESSION['_srin_auth_id'] = 5;
\Core\Auth::useModel(PrivUser::class);
$_SERVER['REQUEST_URI'] = '/api/files/1';
\Core\Response::downloadPrivate('uploads/_audit_private_test.txt', 'doc.txt', fn($u) => $u->id === 99);
PHP);
$assert(!str_contains($out, 'CONFIDENTIAL_PAYLOAD') && str_contains($out, '"status": 403'), 'Unauthorized user blocked from private download (403)', $out);

// Path traversal blocked (404)
$out = $runIsolated(<<<'PHP'
class PrivUser2 { public static function find($id) { $u = new stdClass(); $u->id = $id; $u->role = 'user'; $u->is_active = 1; return $u; } }
session_start(); $_SESSION['_srin_auth_id'] = 5;
\Core\Auth::useModel(PrivUser2::class);
$_SERVER['REQUEST_URI'] = '/api/files/traversal';
\Core\Response::downloadPrivate('../../.env');
PHP);
$assert(!str_contains($out, 'APP_KEY') && str_contains($out, '"status": 404'), 'downloadPrivate() blocks ../../.env traversal (404)', $out);

// Authorized user succeeds
$out = $runIsolated(<<<'PHP'
class PrivUser3 { public static function find($id) { $u = new stdClass(); $u->id = $id; $u->role = 'user'; $u->is_active = 1; return $u; } }
session_start(); $_SESSION['_srin_auth_id'] = 99;
\Core\Auth::useModel(PrivUser3::class);
\Core\Response::downloadPrivate('uploads/_audit_private_test.txt', 'doc.txt', fn($u) => $u->id === 99);
PHP);
$assert(str_contains($out, 'CONFIDENTIAL_PAYLOAD'), 'Authorized owner downloads private file successfully');

// Cleanup test files
@unlink($testPrivFile);
array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);
array_map('unlink', glob($sessDir . '/*') ?: []);
@rmdir($sessDir);

echo "\n------------------------------------------------------------\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "------------------------------------------------------------\n\n";

exit($failed > 0 ? 1 : 0);
