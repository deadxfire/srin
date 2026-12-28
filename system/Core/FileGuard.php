<?php

namespace Core;

/**
 * ============================================================================
 * Srin Engine - File Upload, Signature, Malware & Download Security Guard
 * ============================================================================
 * Developed by Arindam Makar
 *
 * Centralizes server-side validation for uploads and downloads:
 *   1. Strict filename & double-extension validation (blocks RTL overrides, NUL, traversal)
 *   2. Real disk file size verification (never trusts client-reported $_FILES['size'])
 *   3. Magic-byte file signature & finfo MIME verification
 *   4. Embedded script / polyglot / executable / EICAR / PDF-action scanning
 *   5. ZIP & Office OOXML archive inspection (zip-slip, zip-bomb, macro/script blocking)
 *   6. Optional ClamAV integration (set CLAMAV_ENABLED=true in .env)
 *   7. Isolated, non-executable storage directory hardening (.htaccess + index.html)
 */
class FileGuard
{
    /**
     * Extensions that must NEVER be uploaded, stored, downloaded, or emailed.
     */
    public const FORBIDDEN_EXTENSIONS = [
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'inc', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'jsp', 'jspx', 'exe', 'dll',
        'bat', 'cmd', 'ps1', 'vbs', 'vbe', 'hta', 'msi', 'jar', 'com', 'scr', 'pif', 'docm', 'xlsm',
        'pptm', 'htaccess', 'htpasswd', 'ini', 'user', 'shtml', 'html', 'htm', 'xhtml', 'js', 'mjs',
        'cjs', 'svg', 'svgz', 'xml',
    ];

    /**
     * Default safe upload allowlist when caller does not supply one.
     */
    public const DEFAULT_ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv',
    ];

    /**
     * Allowed MIME types per extension.
     */
    protected const ALLOWED_MIMES = [
        'jpg'  => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
    ];

    /**
     * Standard EICAR antivirus test signature.
     */
    protected const EICAR_SIGNATURE = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    /**
     * Validate a client-supplied filename and return its normalized extension.
     *
     * @return array{valid: bool, error: string, ext: string}
     */
    public static function validateFilename(string $originalName, array $allowedExtensions = []): array
    {
        if ($originalName === '' || strlen($originalName) > 255) {
            return ['valid' => false, 'error' => 'Invalid filename length.', 'ext' => ''];
        }

        // Block NUL, ASCII control chars, path separators, and Unicode BiDi override chars (e.g. U+202E)
        if (
            str_contains($originalName, "\0") ||
            preg_match('/[\x00-\x1F\x7F\/\\\\]/', $originalName) ||
            preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $originalName)
        ) {
            return ['valid' => false, 'error' => 'Filename contains forbidden characters.', 'ext' => ''];
        }

        // Reject trailing dot or whitespace (Windows extension-spoofing bypass)
        if (preg_match('/[\.\s]$/', $originalName)) {
            return ['valid' => false, 'error' => 'Filename cannot end with a dot or whitespace.', 'ext' => ''];
        }

        $base = basename($originalName);
        if (str_starts_with($base, '.')) {
            return ['valid' => false, 'error' => 'Hidden dotfiles are not allowed.', 'ext' => ''];
        }

        // Reject ANY forbidden segment in multi-extension names (e.g. "shell.php.jpg")
        $parts = explode('.', strtolower($base));
        if (count($parts) < 2) {
            return ['valid' => false, 'error' => 'File must have a valid extension.', 'ext' => ''];
        }

        foreach (array_slice($parts, 1) as $segment) {
            if ($segment === '' || in_array($segment, self::FORBIDDEN_EXTENSIONS, true)) {
                return ['valid' => false, 'error' => 'Forbidden file extension detected.', 'ext' => ''];
            }
        }

        $ext = end($parts);
        $allowed = !empty($allowedExtensions)
            ? array_map('strtolower', $allowedExtensions)
            : self::DEFAULT_ALLOWED_EXTENSIONS;
        $allowed = array_values(array_diff($allowed, self::FORBIDDEN_EXTENSIONS));

        if (!in_array($ext, $allowed, true)) {
            return ['valid' => false, 'error' => 'File type is not permitted.', 'ext' => ''];
        }

        return ['valid' => true, 'error' => '', 'ext' => $ext];
    }

    /**
     * Sanitize a filename strictly for Content-Disposition attachment headers.
     */
    public static function sanitizeDownloadFilename(string $name, string $fallback = 'download'): string
    {
        $base = basename(str_replace('\\', '/', $name));
        // Remove control chars, quotes, semicolons, BiDi overrides, and path chars
        $clean = preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}"\';\/\\\\]/u', '', $base) ?? '';
        $clean = trim($clean, " .\t\r\n");
        if ($clean === '') {
            return $fallback;
        }
        if (strlen($clean) > 180) {
            $ext = pathinfo($clean, PATHINFO_EXTENSION);
            $stem = substr(pathinfo($clean, PATHINFO_FILENAME), 0, 160);
            $clean = $ext !== '' ? "{$stem}.{$ext}" : $stem;
        }
        return $clean;
    }

    /**
     * Detect actual MIME type of a file on disk using finfo (preferred) or mime_content_type().
     */
    public static function detectMime(string $filePath): string
    {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = @finfo_file($finfo, $filePath);
                if (is_string($mime) && $mime !== '') {
                    return strtolower(trim($mime));
                }
            }
        }

        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($filePath);
            if (is_string($mime) && $mime !== '') {
                return strtolower(trim($mime));
            }
        }

        return 'application/octet-stream';
    }

    /**
     * Verify real file signature (magic bytes) and detected MIME type match the extension.
     *
     * @return array{valid: bool, error: string, mime: string}
     */
    public static function validateSignatureAndMime(string $filePath, string $ext): array
    {
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return ['valid' => false, 'error' => 'Unable to read file for inspection.', 'mime' => ''];
        }
        $header = (string) fread($fh, 16);
        fclose($fh);

        $mime = self::detectMime($filePath);

        // Verify MIME against allowlist when known for extension
        if (isset(self::ALLOWED_MIMES[$ext])) {
            if (!in_array($mime, self::ALLOWED_MIMES[$ext], true)) {
                return ['valid' => false, 'error' => "MIME mismatch for .{$ext} (detected {$mime}).", 'mime' => $mime];
            }
        }

        // Magic-byte signature verification
        $sigOk = match ($ext) {
            'jpg', 'jpeg' => str_starts_with($header, "\xFF\xD8\xFF"),
            'png'         => str_starts_with($header, "\x89PNG\r\n\x1A\n"),
            'gif'         => str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a'),
            'webp'        => strlen($header) >= 12 && str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WEBP',
            'pdf'         => str_starts_with($header, '%PDF-'),
            'zip', 'docx', 'xlsx' => str_starts_with($header, "PK\x03\x04") || str_starts_with($header, "PK\x05\x06"),
            'txt', 'csv'  => !str_contains($header, "\x00"),
            default       => false,
        };

        if (!$sigOk) {
            return ['valid' => false, 'error' => "File signature does not match .{$ext} format.", 'mime' => $mime];
        }

        // Additional structural validation for images
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            $imgInfo = @getimagesize($filePath);
            if ($imgInfo === false || ($imgInfo[0] ?? 0) <= 0 || ($imgInfo[1] ?? 0) <= 0) {
                return ['valid' => false, 'error' => 'Invalid or corrupted image content.', 'mime' => $mime];
            }
        }

        // Verify plain text / CSV contains no NUL bytes anywhere
        if (in_array($ext, ['txt', 'csv'], true)) {
            $sample = (string) @file_get_contents($filePath, false, null, 0, 1024 * 1024);
            if (str_contains($sample, "\x00")) {
                return ['valid' => false, 'error' => 'Binary content is not allowed in text files.', 'mime' => $mime];
            }
        }

        return ['valid' => true, 'error' => '', 'mime' => $mime];
    }

    /**
     * Scan a file for malware indicators, polyglot script payloads, executable headers,
     * dangerous PDF actions, malicious archive entries, and optional ClamAV detection.
     *
     * @return array{clean: bool, reason: string}
     */
    public static function scanForMalware(string $filePath, string $ext): array
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return ['clean' => false, 'reason' => 'Unable to inspect file contents.'];
        }

        // 1. EICAR test virus signature
        if (str_contains($content, self::EICAR_SIGNATURE)) {
            return ['clean' => false, 'reason' => 'Malware signature detected (EICAR).'];
        }

        // 2. Executable magic bytes disguised as non-executable files
        $head4 = substr($content, 0, 4);
        $head2 = substr($content, 0, 2);
        if (
            $head2 === 'MZ' ||
            $head4 === "\x7FELF" ||
            in_array($head4, ["\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE", "\xCA\xFE\xBA\xBE"], true) ||
            str_starts_with($content, '#!')
        ) {
            return ['clean' => false, 'reason' => 'Executable binary content is not allowed.'];
        }

        // 3. Embedded PHP / script polyglots inside images, PDFs, or text/CSV uploads
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'txt', 'csv', 'pdf'], true)) {
            if (preg_match('/<\?(?:php|=)|\b__HALT_COMPILER\s*\(/i', $content)) {
                return ['clean' => false, 'reason' => 'Embedded server-side script payload detected.'];
            }
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'txt', 'csv'], true) && preg_match('/<\s*script\b/i', $content)) {
                return ['clean' => false, 'reason' => 'Embedded script tag detected.'];
            }
        }

        // 4. Dangerous active actions inside PDF documents
        if ($ext === 'pdf') {
            if (preg_match('/\/(?:JavaScript|JS|Launch)\b/i', $content)) {
                return ['clean' => false, 'reason' => 'PDF contains potentially dangerous active content (JavaScript/Launch).'];
            }
        }

        // 5. Inspect ZIP & OOXML archives (zip-slip, zip-bomb, embedded executables/macros)
        if (in_array($ext, ['zip', 'docx', 'xlsx'], true)) {
            $zipCheck = self::inspectArchive($filePath, $ext);
            if (!$zipCheck['clean']) {
                return $zipCheck;
            }
        }

        // 6. Optional ClamAV scan when CLAMAV_ENABLED=true
        $clamEnabled = function_exists('env') ? (bool) env('CLAMAV_ENABLED', false) : false;
        if ($clamEnabled) {
            $clamBin = function_exists('env') ? (string) env('CLAMAV_BINARY', 'clamscan') : 'clamscan';
            $clamBin = preg_replace('/[^a-zA-Z0-9_\-\.\/\\\\:]/', '', $clamBin) ?: 'clamscan';
            $out = [];
            $exitCode = 0;
            @exec(escapeshellarg($clamBin) . ' --no-summary --infected ' . escapeshellarg($filePath) . ' 2>&1', $out, $exitCode);
            if ($exitCode === 1) {
                return ['clean' => false, 'reason' => 'Malware detected by ClamAV scanner.'];
            }
            if ($exitCode !== 0 && $exitCode !== 1) {
                // Fail closed when ClamAV was explicitly enabled but failed to run
                return ['clean' => false, 'reason' => 'Malware scanner unavailable or returned an error.'];
            }
        }

        return ['clean' => true, 'reason' => ''];
    }

    /**
     * Inspect ZIP / DOCX / XLSX archive contents for zip-slip, zip-bombs, macros, and executables.
     *
     * @return array{clean: bool, reason: string}
     */
    protected static function inspectArchive(string $filePath, string $ext): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return ['clean' => false, 'reason' => 'Archive inspection unavailable (ZipArchive extension missing).'];
        }

        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return ['clean' => false, 'reason' => 'Invalid or corrupted archive file.'];
        }

        $maxEntries = 1000;
        $maxTotalBytes = 50 * 1024 * 1024; // 50 MB uncompressed cap
        $maxRatio = 100.0;
        $compressedSize = max(1, (int) @filesize($filePath));
        $totalUncompressed = 0;
        $hasContentTypes = false;
        $hasOfficeFolder = false;
        $officeFolder = $ext === 'docx' ? 'word/' : ($ext === 'xlsx' ? 'xl/' : '');

        if ($zip->numFiles > $maxEntries) {
            $zip->close();
            return ['clean' => false, 'reason' => 'Archive exceeds maximum permitted entry count.'];
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || !isset($stat['name'])) {
                continue;
            }

            $entryName = str_replace('\\', '/', $stat['name']);

            // Zip-slip / absolute path / drive-letter check
            if (
                str_starts_with($entryName, '/') ||
                preg_match('/^[a-zA-Z]:/', $entryName) ||
                preg_match('#(^|/)\.\.(/|$)#', $entryName)
            ) {
                $zip->close();
                return ['clean' => false, 'reason' => 'Archive contains illegal traversal path.'];
            }

            $totalUncompressed += max(0, (int) ($stat['size'] ?? 0));
            if ($totalUncompressed > $maxTotalBytes) {
                $zip->close();
                return ['clean' => false, 'reason' => 'Archive uncompressed size exceeds safety limit.'];
            }

            // Block macros & forbidden inner extensions
            $lowerEntry = strtolower($entryName);
            if (str_contains($lowerEntry, 'vbaproject.bin')) {
                $zip->close();
                return ['clean' => false, 'reason' => 'Office macros are not permitted.'];
            }

            $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
            if ($entryExt !== '' && in_array($entryExt, self::FORBIDDEN_EXTENSIONS, true) && !($officeFolder !== '' && $entryExt === 'xml')) {
                $zip->close();
                return ['clean' => false, 'reason' => "Archive contains forbidden file type (.{$entryExt})."];
            }

            if ($entryName === '[Content_Types].xml') {
                $hasContentTypes = true;
            }
            if ($officeFolder !== '' && str_starts_with($entryName, $officeFolder)) {
                $hasOfficeFolder = true;
            }
        }

        $zip->close();

        if (($totalUncompressed / $compressedSize) > $maxRatio) {
            return ['clean' => false, 'reason' => 'Suspicious archive compression ratio (potential zip bomb).'];
        }

        if ($officeFolder !== '' && (!$hasContentTypes || !$hasOfficeFolder)) {
            return ['clean' => false, 'reason' => "File does not match valid .{$ext} document structure."];
        }

        return ['clean' => true, 'reason' => ''];
    }

    /**
     * Run full server-side upload validation pipeline (filename, size, signature, MIME, malware).
     * Uses real disk filesize() rather than trusting client-reported $_FILES['size'].
     *
     * @return array{valid: bool, error: string, ext: string, mime: string, size: int}
     */
    public static function validateUpload(
        string $tmpPath,
        string $originalName,
        array $allowedExtensions = [],
        ?int $maxBytes = null
    ): array {
        $nameCheck = self::validateFilename($originalName, $allowedExtensions);
        if (!$nameCheck['valid']) {
            return ['valid' => false, 'error' => $nameCheck['error'], 'ext' => '', 'mime' => '', 'size' => 0];
        }
        $ext = $nameCheck['ext'];

        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return ['valid' => false, 'error' => 'Uploaded file cannot be read.', 'ext' => $ext, 'mime' => '', 'size' => 0];
        }

        // Always verify real file size on disk
        clearstatcache(true, $tmpPath);
        $actualSize = (int) @filesize($tmpPath);
        $limit = $maxBytes ?? (int) (function_exists('config') ? config('app.upload_max_bytes', 5 * 1024 * 1024) : 5 * 1024 * 1024);

        if ($actualSize <= 0 || $actualSize > $limit) {
            return ['valid' => false, 'error' => 'File size is empty or exceeds the maximum limit.', 'ext' => $ext, 'mime' => '', 'size' => $actualSize];
        }

        $sigCheck = self::validateSignatureAndMime($tmpPath, $ext);
        if (!$sigCheck['valid']) {
            return ['valid' => false, 'error' => $sigCheck['error'], 'ext' => $ext, 'mime' => $sigCheck['mime'], 'size' => $actualSize];
        }

        $scan = self::scanForMalware($tmpPath, $ext);
        if (!$scan['clean']) {
            if (function_exists('log_warning')) {
                log_warning('Blocked malicious/unsafe file upload', [
                    'filename' => Security::singleLine($originalName, 120),
                    'ext'      => $ext,
                    'reason'   => $scan['reason'],
                    'ip'       => Request::ip(),
                ]);
            }
            return ['valid' => false, 'error' => $scan['reason'], 'ext' => $ext, 'mime' => $sigCheck['mime'], 'size' => $actualSize];
        }

        return ['valid' => true, 'error' => '', 'ext' => $ext, 'mime' => $sigCheck['mime'], 'size' => $actualSize];
    }

    /**
     * Harden a storage/upload directory against script execution and direct browsing.
     * When $denyAll is true (for private storage/), denies ALL direct HTTP requests.
     */
    public static function ensureProtectedDirectory(string $dir, bool $denyAll = false): bool
    {
        $mode = $denyAll ? 0750 : 0755;
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            return false;
        }

        $guard = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($guard)) {
            if ($denyAll) {
                $rules = "# Auto-generated: private isolated storage — direct HTTP access strictly denied\n"
                    . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
                    . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
                    . "Options -ExecCGI -Indexes\n";
            } else {
                $rules = "# Auto-generated: uploads must never execute\n"
                    . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
                    . "<IfModule mod_php7.c>\n    php_flag engine off\n</IfModule>\n"
                    . "<FilesMatch \"(?i)\\.(php[0-9s]?|phtml|phar|pht|cgi|pl|py|sh|svgz?|html?)$\">\n"
                    . "    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n"
                    . "    <IfModule !mod_authz_core.c>\n        Order allow,deny\n        Deny from all\n    </IfModule>\n"
                    . "</FilesMatch>\n"
                    . "Options -ExecCGI -Indexes\n"
                    . "RemoveHandler .php .phtml .phar\n"
                    . "Header set X-Content-Type-Options \"nosniff\"\n"
                    . "Header set Content-Security-Policy \"default-src 'none'; sandbox\"\n";
            }
            @file_put_contents($guard, $rules);
        }

        $index = $dir . DIRECTORY_SEPARATOR . 'index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body></body></html>\n");
        }

        return true;
    }
}
