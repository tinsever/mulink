<?php

declare(strict_types=1);

namespace MuLink\Standalone\Mail;

use MuLink\Node;
use MuLink\Standalone\Options;
use MuLink\Support\UserError;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Versand über die PHP-Funktion mail() oder ein SMTP-Postfach. Ohne Einrichtung verschickt die Anwendung nichts.
 */
final class Mailer
{
    /** @var (callable(string, string, string): void)|null Ersatz für Tests */
    public $fake = null;

    public function __construct(private readonly Node $node, private readonly Options $options)
    {
    }

    public function isReady(): bool
    {
        return $this->fake !== null || $this->options->get('mail')['transport'] !== 'none';
    }

    /**
     * @param array<string, mixed>|null $settings Zum Testen noch nicht gespeicherter Angaben
     */
    public function send(string $to, string $subject, string $text, ?array $settings = null): void
    {
        if ($this->fake !== null) {
            ($this->fake)($to, $subject, $text);

            return;
        }
        $settings ??= $this->settings();
        if ($settings['transport'] === 'none') {
            throw new UserError('Der E-Mail-Versand ist nicht eingerichtet.');
        }
        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
            $mail->XMailer = ' ';
            $mail->Timeout = 12;
            if ($settings['transport'] === 'smtp') {
                $mail->isSMTP();
                $mail->Host = $settings['host'];
                $mail->Port = (int)$settings['port'];
                $mail->SMTPSecure = match ($settings['encryption']) {
                    'ssl' => PHPMailer::ENCRYPTION_SMTPS, 'tls' => PHPMailer::ENCRYPTION_STARTTLS, default => '',
                };
                $mail->SMTPAutoTLS = $settings['encryption'] !== 'none';
                $mail->SMTPAuth = $settings['user'] !== '';
                $mail->Username = $settings['user'];
                $mail->Password = $settings['password'];
            } else {
                $mail->isMail();
            }
            $mail->setFrom($settings['from'], $this->senderName());
            $mail->addAddress($to);
            $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
            $mail->Subject = $subject;
            $mail->Body = $text;
            $mail->send();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            throw new UserError('Die E-Mail ließ sich nicht verschicken. Meldung des Servers: ' . \mb_substr(\trim(\strip_tags($e->getMessage())), 0, 300));
        }
    }

    private function senderName(): string
    {
        return $this->node->states()->default()->name ?? 'µLink';
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $settings = (array)$this->options->get('mail');
        $settings['password'] = $settings['password'] === '' ? '' : $this->node->vault->open($settings['password']);

        return $settings;
    }

    /** @param array<string, mixed> $settings mit lesbarem Kennwort */
    public function save(array $settings): void
    {
        $settings['password'] = ($settings['password'] ?? '') === '' ? '' : $this->node->vault->seal($settings['password']);
        $this->options->set('mail', $settings);
    }

    /**
     * Verschickt neue Mitteilungen gebündelt. Wer sie inzwischen gelesen hat, bekommt keine Mail.
     */
    public function digests(callable $pageUrl): int
    {
        if (!$this->isReady()) {
            return 0;
        }
        $now = $this->node->clock->now();
        $sent = 0;
        $rows = $this->node->db->all(
            "SELECT u.id, u.name, u.email, u.notified_at, MIN(n.created_at) AS oldest FROM {user} u JOIN {notification} n ON n.account_id = u.id AND n.read_at IS NULL AND n.created_at > u.notified_at"
            . " WHERE u.notify = 1 AND u.email IS NOT NULL AND u.status = 'active' GROUP BY u.id, u.name, u.email, u.notified_at ORDER BY u.id LIMIT 20"
        );
        foreach ($rows as $row) {
            // Kurz warten, damit mehrere Ereignisse in eine Mail passen.
            if ((int)$row['oldest'] > $now - 300) {
                continue;
            }
            $items = $this->node->db->all('SELECT * FROM {notification} WHERE account_id = ? AND read_at IS NULL AND created_at > ? ORDER BY created_at, id LIMIT 30', [$row['id'], $row['notified_at']]);
            $this->node->db->update('user', ['notified_at' => $now], ['id' => $row['id']]);
            $lines = [];
            foreach ($items as $item) {
                $lines[] = '* ' . $item['title'] . ($item['body'] === '' ? '' : "\n  " . \mb_strimwidth(\str_replace("\n", ' ', $item['body']), 0, 200, '…')) . "\n  " . $pageUrl($item['route'], $item['state_id']);
            }
            $count = \count($items);
            try {
                $this->send($row['email'], $count === 1 ? $items[0]['title'] : "{$count} neue Mitteilungen", "Hallo {$row['name']},\n\n" . \implode("\n\n", $lines) . "\n\nDu bekommst diese Nachricht, weil du E-Mails für Mitteilungen eingeschaltet hast. Ausschalten kannst du sie hier:\n" . $pageUrl('konto', '') . "\n");
                $sent++;
            } catch (UserError $e) {
                $this->node->log($e);
                break;
            }
        }

        return $sent;
    }
}
