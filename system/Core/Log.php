<?php

namespace Core;

/**
 * ============================================================================
 * Srin Engine - Logging Subsystem
 * ============================================================================
 * Developed by Arindam Makar
 * 
 * Simple, high-speed, file-based logger.
 * Stores logs by default in Others/logs/srin.log.
 * Can be inspected in terminal via `php srin logs`.
 * ============================================================================
 */
class Log
{
    /**
     * Custom log directory path (defaults to Others/logs).
     */
    protected static string $logDir = '';

    /**
     * Resolve the log directory path and ensure it exists.
     */
    public static function getLogDir(): string
    {
        if (self::$logDir === '') {
            self::$logDir = dirname(__DIR__, 2) . '/system/Others/logs';
        }
        if (!is_dir(self::$logDir)) {
            @mkdir(self::$logDir, 0750, true);
        }
        $ht = self::$logDir . '/.htaccess';
        if (!file_exists($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n");
        }
        $index = self::$logDir . '/index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body></body></html>\n");
        }
        return self::$logDir;
    }

    /**
     * Get path to the main application log file.
     */
    public static function getLogFile(): string
    {
        return self::getLogDir() . '/srin.log';
    }

    /**
     * Sensitive context keys whose values are always redacted before writing to logs.
     * @var array<int, string>
     */
    protected const REDACTED_KEYS = [
        'password', 'passwd', 'pwd', 'pass', 'secret', 'client_secret', 'app_key',
        'api_key', 'apikey', 'api_secret', 'token', 'access_token', 'refresh_token',
        'id_token', 'auth_token', 'csrf', '_token', 'csrf_token', 'pepper', 'auth_pepper',
        'authorization', 'auth', 'cookie', 'set-cookie', 'set_cookie', 'session',
        'session_id', 'private_key', 'smtp_password', 'mail_password', 'db_password',
        'credit_card', 'card_number', 'cvv', 'cvc', 'ssn', 'otp', 'pin', 'signature',
    ];

    /**
     * Redact known secret patterns inside free-form log strings.
     */
    public static function redactText(string $text): string
    {
        $patterns = [
            '/-----BEGIN (?:RSA |DSA |EC |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s' => '[REDACTED_PRIVATE_KEY]',
            '/-----BEGIN (?:RSA |DSA |EC |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY-----/'                                      => '[REDACTED_PRIVATE_KEY]',
            '/(?i)(Authorization\s*:\s*(?:Bearer|Basic|Digest)\s+)[^\s"\',;]+/'                                             => '$1[REDACTED]',
            '/(?i)\bBearer\s+[A-Za-z0-9\-._~+\/]{16,}=*/'                                                                    => 'Bearer [REDACTED]',
            '/\b(?:AKIA|ASIA|ABIA|ACCA)[0-9A-Z]{16}\b/'                                                                     => '[REDACTED_AWS_KEY]',
            '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}\b|\bgithub_pat_[A-Za-z0-9_]{22,}\b/'                              => '[REDACTED_GITHUB_TOKEN]',
            '/\bAIza[0-9A-Za-z\-_]{35}\b/'                                                                                  => '[REDACTED_GOOGLE_KEY]',
            '/\bxox[baprs]-[0-9A-Za-z\-]{10,}\b/'                                                                           => '[REDACTED_SLACK_TOKEN]',
            '/\b(?:sk|rk)_(?:live|test)_[0-9A-Za-z]{16,}\b/'                                                                => '[REDACTED_STRIPE_KEY]',
            '/\bSG\.[A-Za-z0-9_\-]{20,}\.[A-Za-z0-9_\-]{20,}\b/'                                                            => '[REDACTED_SENDGRID_KEY]',
            '/\bkey-[0-9a-zA-Z]{32}\b/'                                                                                     => '[REDACTED_MAILGUN_KEY]',
            '/\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b/'                                     => '[REDACTED_JWT]',
            '/\bbase64:[A-Za-z0-9+\/=]{20,}\b/'                                                                             => 'base64:[REDACTED]',
            '/(?i)((?:mysql|pgsql|postgres|mongodb(?:\+srv)?|redis|rediss|amqp|amqps):\/\/[^:\s\/"\'<>]+:)[^@\s\/"\'<>]+(@)/' => '$1[REDACTED]$2',
            '/(?i)\b((?:APP_KEY|DB_PASSWORD|MAIL_PASSWORD|AUTH_PEPPER|SMTP_PASS(?:WORD)?|API_KEY|API_SECRET|SECRET_KEY|ACCESS_TOKEN|PRIVATE_KEY|CLIENT_SECRET|PASSWORD|PASSWD)\s*[:=]\s*["\']?)[^\s"\'&,;]+/' => '$1[REDACTED]',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }

    /**
     * Recursively redact sensitive keys and secret patterns in log context arrays.
     */
    public static function redactContext(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null) {
            $normalized = strtolower(trim($key));
            foreach (self::REDACTED_KEYS as $sensitive) {
                if ($normalized === $sensitive || str_contains($normalized, 'password') || str_contains($normalized, 'secret') || str_contains($normalized, 'token') || str_ends_with($normalized, '_key')) {
                    return '[REDACTED]';
                }
            }
        }

        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                $clean[$k] = self::redactContext($v, is_string($k) ? $k : null);
            }
            return $clean;
        }

        if (is_string($value)) {
            return self::redactText($value);
        }

        return $value;
    }

    /**
     * Write an entry to the log file.
     * Enforces single-line sanitization and automatic secret redaction.
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        $file = self::getLogFile();
        $isNew = !file_exists($file);
        $timestamp = date('Y-m-d H:i:s');
        $levelUpper = strtoupper(Security::singleLine($level, 32));
        $safeMessage = self::redactText(Security::singleLine($message, 5000));

        $contextStr = '';
        if (!empty($context)) {
            $redacted = self::redactContext($context);
            $encoded = json_encode($redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded !== false) {
                $contextStr = ' ' . Security::singleLine($encoded, 10000);
            }
        }

        $entry = "[{$timestamp}] {$levelUpper}: {$safeMessage}{$contextStr}" . PHP_EOL;

        @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);
        if ($isNew) {
            @chmod($file, 0640);
        }
    }

    /**
     * Log an informational message.
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /**
     * Log an error event.
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /**
     * Log a warning event.
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /**
     * Log a debug trace message.
     */
    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /**
     * Clear the main application log file.
     */
    public static function clear(): bool
    {
        $file = self::getLogFile();
        if (file_exists($file)) {
            return @file_put_contents($file, '') !== false;
        }
        return true;
    }
}

