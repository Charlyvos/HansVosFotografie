<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Minimale mailverzending zonder externe bibliotheek.
 * Transporten: 'log' (schrijft een .eml-bestand, voor lokaal testen), 'smtp' en 'mail' (PHP mail()).
 */
final class Mailer
{
    /**
     * @param array{to: string, from: string, from_name?: string, reply_to?: string, reply_name?: string, subject: string, body: string} $message
     * @param array<string, mixed> $config de mail-configuratie
     */
    public static function send(array $message, array $config): void
    {
        $transport = (string)($config['transport'] ?? 'log');
        $parts = self::compose($message);

        if ($transport === 'smtp') {
            $raw = implode("\r\n", $parts['headers']) . "\r\n\r\n" . $parts['body'] . "\r\n";
            self::smtp((array)($config['smtp'] ?? []), self::bareAddress($message['from']), self::bareAddress($message['to']), $raw);
            return;
        }

        if ($transport === 'mail') {
            $headers = array_values(array_filter(
                $parts['headers'],
                static fn(string $line): bool => !str_starts_with($line, 'To:') && !str_starts_with($line, 'Subject:')
            ));
            if (!mail(self::bareAddress($message['to']), $parts['subject'], $parts['body'], implode("\r\n", $headers))) {
                throw new RuntimeException('mail() heeft het bericht geweigerd.');
            }
            return;
        }

        $raw = implode("\r\n", $parts['headers']) . "\r\n\r\n" . $parts['body'] . "\r\n";
        self::log($raw, (string)($config['log_dir'] ?? base_path('storage/mail')));
    }

    /**
     * Bouwt de headers en de body. Regeleinden in waarden worden verwijderd tegen header-injectie.
     *
     * @param array<string, string> $m
     * @return array{headers: list<string>, subject: string, body: string}
     */
    public static function compose(array $m): array
    {
        $subject = self::encodeSubject($m['subject']);

        $headers = [
            'Date: ' . date('r'),
            'From: ' . self::address($m['from'], $m['from_name'] ?? ''),
            'To: ' . self::address($m['to'], ''),
        ];
        if (!empty($m['reply_to'])) {
            $headers[] = 'Reply-To: ' . self::address($m['reply_to'], $m['reply_name'] ?? '');
        }
        $headers[] = 'Subject: ' . $subject;
        $headers[] = 'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . self::domain($m['from']) . '>';
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';

        return [
            'headers' => $headers,
            'subject' => $subject,
            'body' => rtrim(chunk_split(base64_encode($m['body']), 76, "\r\n")),
        ];
    }

    private static function clean(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
    }

    private static function bareAddress(string $email): string
    {
        $email = self::clean($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ongeldig e-mailadres: ' . $email);
        }
        return $email;
    }

    private static function address(string $email, string $name): string
    {
        $email = self::bareAddress($email);
        $name = self::clean($name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/^[\x20-\x7E]+$/', $name) === 1) {
            return '"' . addcslashes($name, "\"\\") . '" <' . $email . '>';
        }
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }

    private static function domain(string $email): string
    {
        $parts = explode('@', self::clean($email));
        return end($parts) ?: 'localhost';
    }

    private static function encodeSubject(string $subject): string
    {
        $subject = self::clean($subject);
        if (function_exists('mb_strimwidth')) {
            $subject = mb_strimwidth($subject, 0, 120, '', 'UTF-8');
        }
        if (preg_match('/^[\x20-\x7E]*$/', $subject) === 1) {
            return $subject;
        }
        $chunks = function_exists('mb_str_split') ? mb_str_split($subject, 30, 'UTF-8') : [$subject];
        $encoded = array_map(static fn(string $c): string => '=?UTF-8?B?' . base64_encode($c) . '?=', $chunks);
        return implode("\r\n ", $encoded);
    }

    private static function log(string $raw, string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Maildirectory kan niet worden aangemaakt: ' . $directory);
        }
        $file = rtrim($directory, '/') . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml';
        if (@file_put_contents($file, $raw) === false) {
            throw new RuntimeException('Mailbestand kan niet worden geschreven: ' . $file);
        }
    }

    /** @param array<string, mixed> $cfg */
    private static function smtp(array $cfg, string $from, string $to, string $raw): void
    {
        $host = (string)($cfg['host'] ?? '');
        $port = (int)($cfg['port'] ?? 465);
        $encryption = (string)($cfg['encryption'] ?? 'ssl');
        if ($host === '') {
            throw new RuntimeException('mail.smtp.host is niet ingesteld.');
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT);
        if ($socket === false) {
            throw new RuntimeException("SMTP-verbinding met {$host}:{$port} mislukt: {$errstr} ({$errno})");
        }
        stream_set_timeout($socket, 12);

        try {
            self::expect($socket, [220]);
            $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
            self::command($socket, $ehlo, [250]);

            if ($encryption === 'tls') {
                self::command($socket, 'STARTTLS', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('STARTTLS is mislukt.');
                }
                self::command($socket, $ehlo, [250]);
            }

            $username = (string)($cfg['username'] ?? '');
            if ($username !== '') {
                self::command($socket, 'AUTH LOGIN', [334]);
                self::command($socket, base64_encode($username), [334]);
                self::command($socket, base64_encode((string)($cfg['password'] ?? '')), [235]);
            }

            self::command($socket, 'MAIL FROM:<' . $from . '>', [250]);
            self::command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::command($socket, 'DATA', [354]);

            $data = str_replace(["\r\n", "\r"], "\n", $raw);
            $data = (string)preg_replace('/^\./m', '..', $data);
            $data = str_replace("\n", "\r\n", $data);
            fwrite($socket, $data . "\r\n.\r\n");
            self::expect($socket, [250]);

            @fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket @param list<int> $codes */
    private static function command($socket, string $command, array $codes): string
    {
        fwrite($socket, $command . "\r\n");
        return self::expect($socket, $codes);
    }

    /** @param resource $socket @param list<int> $codes */
    private static function expect($socket, array $codes): string
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('Onverwacht SMTP-antwoord: ' . trim($response));
        }
        return $response;
    }
}
