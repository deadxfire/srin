<?php

namespace Core;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use Throwable;

class Mailer
{
    /**
     * Send an email.
     *
     * @param array $options [
     *     'to'         => 'recipient@example.com',
     *     'subject'    => 'Email Subject',
     *     'body'       => 'Email content or HTML',
     *     'is_html'    => true|false (optional, default: true),
     *     'from'       => 'custom@example.com' (optional),
     *     'from_name'  => 'Custom Name' (optional),
     *     'reply_to'   => 'user@example.com' (optional),
     *     'reply_name' => 'User Name' (optional)
     * ]
     * @return array ['success' => bool, 'message' => string]
     */
    public static function send(array $options): array
    {
        $driver = config('mail.driver', 'log');

        $to = Security::singleLine((string) ($options['to'] ?? config('mail.admin_email', '')));
        $subject = Security::singleLine((string) ($options['subject'] ?? 'Notification'));
        $body = $options['body'] ?? ($options['message'] ?? '');
        $isHtml = $options['is_html'] ?? true;
        $fromEmail = Security::singleLine((string) ($options['from'] ?? config('mail.from.address', 'noreply@example.com')));
        $fromName = trim(str_replace(['<', '>', '"'], '', Security::singleLine((string) ($options['from_name'] ?? config('mail.from.name', 'My Website')))));
        $replyTo = $options['reply_to'] ?? null;
        $replyName = trim(str_replace(['<', '>', '"'], '', Security::singleLine((string) ($options['reply_name'] ?? ''))));
        $attachments = [];
        if (!empty($options['attachment']) && is_string($options['attachment'])) {
            $attachments[] = $options['attachment'];
        }
        if (!empty($options['attachments']) && is_array($options['attachments'])) {
            foreach ($options['attachments'] as $att) {
                if (is_string($att) && $att !== '') {
                    $attachments[] = $att;
                }
            }
        }

        if (empty($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Recipient email (to) is invalid or required.'];
        }

        if (empty($fromEmail) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Sender email (from) is invalid.'];
        }

        if ($replyTo !== null && trim((string) $replyTo) !== '') {
            $rawReplyTo = (string) $replyTo;
            if (str_contains($rawReplyTo, "\r") || str_contains($rawReplyTo, "\n") || !filter_var(trim($rawReplyTo), FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Reply-to email is invalid.'];
            }
            $replyTo = Security::singleLine($rawReplyTo);
            if (!filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Reply-to email is invalid.'];
            }
        } else {
            $replyTo = null;
        }

        // Driver: 'log' - for local testing without mail server
        if ($driver === 'log') {
            return self::sendViaLog($to, $subject, $body, $fromEmail, $fromName, $replyTo, $replyName);
        }

        // Driver: 'mail' - native PHP mail()
        if ($driver === 'mail') {
            return self::sendViaNativeMail($to, $subject, $body, $fromEmail, $fromName, $replyTo, $isHtml, $replyName);
        }

        // Driver: 'smtp' - via Composer PHPMailer
        if ($driver === 'smtp') {
            if (!class_exists(PHPMailer::class)) {
                Log::warning('Mail driver is "smtp" but PHPMailer is not installed. Falling back to native PHP mail().');
                return self::sendViaNativeMail($to, $subject, $body, $fromEmail, $fromName, $replyTo, $isHtml, $replyName);
            }

            $smtp = config('mail.smtp', []);
            $smtpHost = strtolower(trim((string) ($smtp['host'] ?? '')));
            $isLocalRelay = in_array($smtpHost, ['localhost', '127.0.0.1', '::1', ''], true);
            $hasCredentials = trim((string) ($smtp['username'] ?? '')) !== '' && (string) ($smtp['password'] ?? '') !== '';

            // Remote well-known SMTP relays (e.g. Gmail, Office 365, SendGrid) always require credentials.
            // If credentials are completely missing, warn and fall back to native mail.
            // Local relays (Mailpit/MailHog on 127.0.0.1) legitimately need no auth.
            if (!$isLocalRelay && !$hasCredentials && in_array($smtpHost, ['smtp.gmail.com', 'smtp.office365.com', 'smtp.mailgun.org', 'smtp.sendgrid.net'], true)) {
                Log::warning('Mail driver is "smtp" but MAIL_USERNAME/MAIL_PASSWORD are not set for ' . $smtpHost . '. Falling back to native PHP mail().');
                return self::sendViaNativeMail($to, $subject, $body, $fromEmail, $fromName, $replyTo, $isHtml, $replyName);
            }

            return self::sendViaPHPMailer($to, $subject, $body, $fromEmail, $fromName, $replyTo, $replyName, $isHtml, $attachments);
        }

        // Fallback to native mail if driver is unrecognized
        return self::sendViaNativeMail($to, $subject, $body, $fromEmail, $fromName, $replyTo, $isHtml, $replyName);
    }

    /**
     * Send email via PHPMailer.
     */
    protected static function sendViaPHPMailer(
        string $to,
        string $subject,
        string $body,
        string $fromEmail,
        string $fromName,
        ?string $replyTo,
        string $replyName,
        bool $isHtml,
        array $attachments = []
    ): array {
        $to        = Security::singleLine($to);
        $fromEmail = Security::singleLine($fromEmail);
        $fromName  = trim(str_replace(['<', '>', '"'], '', Security::singleLine($fromName)));
        $subject   = Security::singleLine($subject);
        $replyName = trim(str_replace(['<', '>', '"'], '', Security::singleLine($replyName)));

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address (to).'];
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid sender email address (from).'];
        }

        if ($replyTo !== null && trim($replyTo) !== '') {
            $rawReplyTo = (string) $replyTo;
            if (str_contains($rawReplyTo, "\r") || str_contains($rawReplyTo, "\n") || !filter_var(trim($rawReplyTo), FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Reply-to email is invalid.'];
            }
            $replyTo = Security::singleLine($rawReplyTo);
            if (!filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Invalid reply-to email address.'];
            }
        } else {
            $replyTo = null;
        }

        $smtpConfig = config('mail.smtp', []);
        $host       = trim((string) ($smtpConfig['host'] ?? 'localhost'));
        $port       = (int) ($smtpConfig['port'] ?? 587);
        $username   = trim((string) ($smtpConfig['username'] ?? ''));
        $password   = (string) ($smtpConfig['password'] ?? '');
        $timeout    = (int) ($smtpConfig['timeout'] ?? 10);
        $rawEnc     = strtolower(trim((string) ($smtpConfig['encryption'] ?? '')));

        $smtpHostLower = strtolower($host);
        $isLocalRelay  = in_array($smtpHostLower, ['localhost', '127.0.0.1', '::1', ''], true);
        $hasAuth       = ($username !== '' && $password !== '');

        // Resolve encryption mode
        if (in_array($rawEnc, ['none', 'null', 'false', 'off', '0', 'no', ''], true)) {
            $encryption = 'none';
        } elseif ($rawEnc === 'ssl' || $rawEnc === 'smtps') {
            $encryption = 'ssl';
        } else {
            $encryption = 'tls';
        }

        // On local relays with standard non-SSL mock ports (e.g. 1025, 2525, 8025, 1026, 11025),
        // default/enforced TLS is often a copy-paste artifact from .env.example (smtp.gmail.com).
        // If not explicitly SSL (465), don't mandate STARTTLS on these ports unless configured.
        if ($isLocalRelay && in_array($port, [1025, 2525, 8025, 1026, 11025], true) && $encryption === 'tls') {
            $encryption = 'none';
        }

        $setupMailer = function (PHPMailer $mail, string $enc) use (
            $host, $port, $hasAuth, $username, $password, $timeout, $isLocalRelay,
            $fromEmail, $fromName, $to, $replyTo, $replyName, $subject, $body, $isHtml, $attachments
        ): void {
            $mail->isSMTP();
            $mail->Host     = $host;
            $mail->Port     = $port;
            $mail->Timeout  = $timeout;
            $mail->SMTPAuth = $hasAuth;

            if ($hasAuth) {
                $mail->Username = $username;
                $mail->Password = $password;
            } else {
                $mail->Username = '';
                $mail->Password = '';
            }

            if ($enc === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                $mail->SMTPAutoTLS = false;
            } elseif ($enc === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                $mail->SMTPAutoTLS = true;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            // Local development relays often use self-signed certificates or don't match hostnames
            if ($isLocalRelay) {
                $mail->SMTPOptions = [
                    'ssl' => [
                        'verify_peer'       => false,
                        'verify_peer_name'  => false,
                        'allow_self_signed' => true,
                    ],
                ];
            }

            // Sender & Recipient
            $mail->setFrom($fromEmail, $fromName);
            $mail->addAddress($to);

            if ($replyTo) {
                $mail->addReplyTo($replyTo, $replyName);
            }

            // Content
            $mail->isHTML($isHtml);
            $mail->Subject = $subject;
            $mail->Body    = $body;
            if ($isHtml) {
                $mail->AltBody = strip_tags($body);
            }

            // Attachments: strictly allow ONLY validated files inside storage/uploads/ or assets/
            // (prevents accidentally emailing .env, Config/, database/, or source files)
            if (!empty($attachments)) {
                $baseRoot = dirname(__DIR__, 2);
                $allowedDirs = array_filter([
                    realpath($baseRoot . '/storage/uploads'),
                    realpath($baseRoot . '/assets'),
                ]);

                foreach ($attachments as $attPath) {
                    $realAtt = realpath($attPath);
                    if (!$realAtt || !is_file($realAtt)) {
                        continue;
                    }

                    $inAllowedDir = false;
                    foreach ($allowedDirs as $dir) {
                        if (str_starts_with($realAtt, $dir . DIRECTORY_SEPARATOR)) {
                            $inAllowedDir = true;
                            break;
                        }
                    }
                    if (!$inAllowedDir) {
                        continue;
                    }

                    $baseName = basename($realAtt);
                    $ext = strtolower(pathinfo($realAtt, PATHINFO_EXTENSION));
                    if (str_starts_with($baseName, '.') || in_array($ext, FileGuard::FORBIDDEN_EXTENSIONS, true)) {
                        continue;
                    }

                    $safeFilename = FileGuard::sanitizeDownloadFilename($baseName, 'attachment');
                    $mail->addAttachment($realAtt, $safeFilename);
                }
            }
        };

        $mail = new PHPMailer(true);

        try {
            $setupMailer($mail, $encryption);
            $mail->send();
            return ['success' => true, 'message' => 'Email sent successfully via SMTP.'];
        } catch (Throwable $e) {
            // Auto-fallback: If STARTTLS command was rejected / not implemented by the server,
            // retry once with encryption disabled so local mock relays (Mailpit, MailHog, etc.) don't fail.
            if ($encryption === 'tls' && (str_contains($e->getMessage(), 'STARTTLS') || str_contains($mail->ErrorInfo, 'STARTTLS'))) {
                Log::notice("SMTP server at {$host}:{$port} does not implement STARTTLS. Retrying dispatch without TLS encryption.");
                try {
                    $retryMail = new PHPMailer(true);
                    $setupMailer($retryMail, 'none');
                    $retryMail->send();
                    return ['success' => true, 'message' => 'Email sent successfully via SMTP (without TLS).'];
                } catch (Throwable $retryException) {
                    return ['success' => false, 'message' => 'Mailer Error: ' . $retryMail->ErrorInfo . ' (' . $retryException->getMessage() . ')'];
                }
            }

            return ['success' => false, 'message' => 'Mailer Error: ' . $mail->ErrorInfo . ' (' . $e->getMessage() . ')'];
        }
    }

    /**
     * Send email via native PHP mail() function.
     */
    protected static function sendViaNativeMail(
        string $to,
        string $subject,
        string $body,
        string $fromEmail,
        string $fromName,
        ?string $replyTo,
        bool $isHtml,
        string $replyName = ''
    ): array {
        // Sanitize and validate header fields against CRLF injection / Bcc injection
        $to        = Security::singleLine($to);
        $fromEmail = Security::singleLine($fromEmail);
        $fromName  = trim(str_replace(['<', '>', '"'], '', Security::singleLine($fromName)));
        $subject   = Security::singleLine($subject);
        $replyName = trim(str_replace(['<', '>', '"'], '', Security::singleLine($replyName)));

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address (to).'];
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid sender email address (from).'];
        }

        if ($replyTo !== null && trim($replyTo) !== '') {
            $rawReplyTo = (string) $replyTo;
            if (str_contains($rawReplyTo, "\r") || str_contains($rawReplyTo, "\n") || !filter_var(trim($rawReplyTo), FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Invalid reply-to email address.'];
            }
            $replyTo = Security::singleLine($rawReplyTo);
            if (!filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Invalid reply-to email address.'];
            }
        } else {
            $replyTo = null;
        }

        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = $isHtml ? 'Content-type: text/html; charset=UTF-8' : 'Content-type: text/plain; charset=UTF-8';
        $headers[] = $fromName !== '' ? "From: {$fromName} <{$fromEmail}>" : "From: <{$fromEmail}>";

        if ($replyTo !== null) {
            $headers[] = $replyName !== '' ? "Reply-To: {$replyName} <{$replyTo}>" : "Reply-To: <{$replyTo}>";
        }

        $headers[] = 'X-Mailer: PHP/' . phpversion();

        $success = @mail($to, $subject, $body, implode("\r\n", $headers));

        if ($success) {
            return ['success' => true, 'message' => 'Email sent successfully via native PHP mail.'];
        }

        return ['success' => false, 'message' => 'Native PHP mail() failed to dispatch the message.'];
    }

    /**
     * Local testing log driver.
     */
    protected static function sendViaLog(
        string $to,
        string $subject,
        string $body,
        string $fromEmail,
        string $fromName,
        ?string $replyTo,
        string $replyName = ''
    ): array {
        // Sanitize and validate header values against log injection
        $to        = Security::singleLine($to);
        $fromEmail = Security::singleLine($fromEmail);
        $fromName  = trim(str_replace(['<', '>', '"'], '', Security::singleLine($fromName)));
        $subject   = Security::singleLine($subject);
        $replyName = trim(str_replace(['<', '>', '"'], '', Security::singleLine($replyName)));

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address (to).'];
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid sender email address (from).'];
        }

        if ($replyTo !== null && trim($replyTo) !== '') {
            $rawReplyTo = (string) $replyTo;
            if (str_contains($rawReplyTo, "\r") || str_contains($rawReplyTo, "\n") || !filter_var(trim($rawReplyTo), FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Invalid reply-to email address.'];
            }
            $replyTo = Security::singleLine($rawReplyTo);
            if (!filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'message' => 'Invalid reply-to email address.'];
            }
        } else {
            $replyTo = null;
        }

        $logDir = Log::getLogDir();
        $logFile = $logDir . '/mail.log';
        $isNew = !file_exists($logFile);
        $timestamp = date('Y-m-d H:i:s');
        $divider = str_repeat('-', 50);

        if (strtolower((string) config('app.env', 'production')) === 'production') {
            Log::warning('MAIL_DRIVER=log is active in production; email bodies may contain sensitive tokens.');
        }

        $safeBody = Log::redactText($body);
        $fromDisplay = $fromName !== '' ? "{$fromName} <{$fromEmail}>" : "<{$fromEmail}>";
        $replyDisplay = '';
        if ($replyTo !== null) {
            $replyDisplay = $replyName !== '' ? "{$replyName} <{$replyTo}>" : "<{$replyTo}>";
        }

        $logEntry = <<<LOG
{$divider}
[{$timestamp}] MAIL DISPATCHED (LOG DRIVER)
To: {$to}
From: {$fromDisplay}
Reply-To: {$replyDisplay}
Subject: {$subject}
Body:
{$safeBody}
{$divider}

LOG;

        file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
        if ($isNew) {
            @chmod($logFile, 0600);
        }

        return [
            'success' => true,
            'message' => 'Email recorded to system/Others/logs/mail.log (Mail Driver is set to "log").',
        ];
    }
}
