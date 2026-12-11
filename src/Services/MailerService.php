<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;

class MailerService
{
    public function send(
        string $recipientEmail,
        string $recipientName,
        string $subject,
        string $htmlBody,
        ?string $textBody = null,
        array $attachments = []
    ): void {
        $required = [
            'MAIL_HOST',
            'MAIL_PORT',
            'MAIL_USERNAME',
            'MAIL_PASSWORD',
            'MAIL_FROM_ADDRESS',
        ];
        $missing = array_values(array_filter(
            $required,
            static fn (string $name): bool => trim((string) ($_ENV[$name] ?? '')) === ''
        ));

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing required environment variable(s): ' . implode(', ', $missing) . '.'
            );
        }

        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid recipient email address is required.');
        }

        $fromAddress = trim((string) $_ENV['MAIL_FROM_ADDRESS']);
        if (!filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('MAIL_FROM_ADDRESS must be a valid email address.');
        }
        $fromDomain = strtolower((string) substr(strrchr($fromAddress, '@'), 1));
        if (in_array($fromDomain, ['example.com', 'example.org', 'example.net'], true)) {
            throw new RuntimeException(
                'MAIL_FROM_ADDRESS uses an example-domain placeholder and must be replaced with a sender address from a domain verified in SMTP2GO.'
            );
        }

        $port = filter_var($_ENV['MAIL_PORT'], FILTER_VALIDATE_INT);
        if ($port === false || $port < 1 || $port > 65535) {
            throw new RuntimeException('MAIL_PORT must be a valid TCP port.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = trim((string) $_ENV['MAIL_HOST']);
        $mail->Port = (int) $port;
        $mail->SMTPAuth = true;
        $mail->Username = (string) $_ENV['MAIL_USERNAME'];
        $mail->Password = (string) $_ENV['MAIL_PASSWORD'];
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->isHTML(true);

        $encryption = strtolower(trim((string) ($_ENV['MAIL_ENCRYPTION'] ?? 'tls')));
        if ($encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($encryption === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption !== 'none') {
            throw new RuntimeException('MAIL_ENCRYPTION must be "tls", "ssl", or "none".');
        } else {
            $mail->SMTPAutoTLS = false;
            $mail->SMTPSecure = '';
        }

        $debugLevel = filter_var($_ENV['MAIL_DEBUG'] ?? '0', FILTER_VALIDATE_INT);
        $mail->SMTPDebug = is_int($debugLevel) ? $debugLevel : SMTP::DEBUG_OFF;

        $fromName = trim((string) ($_ENV['MAIL_FROM_NAME'] ?? ''));
        $mail->setFrom($fromAddress, $fromName !== '' ? $fromName : 'MySankofa');

        $replyToAddress = trim((string) ($_ENV['MAIL_REPLY_TO_ADDRESS'] ?? ''));
        if ($replyToAddress !== '') {
            if (!filter_var($replyToAddress, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('MAIL_REPLY_TO_ADDRESS must be a valid email address.');
            }
            $replyToName = trim((string) ($_ENV['MAIL_REPLY_TO_NAME'] ?? ''));
            $mail->addReplyTo($replyToAddress, $replyToName);
        }

        $mail->addAddress($recipientEmail, $recipientName);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = $textBody ?? strip_tags($htmlBody);

        foreach ($attachments as $attachment) {
            if (!is_array($attachment) || empty($attachment['path'])) {
                throw new RuntimeException('Each email attachment must include a path.');
            }

            $path = (string) $attachment['path'];
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Email attachment does not exist or is not readable.');
            }

            $name = isset($attachment['name']) ? (string) $attachment['name'] : '';
            $encoding = isset($attachment['encoding'])
                ? (string) $attachment['encoding']
                : PHPMailer::ENCODING_BASE64;
            $mime = isset($attachment['mime'])
                ? (string) $attachment['mime']
                : 'application/octet-stream';
            $mail->addAttachment($path, $name, $encoding, $mime);
        }

        try {
            $mail->send();
        } catch (MailerException $error) {
            $smtpError = '';
            $smtp = $mail->getSMTPInstance();
            if ($smtp !== null) {
                $errorDetails = $smtp->getError();
                if (is_array($errorDetails) && is_string($errorDetails['error'] ?? null)) {
                    $smtpError = trim($errorDetails['error']);
                }
            }

            $detail = trim($mail->ErrorInfo);
            if ($smtpError !== '' && stripos($detail, $smtpError) === false) {
                $detail .= ($detail !== '' ? ' | ' : '') . $smtpError;
            }

            throw new RuntimeException(
                'Unable to send email: ' . ($detail !== '' ? $detail : $error->getMessage()),
                0,
                $error
            );
        }
    }
}
