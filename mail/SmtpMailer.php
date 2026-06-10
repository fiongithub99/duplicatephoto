<?php
declare(strict_types=1);

final class SmtpMailer
{
    public function __construct(private readonly array $config)
    {
    }

    public function send(string $recipient, string $subject, string $message): array
    {
        $connection = @fsockopen(
            (string) $this->config['host'],
            (int) $this->config['port'],
            $errno,
            $errstr,
            (int) $this->config['timeout']
        );

        if (!$connection) {
            return ['ok' => false, 'detail' => 'SMTP connection failed: ' . $errstr . ' (' . $errno . ')'];
        }

        stream_set_timeout($connection, (int) $this->config['timeout']);

        $response = $this->readResponse($connection);
        if (!preg_match('/^220\b/', $response)) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP server did not accept connection.'];
        }

        if (!$this->command($connection, 'EHLO ' . gethostname())) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP EHLO failed.'];
        }

        if (($this->config['encryption'] ?? '') === 'tls') {
            if (!$this->command($connection, 'STARTTLS', ['220'])) {
                fclose($connection);
                return ['ok' => false, 'detail' => 'SMTP STARTTLS failed.'];
            }

            if (!extension_loaded('openssl')) {
                fclose($connection);
                return ['ok' => false, 'detail' => 'PHP OpenSSL extension is not enabled.'];
            }

            if (!stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($connection);
                return ['ok' => false, 'detail' => 'SMTP TLS handshake failed.'];
            }

            if (!$this->command($connection, 'EHLO ' . gethostname())) {
                fclose($connection);
                return ['ok' => false, 'detail' => 'SMTP EHLO after STARTTLS failed.'];
            }
        }

        if (!$this->command($connection, 'AUTH LOGIN')) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP AUTH LOGIN failed.'];
        }

        if (!$this->command($connection, base64_encode((string) $this->config['username']))) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP username failed.'];
        }

        if (!$this->command($connection, base64_encode((string) $this->config['password']))) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP password failed.'];
        }

        $from = (string) $this->config['from_email'];
        if (!$this->command($connection, 'MAIL FROM:<' . $from . '>')) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP MAIL FROM failed.'];
        }

        if (!$this->command($connection, 'RCPT TO:<' . $recipient . '>')) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP RCPT TO failed.'];
        }

        if (!$this->command($connection, 'DATA')) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP DATA failed.'];
        }

        fwrite($connection, $this->buildMessage($recipient, $subject, $message) . "\r\n");

        $response = $this->readResponse($connection);
        if (!preg_match('/^250\b/', $response)) {
            fclose($connection);
            return ['ok' => false, 'detail' => 'SMTP message was not accepted.'];
        }

        $this->command($connection, 'QUIT', ['221']);
        fclose($connection);

        return ['ok' => true, 'detail' => 'Delivered with SMTP.'];
    }

    private function command($connection, string $command, array $allowedCodes = ['250', '334', '235', '354']): bool
    {
        fwrite($connection, $command . "\r\n");
        $response = $this->readResponse($connection);
        return preg_match('/^(' . implode('|', $allowedCodes) . ')\b/', $response) === 1;
    }

    private function readResponse($connection): string
    {
        $response = '';
        while (($line = fgets($connection, 515)) !== false) {
            $response .= $line;
            if (substr($line, 3, 1) === ' ') {
                break;
            }
        }

        return trim($response);
    }

    private function buildMessage(string $recipient, string $subject, string $message): string
    {
        $from = (string) $this->config['from_email'];
        $fromName = (string) ($this->config['from_name'] ?? '');
        $fromHeader = $fromName !== '' ? $fromName . ' <' . $from . '>' : $from;

        return implode("\r\n", [
            'From: ' . $fromHeader,
            'To: ' . $recipient,
            'Subject: ' . $this->encodeSubject($subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Date: ' . date('r'),
            '',
            $this->dotStuff($message),
            '.',
        ]);
    }

    private function encodeSubject(string $subject): string
    {
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }

    private function dotStuff(string $message): string
    {
        return implode("\r\n", array_map(static function (string $line): string {
            return str_starts_with($line, '.') ? '.' . $line : $line;
        }, preg_split('/\r\n|\r|\n/', $message) ?: []));
    }
}
