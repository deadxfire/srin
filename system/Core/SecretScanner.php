<?php

namespace Core;

/**
 * ============================================================================
 * Srin Engine - Redacted Secret Scanner & Environment Hygiene Checker
 * ============================================================================
 * Developed by Arindam Makar
 *
 * Scans source files, staged Git changes, Git history, and .env configuration
 * posture for exposed credentials WITHOUT EVER displaying raw secret values.
 *
 * Usage via CLI:
 *   php srin secrets:scan
 *   php srin secrets:scan --staged --strict
 *   php srin secrets:scan --history --strict
 *   php srin secrets:scan --env-only
 */
class SecretScanner
{
    /**
     * Regex detection rules (label => pattern).
     * @var array<string, string>
     */
    protected const PATTERNS = [
        'Private Key Block'           => '/-----BEGIN (?:RSA |DSA |EC |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY-----/',
        'AWS Access Key ID'           => '/\b(?:AKIA|ASIA|ABIA|ACCA)[0-9A-Z]{16}\b/',
        'GitHub Token'                => '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}\b|\bgithub_pat_[A-Za-z0-9_]{22,}\b/',
        'Google API Key'              => '/\bAIza[0-9A-Za-z\-_]{35}\b/',
        'Slack Token'                 => '/\bxox[baprs]-[0-9A-Za-z\-]{10,}\b/',
        'Stripe Key'                  => '/\b(?:sk|rk)_(?:live|test)_[0-9A-Za-z]{16,}\b/',
        'SendGrid API Key'            => '/\bSG\.[A-Za-z0-9_\-]{20,}\.[A-Za-z0-9_\-]{20,}\b/',
        'Mailgun API Key'             => '/\bkey-[0-9a-zA-Z]{32}\b/',
        'Twilio Key/SID'              => '/\b(?:AC[0-9a-fA-F]{32}|SK[0-9a-fA-F]{32})\b/',
        'JWT Token'                   => '/\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b/',
        'Srin APP_KEY (base64)'       => '/\bAPP_KEY\s*=\s*["\']?base64:[A-Za-z0-9+\/=]{20,}["\']?/i',
        'Hardcoded Base64 Key'        => '/\bbase64:[A-Za-z0-9+\/=]{32,}\b/',
        'Bearer Token Header'         => '/(?i)Authorization:\s*Bearer\s+[A-Za-z0-9\-._~+\/]{20,}=*/',
        'DSN Connection Credential'   => '/(?i)(?:mysql|pgsql|postgres|mongodb(?:\+srv)?|redis|rediss|amqp|amqps):\/\/[^:\s\/"\'<>]+:[^@\s\/"\'<>]+@/',
        'Webhook URL'                 => '/https:\/\/(?:hooks\.slack\.com\/services\/|discord(?:app)?\.com\/api\/webhooks\/)[^\s"\']+/',
        'Secret Assignment'           => '/(?i)\b(?:DB_PASSWORD|MAIL_PASSWORD|AUTH_PEPPER|SMTP_PASS(?:WORD)?|API_KEY|API_SECRET|SECRET_KEY|ACCESS_TOKEN|PRIVATE_KEY|CLIENT_SECRET)\s*[:=]\s*["\']?([^\s"\'#;<>,)]+)["\']?/',
    ];

    /**
     * Sensitive filename patterns that should never be tracked/committed.
     */
    protected const FORBIDDEN_TRACKED_FILE = '/(?i)(?:^|\/)(?:\.env(?!\.example$)(?:\..*)?|.+\.(?:sqlite[0-9]?|db|log|pem|key|p12|pfx|crt|cer|csr|jks|kdbx|sql|bak))$/';

    /**
     * Paths skipped during working-tree scans.
     */
    protected const SKIP_PREFIXES = [
        '.git/',
        'system/Others/phpmailer/',
        'system/Others/composer/',
        'system/Others/cache/',
        'system/Others/temp/',
        'system/Others/logs/',
        'storage/uploads/',
    ];

    /**
     * Binary extensions skipped during content scans.
     */
    protected const SKIP_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'svg', 'svgz',
        'woff', 'woff2', 'ttf', 'eot', 'otf', 'pdf', 'zip', 'tar', 'gz',
        'sqlite', 'sqlite-journal', 'sqlite-wal', 'sqlite-shm', 'db',
        'mp3', 'mp4', 'webm', 'ogg',
    ];

    /**
     * Determine whether an assigned value is an obvious placeholder/expression.
     */
    public static function isPlaceholder(string $value): bool
    {
        $clean = strtolower(trim($value, "\"' \t\r\n"));
        if ($clean === '') {
            return true;
        }

        $known = [
            'null', 'none', 'empty', 'false', 'true', 'changeme', 'change_me',
            'your_app_password', 'your_password', 'your_api_key', 'your_secret',
            'your-secret', 'your_secret_key', 'your_token', 'secret', 'password',
            'example', 'sample', 'placeholder', 'xxx', 'xxxx', '...', 'redacted',
            '[redacted]', 'your_email@gmail.com', 'mysite.com', '123456',
        ];
        if (in_array($clean, $known, true)) {
            return true;
        }

        if (preg_match('/^(?:your_|my_|<|\$|getenv\(|env\(|config\(|\{\{|\[\[|\[redacted|example|dummy|test_|placeholder|change_?me)/i', $clean)) {
            return true;
        }

        if (str_contains($clean, 'example') || str_contains($clean, 'redacted')) {
            return true;
        }

        return false;
    }

    /**
     * Scan a single text line and return rule names matched (never secret values).
     *
     * @return array<int, string>
     */
    public static function scanLine(string $line, string $filePath = ''): array
    {
        $trimmed = ltrim($line);
        // Ignore pure comment lines documenting placeholder syntax in .env.example or markdown examples
        $isDocOrExample = str_ends_with(strtolower($filePath), '.env.example')
            || str_ends_with(strtolower($filePath), '.md');

        $findings = [];
        foreach (self::PATTERNS as $label => $regex) {
            if (!preg_match($regex, $line, $m)) {
                continue;
            }

            if ($label === 'Secret Assignment') {
                $rhs = (string) ($m[1] ?? '');
                if (self::isPlaceholder($rhs)) {
                    continue;
                }
                // Skip pure variable/code references like DB_PASSWORD=$password or DB_PASSWORD=env(...)
                if (preg_match('/^(\$[a-zA-Z_]|env\(|config\(|getenv\(|array|string|null|false|true|\[)/i', $rhs)) {
                    continue;
                }
                // Skip commented placeholder examples in .env.example / markdown
                if ($isDocOrExample && (str_starts_with($trimmed, '#') || str_contains(strtolower($line), 'secret'))) {
                    continue;
                }
                // Skip obvious underscore placeholder words (e.g. secret_password) inside docs templates
                if (str_starts_with(str_replace('\\', '/', $filePath), 'Pages/docs/') && preg_match('/^secret_[a-z_]+$/i', $rhs)) {
                    continue;
                }
            }

            if ($label === 'DSN Connection Credential' && $isDocOrExample) {
                if (preg_match('/\/\/(?:user|username|root|admin|postgres):(?:pass|password|secret|your_password)@/i', $line)) {
                    continue;
                }
            }

            // Skip literal regex definitions inside scanner/log-redactor source files
            if (
                str_contains($filePath, 'Core/SecretScanner.php')
                || str_contains($filePath, 'Core/Log.php')
                || str_contains($filePath, '.gitleaks.toml')
            ) {
                continue;
            }

            $findings[] = $label;
        }

        return $findings;
    }

    /**
     * Scan working tree files for exposed secrets (redacted findings only).
     *
     * @return array<int, array{file: string, line: int, rule: string}>
     */
    public static function scanDirectory(string $rootDir): array
    {
        $rootNorm = rtrim(str_replace('\\', '/', $rootDir), '/');
        $findings = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($rootNorm, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $full = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($full, strlen($rootNorm)), '/');

            if ($rel === '.env') {
                continue; // Audited via auditEnvFile()
            }

            $skip = false;
            foreach (self::SKIP_PREFIXES as $prefix) {
                if (str_starts_with($rel, $prefix)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            $ext = strtolower($file->getExtension());
            if (in_array($ext, self::SKIP_EXTENSIONS, true) || $file->getSize() > 2 * 1024 * 1024) {
                continue;
            }

            $lines = @file($full, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                continue;
            }

            foreach ($lines as $idx => $line) {
                foreach (self::scanLine($line, $rel) as $rule) {
                    $findings[] = [
                        'file' => $rel,
                        'line' => $idx + 1,
                        'rule' => $rule,
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * Scan Git staged files & diffs (for pre-commit hooks).
     *
     * @return array<int, array{file: string, line: int, rule: string}>
     */
    public static function scanStaged(string $rootDir): array
    {
        $findings = [];
        $filesOut = (string) shell_exec('git -C ' . escapeshellarg($rootDir) . ' diff --cached --name-only --diff-filter=ACMR 2>&1');
        $stagedFiles = array_filter(array_map('trim', explode("\n", $filesOut)));

        foreach ($stagedFiles as $file) {
            if (preg_match(self::FORBIDDEN_TRACKED_FILE, $file)) {
                $findings[] = [
                    'file' => $file,
                    'line' => 0,
                    'rule' => 'Forbidden Sensitive File Staged',
                ];
            }
        }

        $diffOut = (string) shell_exec('git -C ' . escapeshellarg($rootDir) . ' diff --cached -U0 --no-color 2>&1');
        $currentFile = '';
        foreach (explode("\n", $diffOut) as $line) {
            if (str_starts_with($line, '+++ b/')) {
                $currentFile = trim(substr($line, 6));
                continue;
            }
            if (!str_starts_with($line, '+') || str_starts_with($line, '+++')) {
                continue;
            }
            $content = substr($line, 1);
            foreach (self::scanLine($content, $currentFile) as $rule) {
                $findings[] = [
                    'file' => $currentFile,
                    'line' => 0,
                    'rule' => $rule,
                ];
            }
        }

        return $findings;
    }

    /**
     * Scan full Git commit history across all branches/tags (redacted).
     *
     * @return array<int, array{commit: string, file: string, rule: string}>
     */
    public static function scanHistory(string $rootDir): array
    {
        $findings = [];
        $seen = [];
        $cmd = 'git -C ' . escapeshellarg($rootDir) . ' log --all -p --no-color 2>&1';
        $proc = popen($cmd, 'r');
        if (!$proc) {
            return $findings;
        }

        $commit = '';
        $file = '';
        while (($line = fgets($proc)) !== false) {
            if (str_starts_with($line, 'commit ')) {
                $commit = substr(trim(substr($line, 7)), 0, 7);
                continue;
            }
            if (str_starts_with($line, '+++ b/')) {
                $file = trim(substr($line, 6));
                if (preg_match(self::FORBIDDEN_TRACKED_FILE, $file)) {
                    $sig = "{$commit}|{$file}|Forbidden Sensitive File";
                    if (!isset($seen[$sig])) {
                        $seen[$sig] = true;
                        $findings[] = ['commit' => $commit, 'file' => $file, 'rule' => 'Forbidden Sensitive File'];
                    }
                }
                continue;
            }
            if (!str_starts_with($line, '+') || str_starts_with($line, '+++')) {
                continue;
            }
            $content = substr($line, 1);
            foreach (self::scanLine($content, $file) as $rule) {
                $sig = "{$commit}|{$file}|{$rule}";
                if (!isset($seen[$sig])) {
                    $seen[$sig] = true;
                    $findings[] = ['commit' => $commit, 'file' => $file, 'rule' => $rule];
                }
            }
        }
        pclose($proc);

        return $findings;
    }

    /**
     * Audit .env security posture without ever returning or printing secret values.
     *
     * @return array{exists: bool, tracked: bool, issues: array<int, string>, warnings: array<int, string>}
     */
    public static function auditEnvFile(string $rootDir): array
    {
        $envPath = rtrim($rootDir, '/\\') . '/.env';
        $issues = [];
        $warnings = [];

        $trackedOut = trim((string) shell_exec('git -C ' . escapeshellarg($rootDir) . ' ls-files -- .env 2>&1'));
        $isTracked = ($trackedOut === '.env');
        if ($isTracked) {
            $issues[] = '.env is tracked by Git! Remove it immediately with `git rm --cached .env` and rotate every credential.';
        }

        if (!file_exists($envPath)) {
            $warnings[] = '.env file not found (copy .env.example or run `php srin init`).';
            return ['exists' => false, 'tracked' => $isTracked, 'issues' => $issues, 'warnings' => $warnings];
        }

        $parsed = [];
        foreach (file($envPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '#') || !str_contains($t, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $t, 2);
            $k = trim(preg_replace('/^export\s+/', '', trim($k)) ?? '');
            $parsed[$k] = trim($v, " \t\"'");
        }

        $appEnv = strtolower($parsed['APP_ENV'] ?? 'production');
        $appDebug = strtolower($parsed['APP_DEBUG'] ?? 'false');
        $appKey = $parsed['APP_KEY'] ?? '';

        if ($appKey === '') {
            $issues[] = 'APP_KEY is empty. Run `php srin key:generate` to generate a 256-bit key.';
        } elseif (!str_starts_with($appKey, 'base64:')) {
            $warnings[] = 'APP_KEY does not use the recommended `base64:` 256-bit format.';
        } else {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded === false || strlen($decoded) < 32) {
                $issues[] = 'APP_KEY base64 value is invalid or shorter than 32 bytes.';
            }
        }

        if ($appEnv === 'production' && in_array($appDebug, ['true', '1', 'yes', 'on'], true)) {
            $issues[] = 'APP_DEBUG=true while APP_ENV=production! Set APP_DEBUG=false immediately.';
        }

        if ($appEnv === 'production' && strtolower($parsed['MAIL_DRIVER'] ?? '') === 'log') {
            $warnings[] = 'MAIL_DRIVER=log in production writes email bodies (potential tokens/reset links) to disk.';
        }

        if ($appEnv === 'production' && ($parsed['AUTH_PEPPER'] ?? '') === '') {
            $warnings[] = 'AUTH_PEPPER is not configured (optional recommended defense-in-depth for password hashes).';
        }

        // Check POSIX permissions on Linux/macOS
        if (DIRECTORY_SEPARATOR === '/') {
            $perms = fileperms($envPath) & 0777;
            if (($perms & 0077) !== 0) {
                $issues[] = sprintf('.env permissions are overly permissive (%04o). Run `chmod 600 .env`.', $perms);
            }
        }

        // Check .gitignore protects .env
        $gitignorePath = rtrim($rootDir, '/\\') . '/.gitignore';
        $gitignore = file_exists($gitignorePath) ? (string) file_get_contents($gitignorePath) : '';
        if (!preg_match('/^\s*\.env\s*$/m', $gitignore)) {
            $issues[] = '.gitignore does not explicitly exclude `.env`.';
        }

        return [
            'exists'   => true,
            'tracked'  => $isTracked,
            'issues'   => $issues,
            'warnings' => $warnings,
        ];
    }
}
