<?php

declare(strict_types=1);

namespace Cityrova\Modules\Mail;

use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Core\View;
use RuntimeException;

/**
 * Transactional email. Messages are rendered from src/Web/Views/emails and queued;
 * the worker delivers them with the configured driver:
 *   - "log":  writes .eml files to storage/mail (development)
 *   - "smtp": plain SMTP with STARTTLS/AUTH LOGIN (production)
 */
final class Mailer
{
    /**
     * Queue an email for asynchronous delivery. $subject is a lang key or plain text; with $locale
     * (the recipient's language, for mail sent outside their own request) both are written in it.
     */
    public static function queue(string $to, string $subject, string $template, array $data = [], ?string $locale = null): void
    {
        [$subject, $html] = \Cityrova\Core\Lang::using($locale, static function () use ($subject, $template, $data): array {
            $subject = str_starts_with($subject, 'mail.') ? __($subject) : $subject;
            $local = 'emails/' . \Cityrova\Core\Lang::locale() . '/' . $template;
            $view = is_file(CITYROVA_ROOT . '/src/Web/Views/' . $local . '.php') ? $local : 'emails/el/' . $template;
            return [$subject, View::render($view, $data + ['subject' => $subject], 'emails/layout')];
        });
        Queue::push('mail.send', ['to' => $to, 'subject' => $subject, 'html' => $html], 'mail');
    }

    /** Synchronous delivery, called by the worker. */
    public static function deliver(string $to, string $subject, string $html): void
    {
        $settings = MailSettings::current(); // Admin → Settings over .env
        $driver = $settings['driver'];
        $from = $settings['from_address'];
        $fromName = $settings['from_name'];
        $message = self::buildMessage($from, $fromName, $to, $subject, $html);

        if ($driver === 'log') {
            $dir = CITYROVA_ROOT . '/storage/mail';
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($dir . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $message);
            Logger::info('Mail written to storage/mail', ['subject' => $subject]);
            return;
        }
        if ($driver === 'smtp') {
            self::sendSmtp($settings, $from, $to, $message);
            return;
        }
        throw new RuntimeException('Unknown mail driver: ' . $driver);
    }

    private static function buildMessage(string $from, string $fromName, string $to, string $subject, string $html): string
    {
        $text = trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', "\n", $html) ?? ''), ENT_QUOTES, 'UTF-8'));
        $boundary = 'b' . bin2hex(random_bytes(8));
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'cityrova.local') . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--{$boundary}--\r\n";
        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    /** @param array{host:string, port:int, encryption:string, username:string, password:string, password_unreadable:bool} $settings */
    private static function sendSmtp(array $settings, string $from, string $to, string $message): void
    {
        $host = $settings['host'];
        $port = $settings['port'] ?: 587;
        $encryption = $settings['encryption'];
        if ($host === '') {
            throw new RuntimeException('SMTP host is not set (Admin → Settings → Email)');
        }
        if ($settings['password_unreadable']) {
            throw new RuntimeException('The saved SMTP password cannot be read (JWT_SECRET changed): enter it again in Admin → Settings → Email');
        }
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 15);
        if (!$socket) {
            throw new RuntimeException("SMTP connect failed: {$errstr}");
        }
        stream_set_timeout($socket, 15);
        $expect = static function (array $codes) use ($socket): string {
            $response = '';
            while (($line = fgets($socket, 515)) !== false) {
                $response .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            if (!in_array((int) substr($response, 0, 3), $codes, true)) {
                throw new RuntimeException('SMTP error: ' . trim($response));
            }
            return $response;
        };
        $send = static function (string $cmd, array $codes) use ($socket, $expect): string {
            fwrite($socket, $cmd . "\r\n");
            return $expect($codes);
        };
        $helo = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $expect([220]);
        $send('EHLO ' . $helo, [250]);
        if ($encryption === 'tls') {
            $send('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS failed');
            }
            $send('EHLO ' . $helo, [250]);
        }
        if ($settings['username'] !== '') {
            $send('AUTH LOGIN', [334]);
            $send(base64_encode($settings['username']), [334]);
            $send(base64_encode($settings['password']), [235]);
        }
        $send('MAIL FROM:<' . $from . '>', [250]);
        $send('RCPT TO:<' . $to . '>', [250, 251]);
        $send('DATA', [354]);
        $escaped = preg_replace('/^\./m', '..', $message);
        $send($escaped . "\r\n.", [250]);
        $send('QUIT', [221]);
        fclose($socket);
    }
}
