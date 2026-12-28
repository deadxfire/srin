<?php

/**
 * ============================================================================
 * Srin Engine - XSS Protection, Context Encoding, HTML Sanitizer & CSP Tests
 * ============================================================================
 * Run via CLI: php tests/XssProtectionTest.php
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

echo "\n=== Srin Engine XSS Protection & CSP Regression Suite ===\n\n";

// ---------------------------------------------------------------------------
// 1. Context-Aware Output Encoders
// ---------------------------------------------------------------------------
echo "1. Context-Aware Output Encoding\n";

$xss = '<script>alert("xss\'&1")</script>';
$encoded = \Core\Security::escape($xss);
$assert($encoded === '&lt;script&gt;alert(&quot;xss&#039;&amp;1&quot;)&lt;/script&gt;', 'Security::escape() encodes HTML special chars and quotes', $encoded);

$invalidUtf8 = "bad\x80byte<script>";
$encodedUtf8 = \Core\Security::escape($invalidUtf8);
$assert($encodedUtf8 !== '' && !str_contains($encodedUtf8, '<script>'), 'Security::escape() substitutes invalid UTF-8 without returning empty string', $encodedUtf8);

$jsVal = \Core\Security::escapeJs('</script><img src=x onerror="alert(1)">\'&');
$assert(!str_contains($jsVal, '</script>') && !str_contains($jsVal, '<img') && str_contains($jsVal, '\\u003C'), 'Security::escapeJs() neutralizes </script> and HTML chars in JS context', $jsVal);

$assert(\Core\Security::escapeAttr('" onmouseover="alert(1)') === '&quot; onmouseover=&quot;alert(1)', 'Security::escapeAttr() blocks attribute breakout');

// ---------------------------------------------------------------------------
// 2. URL Safety Validation (href / src)
// ---------------------------------------------------------------------------
echo "\n2. URL Validation & Dangerous Scheme Blocking\n";

$assert(\Core\Security::safeUrl('javascript:alert(1)') === '#', 'safeUrl() blocks javascript: scheme');
$assert(\Core\Security::safeUrl("  JaVa\tScRiPt:alert(1)") === '#', 'safeUrl() blocks obfuscated mixed-case/tab javascript: scheme');
$assert(\Core\Security::safeUrl('vbscript:msgbox(1)') === '#', 'safeUrl() blocks vbscript: scheme');
$assert(\Core\Security::safeUrl('data:text/html,<script>alert(1)</script>') === '#', 'safeUrl() blocks data: HTML scheme');
$assert(\Core\Security::safeUrl('//evil.example/phish') === '#', 'safeUrl() blocks protocol-relative // URLs');
$assert(\Core\Security::safeUrl('/\\evil.example/phish') === '#', 'safeUrl() blocks backslash /\\ URLs');
$assert(\Core\Security::safeUrl('/dashboard?tab=1') === '/dashboard?tab=1', 'safeUrl() allows safe relative path');
$assert(\Core\Security::safeUrl('https://github.com/deadxfire/srin') === 'https://github.com/deadxfire/srin', 'safeUrl() allows https URL');
$assert(\Core\Security::safeUrl('mailto:team@example.com') === 'mailto:team@example.com', 'safeUrl() allows mailto URL');
$assert(\Core\Security::escapeUrl('https://example.com/?a=1&b="2') === 'https://example.com/?a=1&amp;b=&quot;2', 'escapeUrl() validates and escapes attributes');

// ---------------------------------------------------------------------------
// 3. DOMDocument Allowlist HTML Sanitizer
// ---------------------------------------------------------------------------
echo "\n3. HTML Sanitizer (Stored / UGC XSS Prevention)\n";

$dirty = '<p class="lead">Hello <strong>world</strong>!</p>'
    . '<script>alert("xss")</script>'
    . '<style>body{display:none}</style>'
    . '<svg onload="alert(1)"><script>alert(2)</script></svg>'
    . '<iframe src="https://evil.example"></iframe>'
    . '<img src="x" onerror="alert(1)" alt="pic" style="background:url(javascript:alert(1))">'
    . '<img src="javascript:alert(1)" alt="bad">'
    . '<a href="javascript:alert(1)" onclick="alert(2)">Bad Link</a>'
    . '<a href="https://example.com" target="_blank">Good Link</a>'
    . '<!-- sneaky comment -->'
    . '<blink>Safe text inside unknown tag</blink>';

$clean = \Core\Security::sanitizeHtml($dirty);
$assert(str_contains($clean, '<strong>world</strong>'), 'Preserves safe formatting tags', $clean);
$assert(!str_contains(strtolower($clean), '<script'), 'Strips <script> tags and contents', $clean);
$assert(!str_contains(strtolower($clean), '<style'), 'Strips <style> tags and contents', $clean);
$assert(!str_contains(strtolower($clean), '<svg'), 'Strips <svg> tags and nested payloads', $clean);
$assert(!str_contains(strtolower($clean), '<iframe'), 'Strips <iframe> tags', $clean);
$assert(!str_contains(strtolower($clean), 'onerror'), 'Strips onerror event handler', $clean);
$assert(!str_contains(strtolower($clean), 'onclick'), 'Strips onclick event handler', $clean);
$assert(!str_contains(strtolower($clean), 'style='), 'Strips inline style attribute', $clean);
$assert(!str_contains(strtolower($clean), 'javascript:'), 'Strips javascript: URI from href and src', $clean);
$assert(!str_contains($clean, '<!--'), 'Strips HTML comments', $clean);
$assert(str_contains($clean, 'rel="noopener noreferrer"'), 'Forces rel="noopener noreferrer" on target="_blank" links', $clean);
$assert(str_contains($clean, 'Safe text inside unknown tag') && !str_contains($clean, '<blink>'), 'Unwraps unknown harmless tags preserving text', $clean);

// ---------------------------------------------------------------------------
// 4. Content Security Policy (Restrictive Nonce-Based)
// ---------------------------------------------------------------------------
echo "\n4. Content Security Policy (CSP)\n";

\Core\Security::resetCspNonce();
$n1 = \Core\Security::cspNonce();
$n2 = \Core\Security::cspNonce();
$assert($n1 !== '' && $n1 === $n2, 'CSP nonce is stable within a single request');
\Core\Security::resetCspNonce();
$n3 = \Core\Security::cspNonce();
$assert($n3 !== $n1, 'CSP nonce rotates across requests');

$cspHttp = \Core\Security::buildCspHeader(false);
$cspHttps = \Core\Security::buildCspHeader(true);
$assert(!str_contains($cspHttp, 'unsafe-inline'), 'CSP contains NO unsafe-inline', $cspHttp);
$assert(!str_contains($cspHttp, 'unsafe-eval'), 'CSP contains NO unsafe-eval', $cspHttp);
$assert(str_contains($cspHttp, "object-src 'none'"), 'CSP sets object-src none', $cspHttp);
$assert(str_contains($cspHttp, "base-uri 'self'"), 'CSP restricts base-uri to self', $cspHttp);
$assert(str_contains($cspHttp, "form-action 'self'"), 'CSP restricts form-action to self', $cspHttp);
$assert(str_contains($cspHttp, "frame-ancestors 'self'"), 'CSP restricts frame-ancestors to self', $cspHttp);
$assert(str_contains($cspHttp, "'nonce-{$n3}'"), 'CSP includes current request nonce', $cspHttp);
$assert(str_contains($cspHttps, 'upgrade-insecure-requests'), 'HTTPS CSP includes upgrade-insecure-requests', $cspHttps);

// ---------------------------------------------------------------------------
// 5. Template Engine Directives ([safe], [[ ]], [title] escaping, [flash])
// ---------------------------------------------------------------------------
echo "\n5. View Engine Safe Rendering & Escaping\n";

$payload = '<img src=x onerror=alert(1)><b>ok</b>';
$outSafe = \Core\View::renderString('[safe $content]', ['content' => $payload]);
$assert(!str_contains(strtolower($outSafe), 'onerror') && str_contains($outSafe, '<b>ok</b>'), '[safe $html] sanitizes untrusted HTML', $outSafe);

$outEsc = \Core\View::renderString('[[ $content ]]', ['content' => $payload]);
$assert(!str_contains($outEsc, '<img') && str_contains($outEsc, '&lt;img'), '[[ $var ]] strictly escapes HTML', $outEsc);

$outFlash = \Core\View::compileDirectives("[flash 'ok\" onclick=\"alert(1)']");
$assert(!str_contains($outFlash, 'alert-ok" onclick='), '[flash] sanitizes CSS class attribute key', $outFlash);

$outCsrfTight = \Core\View::compileDirectives('[[ csrf_field() . $_GET["x"] ]]');
$assert(str_contains($outCsrfTight, 'htmlspecialchars('), 'Tightened raw csrf_field() regex escapes trailing expressions', $outCsrfTight);

// [title $userInput] injected into layout [slot 'title'] must be escaped
$tmpPages = sys_get_temp_dir() . '/srin_xss_pages_' . getmypid();
@mkdir($tmpPages . '/layouts', 0700, true);
file_put_contents($tmpPages . '/layouts/t.srin.php', '<html><head><title>[slot \'title\', \'Default\']</title></head><body>[slot]</body></html>');
file_put_contents($tmpPages . '/p.srin.php', "[layout 't']\n[title \$userTitle]\n<p>Hi</p>");
\Core\View::setPagesPath($tmpPages);
$renderedTitle = \Core\View::render('p', ['userTitle' => '</title><script>alert(1)</script>']);
$assert(!str_contains($renderedTitle, '</title><script>') && str_contains($renderedTitle, '&lt;/title&gt;'), '[title $userInput] is escaped when rendered via [slot \'title\']', $renderedTitle);
\Core\View::setPagesPath(SRIN_ROOT . '/Pages');
@unlink($tmpPages . '/layouts/t.srin.php');
@unlink($tmpPages . '/p.srin.php');
@rmdir($tmpPages . '/layouts');
@rmdir($tmpPages);

// ---------------------------------------------------------------------------
// 6. Default Pages & Honeypot CSP Compliance
// ---------------------------------------------------------------------------
echo "\n6. Default Pages & Honeypot CSP Compliance\n";

$hp = \Core\Security::honeypotField('hp_test');
$assert(!str_contains($hp, 'style=') && str_contains($hp, 'hidden'), 'honeypotField() uses hidden attribute (no inline style)', $hp);

$nonce = \Core\Security::cspNonce();
$welcome = \Core\View::render('welcome');
$assert(str_contains($welcome, '<style nonce="' . $nonce . '">'), 'welcome.srin.php <style> includes CSP nonce');
$assert(substr_count($welcome, '<script nonce="' . $nonce . '">') === 2, 'welcome.srin.php <script> tags include CSP nonce');
$assert(!str_contains($welcome, 'javascript:'), 'welcome.srin.php contains no javascript: URLs');

foreach (['403', '404', '419', '500'] as $code) {
    $errHtml = \Core\View::render('errors/' . $code);
    $assert(str_contains($errHtml, '<style nonce="' . $nonce . '">'), "errors/{$code}.srin.php <style> includes CSP nonce");
    $assert(!str_contains($errHtml, 'style='), "errors/{$code}.srin.php contains no inline style= attributes");
    $assert(!str_contains($errHtml, 'javascript:'), "errors/{$code}.srin.php contains no javascript: URLs");
}

// ---------------------------------------------------------------------------
// 7. Paginator URL & Style Nonce Safety
// ---------------------------------------------------------------------------
echo "\n7. Paginator CSP & URL Safety\n";

$paginator = new \Core\Paginator([1, 2, 3], 50, 10, 2);
$paginator->setPath('javascript:alert(1)');
$assert($paginator->url(3) === '/', 'Paginator::url() blocks javascript: path override and falls back to /', $paginator->url(3));
$paginator->setPath('/articles');
$pLinks = $paginator->links();
$assert(str_contains($pLinks, '<style nonce="' . $nonce . '">'), 'Paginator::links() <style> includes CSP nonce');

echo "\n------------------------------------------------------------\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "------------------------------------------------------------\n\n";

exit($failed > 0 ? 1 : 0);
