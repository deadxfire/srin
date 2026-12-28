<?php

namespace Core;

/**
 * ============================================================================
 * Srin Engine - Unified Security & Anti-Hacking Guard
 * ============================================================================
 * Developed by Arindam Makar
 * GitHub: https://github.com/deadxfire
 *
 * Provides enterprise-grade defenses against:
 *   1. Cross-Site Scripting (XSS)
 *   2. Cross-Site Request Forgery (CSRF)
 *   3. Automated Spam & Bot Attacks (Honeypot)
 *   4. Brute-Force & Denial-of-Service (Rate Limiting)
 *   5. HTTP Response Splitting / CRLF Injection
 *   6. Null-Byte Poisoning & Directory Traversal
 *   7. Form Tampering & Mass Assignment
 */
class Security
{
    /**
     * Retrieve or generate the current CSRF session token.
     * Uses cryptographically secure random bytes.
     */
    public static function csrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        if (empty($_SESSION['_srin_csrf_token'])) {
            $_SESSION['_srin_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_srin_csrf_token'];
    }

    /**
     * Regenerate and rotate the CSRF session token.
     */
    public static function regenerateCsrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $_SESSION['_srin_csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['_srin_csrf_token'];
    }

    /**
     * Generate an HTML hidden input field containing the CSRF token.
     */
    public static function csrfField(): string
    {
        $token = htmlspecialchars(self::csrfToken(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="_csrf" value="' . $token . '">';
    }

    /**
     * Verify submitted CSRF token using constant-time string comparison.
     * Checks POST data (_csrf, _token) and HTTP headers (X-CSRF-TOKEN, X-XSRF-TOKEN).
     */
    public static function verifyCsrf(?string $token = null): bool
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $stored = $_SESSION['_srin_csrf_token'] ?? '';
        if (empty($stored)) {
            return false;
        }

        // 1. If explicit token passed
        if ($token !== null && hash_equals($stored, $token)) {
            return true;
        }

        // 2. Check $_POST payload
        $postToken = $_POST['_csrf'] ?? $_POST['_token'] ?? null;
        if (is_string($postToken) && hash_equals($stored, $postToken)) {
            return true;
        }

        // 3. Check HTTP headers (for AJAX / fetch requests)
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_SERVER['HTTP_X_XSRF_TOKEN'] ?? null;
        if (is_string($headerToken) && hash_equals($stored, $headerToken)) {
            return true;
        }

        return false;
    }

    /**
     * Enforce CSRF verification on form submissions.
     * Aborts with HTTP 419 Page Expired if the token is invalid or missing.
     */
    public static function enforceCsrf(): void
    {
        if (!self::verifyCsrf()) {
            Response::renderError(419, 'CSRF verification failed or page expired. Please refresh the page and try again.');
            exit;
        }
    }

    /**
     * Per-request cryptographic Content Security Policy nonce.
     */
    protected static ?string $cspNonce = null;

    /**
     * Retrieve or generate the current request's cryptographic CSP nonce (128-bit base64).
     */
    public static function cspNonce(): string
    {
        if (self::$cspNonce === null) {
            self::$cspNonce = base64_encode(random_bytes(16));
        }
        return self::$cspNonce;
    }

    /**
     * Reset the per-request CSP nonce (primarily for isolated testing).
     */
    public static function resetCspNonce(): void
    {
        self::$cspNonce = null;
    }

    /**
     * Build a restrictive nonce-based Content-Security-Policy header value.
     * Blocks inline scripts/styles without the request nonce, unsafe-eval,
     * object/plugin embeds, base-uri hijacking, cross-origin form exfiltration,
     * and framing from third-party origins.
     */
    public static function buildCspHeader(bool $isHttps = false): string
    {
        $nonce = self::cspNonce();
        $directives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ];

        if ($isHttps) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    /**
     * Generate a hidden honeypot form field to catch automated bots.
     * Uses semantic `hidden` attribute (no inline style) so it complies with strict CSP.
     */
    public static function honeypotField(string $fieldName = '_srin_hp_check'): string
    {
        $safeField = self::escapeAttr($fieldName);
        return '<div class="srin-hp-field" aria-hidden="true" hidden>'
            . '<label for="' . $safeField . '">Leave this field blank</label>'
            . '<input type="text" name="' . $safeField . '" id="' . $safeField . '" tabindex="-1" autocomplete="off" value="">'
            . '</div>';
    }

    /**
     * Verify that the honeypot field was left empty by a human visitor.
     * Returns true if safe (empty), false if filled by a bot.
     */
    public static function verifyHoneypot(string $fieldName = '_srin_hp_check'): bool
    {
        $val = $_POST[$fieldName] ?? $_GET[$fieldName] ?? '';
        return trim((string) $val) === '';
    }

    /**
     * Enforce Honeypot anti-bot verification.
     * If a bot submitted the form, silently rejects or aborts with 400 Bad Request.
     */
    public static function enforceHoneypot(string $fieldName = '_srin_hp_check'): void
    {
        if (!self::verifyHoneypot($fieldName)) {
            Response::renderError(400, 'Automated spam submission detected.');
            exit;
        }
    }

    /**
     * Rate limiter to prevent brute-force attacks and form flooding.
     * Tracks attempts per IP + action key within a time window.
     *
     * @param string $key           Unique action key (e.g. 'contact-form', 'login')
     * @param int    $maxAttempts   Maximum allowed attempts within the decay window
     * @param int    $decaySeconds  Window duration in seconds (default: 60 seconds)
     * @return bool                 True if within limit, False if exceeded
     */
    public static function rateLimit(string $key, int $maxAttempts = 5, int $decaySeconds = 60): bool
    {
        try {
            $ip = Request::ip();
            $rateKey = hash('sha256', $key . '|' . $ip);

            // Prefer project-local isolated storage to avoid shared /tmp interference on multi-tenant hosts
            $cacheDir = dirname(__DIR__, 2) . '/system/Others/cache/rates';
            if (!is_dir($cacheDir)) {
                if (!@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
                    $cacheDir = sys_get_temp_dir() . '/srin_rates_' . substr(hash('sha256', dirname(__DIR__, 2)), 0, 16);
                    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
                        return true; // Fail open if storage is unavailable
                    }
                }
            }
            @chmod($cacheDir, 0700);
            $ht = $cacheDir . '/.htaccess';
            if (!file_exists($ht)) {
                @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n");
            }
            $index = $cacheDir . '/index.html';
            if (!file_exists($index)) {
                @file_put_contents($index, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body></body></html>\n");
            }

            // Opportunistic cleanup of expired rate limit files (~1% of requests)
            // Respects each record's own stored reset timestamp so shorter windows never purge longer windows
            if (random_int(1, 100) === 1) {
                $nowTs = time();
                $files = @glob($cacheDir . '/*.json');
                if (is_array($files)) {
                    foreach ($files as $file) {
                        $raw = @file_get_contents($file);
                        $entry = is_string($raw) ? json_decode($raw, true) : null;
                        if (is_array($entry) && isset($entry['reset']) && $nowTs > (int) $entry['reset']) {
                            @unlink($file);
                        }
                    }
                }
            }

            $cacheFile = $cacheDir . '/' . $rateKey . '.json';
            $now = time();

            $fp = @fopen($cacheFile, 'c+');
            if ($fp === false) {
                return true; // Fail open if storage is unavailable
            }

            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                return true; // Fail open
            }

            $contents = stream_get_contents($fp);
            $record = ['attempts' => 0, 'reset' => $now + $decaySeconds];
            if (!empty($contents)) {
                $data = json_decode($contents, true);
                if (is_array($data) && isset($data['attempts'], $data['reset'])) {
                    $record = $data;
                }
            }

            // Reset if window expired
            if ($now > $record['reset']) {
                $record = ['attempts' => 1, 'reset' => $now + $decaySeconds];
                $allowed = true;
            } else {
                // Increment attempt
                $record['attempts']++;
                $allowed = $record['attempts'] <= $maxAttempts;
            }

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($record));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);

            return $allowed;
        } catch (\Throwable $e) {
            return true; // Fail open
        }
    }

    /**
     * Enforce rate limiting.
     * Aborts with HTTP 429 Too Many Requests if the limit is exceeded.
     */
    public static function enforceRateLimit(string $key, int $maxAttempts = 5, int $decaySeconds = 60): void
    {
        if (!self::rateLimit($key, $maxAttempts, $decaySeconds)) {
            Response::renderError(429, 'Too many requests. Please slow down and try again shortly.');
            exit;
        }
    }

    /**
     * Collapse control characters, line breaks (CR, LF, U+2028, U+2029, U+0085),
     * and redundant whitespace into a single space, validate/sanitize UTF-8,
     * and cap string length.
     *
     * Essential for single-line contexts like HTTP/mail headers and log messages.
     */
    public static function singleLine(mixed $val, int $maxLength = 1000): string
    {
        if (!is_string($val)) {
            $val = (string) $val;
        }

        // Sanitize invalid UTF-8 sequences to prevent regex failure
        if (!mb_check_encoding($val, 'UTF-8')) {
            $val = mb_convert_encoding($val, 'UTF-8', 'UTF-8');
        }

        // Replace ASCII control characters and Unicode line/paragraph separators with a space
        $val = preg_replace('/[\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', $val);
        if ($val === null) {
            $val = '';
        }

        // Collapse multiple whitespace characters into a single space
        $val = preg_replace('/\s+/u', ' ', $val);
        if ($val === null) {
            $val = '';
        }

        $val = trim($val);

        if ($maxLength > 0 && mb_strlen($val, 'UTF-8') > $maxLength) {
            $val = mb_substr($val, 0, $maxLength, 'UTF-8');
        }

        return $val;
    }

    /**
     * Sanitize a string against null-byte poisoning and invisible control characters,
     * while preserving newlines (CRLF) and tabs for multiline inputs (e.g. textareas).
     * Safely handles invalid UTF-8 sequences to prevent regex failure.
     */
    public static function cleanString(mixed $val, bool $preserveNewlines = true): string
    {
        if (!is_string($val)) {
            $val = (string) $val;
        }

        // Sanitize invalid UTF-8 sequences to prevent preg_replace returning null & triggering deprecation
        if (!mb_check_encoding($val, 'UTF-8')) {
            $val = mb_convert_encoding($val, 'UTF-8', 'UTF-8');
        }

        if ($preserveNewlines) {
            // Strip null bytes and control chars (except normal tab \t, newline \n, carriage return \r)
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $val);
        } else {
            // Strip null bytes, invisible control chars, and CRLF
            $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $val);
        }

        return trim($cleaned ?? $val);
    }

    /**
     * Recursively clean an array of inputs.
     */
    public static function cleanArray(array $arr): array
    {
        $cleaned = [];
        foreach ($arr as $k => $v) {
            $safeKey = self::cleanString((string) $k);
            if (is_array($v)) {
                $cleaned[$safeKey] = self::cleanArray($v);
            } else {
                $cleaned[$safeKey] = self::cleanString($v);
            }
        }
        return $cleaned;
    }

    /**
     * Sanitize a URL to prevent HTTP Response Splitting / Header Injection.
     */
    public static function cleanUrl(string $url): string
    {
        return str_replace(["\r", "\n", "\0"], '', trim($url));
    }

    /**
     * Escape HTML body text safely (XSS protection, substitutes invalid UTF-8).
     */
    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Escape a value strictly for quoted HTML attribute context.
     */
    public static function escapeAttr(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Encode a value safely for embedding inside a JavaScript / JSON context.
     * Escapes <, >, &, ', and " to prevent </script> and attribute breakout.
     */
    public static function escapeJs(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return $encoded !== false ? $encoded : 'null';
    }

    /**
     * Validate a URL for use in href/src attributes.
     * Permits only relative paths (rejecting // and /\), anchors, query links,
     * and http/https/mailto schemes. Blocks javascript:, vbscript:, data:, etc.
     */
    public static function safeUrl(mixed $url, string $fallback = '#'): string
    {
        $raw = trim((string) $url);
        if ($raw === '') {
            return $fallback;
        }

        // Remove ASCII control chars / whitespace tricks used to disguise schemes (e.g. "java\tscript:")
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $raw) ?? '';
        if ($normalized === '') {
            return $fallback;
        }

        // Allow fragment or query-only references
        if (str_starts_with($raw, '#') || str_starts_with($raw, '?')) {
            return self::cleanUrl($raw);
        }

        // Allow single-leading-slash relative paths (block // and /\)
        if (str_starts_with($raw, '/') && !str_starts_with($raw, '//') && !str_contains($raw, '\\')) {
            return self::cleanUrl($raw);
        }

        // Inspect scheme if present
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $normalized, $m)) {
            $scheme = strtolower($m[1]);
            if (in_array($scheme, ['http', 'https', 'mailto'], true)) {
                if ($scheme === 'mailto' || filter_var($raw, FILTER_VALIDATE_URL)) {
                    return self::cleanUrl($raw);
                }
            }
            return $fallback;
        }

        // Reject ambiguous colon-bearing or backslash paths
        if (str_contains($normalized, ':') || str_starts_with($normalized, '//') || str_contains($raw, '\\')) {
            return $fallback;
        }

        return self::cleanUrl($raw);
    }

    /**
     * Validate and HTML-attribute-escape a URL for safe insertion into href/src.
     */
    public static function escapeUrl(mixed $url, string $fallback = '#'): string
    {
        return self::escapeAttr(self::safeUrl($url, $fallback));
    }

    /**
     * Sanitize untrusted HTML (e.g., comments, rich-text bios, articles) using an
     * allowlist DOMDocument parser. Strips dangerous elements, event handlers,
     * inline styles, comments, and unsafe URL schemes.
     */
    public static function sanitizeHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        if (!class_exists(\DOMDocument::class)) {
            return self::escape($html);
        }

        $allowedTags = [
            'p', 'br', 'hr', 'b', 'strong', 'i', 'em', 'u', 's', 'del', 'ins',
            'mark', 'small', 'sub', 'sup', 'code', 'pre', 'blockquote',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'ul', 'ol', 'li', 'a', 'img',
            'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
            'span', 'div',
        ];

        // Containers whose entire subtree (including text) must be dropped
        $dropSubtree = [
            'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed',
            'applet', 'svg', 'math', 'form', 'input', 'button', 'textarea',
            'select', 'option', 'meta', 'link', 'base', 'noscript', 'template',
            'head', 'title',
        ];

        $allowedAttrs = [
            'a'   => ['href', 'title', 'target'],
            'img' => ['src', 'alt', 'title', 'width', 'height'],
            'th'  => ['colspan', 'rowspan'],
            'td'  => ['colspan', 'rowspan'],
        ];

        $prevUseErrors = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');

        // Wrap in a UTF-8 container div to preserve multibyte characters and avoid <html>/<body> quirks
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="__srin_root__">' . $html . '</div></body></html>';
        $doc->loadHTML($wrapped, LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $root = $doc->getElementById('__srin_root__');
        if (!$root) {
            return self::escape($html);
        }

        $cleanNode = function (\DOMNode $node) use (&$cleanNode, $allowedTags, $dropSubtree, $allowedAttrs): void {
            // Iterate over a static copy since DOM mutations invalidate live NodeLists
            $children = [];
            foreach ($node->childNodes as $child) {
                $children[] = $child;
            }

            foreach ($children as $child) {
                // Remove HTML comments and processing instructions
                if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                    $node->removeChild($child);
                    continue;
                }

                if ($child->nodeType !== XML_ELEMENT_NODE) {
                    continue;
                }

                $tag = strtolower($child->nodeName);

                // Drop dangerous container elements and their entire contents
                if (in_array($tag, $dropSubtree, true)) {
                    $node->removeChild($child);
                    continue;
                }

                // Recursively sanitize children first
                $cleanNode($child);

                // Unwrap unknown tags (preserve sanitized inner text/children)
                if (!in_array($tag, $allowedTags, true)) {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }

                // Filter attributes against strict per-tag allowlist
                /** @var \DOMElement $child */
                $tagAllowed = $allowedAttrs[$tag] ?? [];
                $attrNames = [];
                if ($child->attributes) {
                    foreach ($child->attributes as $attr) {
                        $attrNames[] = $attr->name;
                    }
                }

                $hasBlankTarget = false;
                foreach ($attrNames as $attrName) {
                    $lowerAttr = strtolower($attrName);
                    $attrVal = $child->getAttribute($attrName);

                    if ($lowerAttr === 'class') {
                        $cleanClass = trim((string) preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $attrVal));
                        if ($cleanClass === '') {
                            $child->removeAttribute($attrName);
                        } else {
                            $child->setAttribute('class', $cleanClass);
                        }
                        continue;
                    }

                    if (!in_array($lowerAttr, $tagAllowed, true)) {
                        $child->removeAttribute($attrName);
                        continue;
                    }

                    if ($lowerAttr === 'href' || $lowerAttr === 'src') {
                        $safe = self::safeUrl($attrVal, '');
                        if ($safe === '') {
                            $child->removeAttribute($attrName);
                        } else {
                            $child->setAttribute($lowerAttr, $safe);
                        }
                    } elseif ($lowerAttr === 'target') {
                        if (strtolower(trim($attrVal)) === '_blank') {
                            $child->setAttribute('target', '_blank');
                            $hasBlankTarget = true;
                        } else {
                            $child->removeAttribute($attrName);
                        }
                    } elseif (in_array($lowerAttr, ['width', 'height', 'colspan', 'rowspan'], true)) {
                        if (!ctype_digit(trim($attrVal))) {
                            $child->removeAttribute($attrName);
                        }
                    }
                }

                if ($tag === 'a' && $hasBlankTarget) {
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
            }
        };

        $cleanNode($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        return $output;
    }
}

