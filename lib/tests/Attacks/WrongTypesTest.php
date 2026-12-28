<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;

/** Fremde Angaben mit falschen Typen dürfen weder die Annahme noch die Seiten des Empfängers umwerfen. */
final class WrongTypesTest extends AttackCase
{
    public function testMail(): void
    {
        $errors = [];
        $n = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $mail = [
            'id' => 'ID', 'from' => $mallory->reference() + ['actor' => ['name' => 'M', 'office' => 'Kanzler', 'id' => $mallory->id]], 'to' => [$milan->reference()], 'subject' => 'Eilig', 'text' => 'Text', 'sentAt' => $a->clock->iso(), 'official' => true,
            'attachments' => [['name' => 'a.txt', 'mediaType' => 'text/plain', 'size' => 1, 'digest' => Codec::digest('a'), 'content' => \base64_encode('a')]], 'replyTo' => Codec::uuid(), 'thread' => Codec::uuid(),
        ];
        foreach (self::wrongly($mail) as [$name, $m]) {
            $n++;
            if (($m['id'] ?? null) === 'ID') {
                $m['id'] = Codec::uuid();
            }
            $w->clock->advance(7);
            $w->errors = [];
            $b->db->run('DELETE FROM {mail} WHERE 1 = 1');
            self::tolerates($errors, "Annahme {$name}", static fn () => $b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'mail.send', ['mail' => $m, 'recipients' => [$milan->id]])));
            foreach ($w->errors as $e) {
                self::tolerates($errors, "Annahme {$name}", static fn () => throw $e);
            }
            $browser = new Browser($b, $sb, new TestSession('konto-milan'));
            foreach ($b->db->all('SELECT id FROM {mail}') as $row) {
                foreach (['post', 'post/' . $row['id'], 'post/neu?antwort=' . $row['id'], ''] as $page) {
                    self::tolerates($errors, "{$page} nach {$name}", static fn () => $browser->open($page));
                }
            }
        }
        \ksort($errors);
        self::assertSame([], $errors, "{$n} Varianten");
    }

    public function testCase(): void
    {
        $errors = [];
        $n = $accepted = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Leitung', $milan, ['*']);
        $type = [
            'type' => 'boese.example:antrag', 'version' => 1, 'title' => 'Antrag', 'description' => 'x', 'category' => 'documents', 'subject' => 'zweck', 'roles' => ['a' => ['title' => 'A', 'kinds' => ['person']], 'b' => ['title' => 'B', 'many' => true]], 'opener' => 'a', 'host' => 'b',
            'states' => ['offen' => ['title' => 'Offen', 'tone' => 'info', 'deadline' => ['field' => 'bis', 'action' => 'weg']], 'ja' => ['title' => 'Ja', 'final' => true]],
            'actions' => [
                'open' => ['title' => 'Stellen', 'to' => 'offen', 'fields' => [['name' => 'zweck', 'type' => 'text', 'title' => 'Zweck', 'required' => true, 'max' => 90], ['name' => 'bis', 'type' => 'date', 'title' => 'Bis']]],
                'gut' => ['title' => 'Gut', 'by' => ['b'], 'from' => ['offen'], 'to' => 'ja', 'when' => 'all', 'pins' => ['zweck'], 'style' => 'primary', 'issues' => ['kind' => 'visa', 'title' => 'T', 'subject' => 'a']],
                'weg' => ['title' => 'Weg', 'by' => ['a'], 'from' => ['offen'], 'to' => 'ja', 'internal' => false],
            ],
        ];
        $step = [
            'type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $mallory->id, 'title' => 'x', 'related' => Codec::uuid(), 'data' => ['zweck' => 'Reise', 'bis' => '2031-01-01'], 'actor' => ['name' => 'Mallory', 'office' => 'O', 'id' => $mallory->id, 'automated' => false],
            'parties' => ['a' => [['state' => $na->id] + $mallory->reference()], 'b' => [['state' => $sb->id] + $office->reference()]], 'definition' => $type,
        ];
        foreach (self::wrongly($step) as [$name, $s]) {
            $n++;
            $s = self::step($a, $na, $s);
            $w->clock->advance(7);
            $w->errors = [];
            foreach (['case', 'case_entry', 'case_party', 'notification'] as $t) {
                $b->db->run('DELETE FROM {' . $t . '} WHERE 1 = 1');
            }
            self::tolerates($errors, "Annahme {$name}", static fn () => $b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.step', ['step' => $a->states()->sign($na, Jws::STEP, $s)])));
            self::tolerates($errors, "Folgen {$name}", static fn () => $b->runDeferred());
            foreach ($w->errors as $e) {
                self::tolerates($errors, "Annahme {$name}", static fn () => throw $e);
            }
            if ($b->db->value('SELECT 1 FROM {case}') === null) {
                continue;
            }
            $accepted++;
            $browser = new Browser($b, $sb, new TestSession('konto-milan'));
            foreach (['', 'vorgaenge', 'mitteilungen', 'vorgaenge/' . $s['case']] as $page) {
                self::tolerates($errors, "{$page} nach {$name}", static fn () => $browser->open($page));
            }
        }
        \ksort($errors);
        self::assertSame([], $errors, "{$n} Varianten, davon {$accepted} angenommen");
    }

    /** WoltLab macht aus jeder Warnung einen Fehler (WCF::handleError). Dann sperrt ein einziger Brief den ganzen Posteingang. */
    public function testOneLetterDoesNotBlockTheInbox(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $letter = static fn (array $to): array => ['id' => Codec::uuid(), 'from' => $mallory->reference(), 'to' => $to, 'subject' => 'Hallo', 'text' => 'Text', 'sentAt' => $a->clock->iso(), 'official' => false];
        self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'mail.send', ['mail' => $letter([$milan->reference()]), 'recipients' => [$milan->id]])));
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'mail.send', ['mail' => $letter([['id' => $milan->id, 'name' => ['x']]]), 'recipients' => [$milan->id]])));
        $browser = new Browser($b, $sb, new TestSession('konto-milan'));
        \set_error_handler(static fn (int $level, string $text, string $file, int $line) => throw new \ErrorException($text, 0, $level, $file, $line));
        try {
            $browser->get('post');
            $errors = null;
        } catch (\Throwable $e) {
            $errors = $e->getMessage() . ' (' . \basename($e->getFile()) . ':' . $e->getLine() . ')';
        } finally {
            \restore_error_handler();
        }
        self::assertNull($errors, 'Der Brief wurde angenommen: ' . $q['status']);
    }
}
