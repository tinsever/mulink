<?php

declare(strict_types=1);

namespace MuLink\Gesetzblatt;

use MuLink\Events\Occasion;
use MuLink\Events\Story;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/** Landesnachrichten über Gesetze: verkündet, in Kraft getreten, aufgehoben. Quelle ist nur, was im öffentlichen Gesetzblatt steht. */
final class News
{
    private const DAY = 86400;

    public function __construct(private readonly Node $node)
    {
    }

    public function register(): void
    {
        $this->node->bulletin()->occasion(new Occasion(
            'laws',
            'Gesetze',
            'Ein Gesetz wird verkündet, tritt in Kraft oder wird aufgehoben. Solange das Gesetzblatt neue Einträge selbst bekannt gibt, entfällt die Meldung zur Verkündung.',
            $this->collect(...),
            'news.article',
            fn (Context $c, string $ref): ?Button => $this->find($c->state, $ref, $c->session->accountId() === null) === null ? null : new Button('Zum Gesetz', $this->route($c->state, $ref)),
            function (State $state, string $ref): bool {
                [$id, $what] = \explode(':', $ref);
                $item = $this->find($state, $id, true);

                return $item !== null && ($item['status'] === 'ended') === ($what === 'ended');
            },
            'gesetzblatt'
        ));
    }

    /** @return list<Story> */
    private function collect(State $state, int $since): array
    {
        $register = $this->node->registers()->bySlug($state, 'gesetzblatt');
        if ($register === null || !(bool)$register['public']) {
            return [];
        }
        $now = $this->node->clock->now();
        $rows = $this->node->db->all(
            "SELECT id, number, title, status, data, effective_at, created_at, updated_at FROM {register_item} WHERE register_id = ? AND source LIKE 'case:%' AND (created_at >= ? OR updated_at >= ? OR (effective_at >= ? AND effective_at <= ?)) ORDER BY created_at, id",
            [$register['id'], $since, $since, $since, $now]
        );
        $stories = [];
        foreach ($rows as $row) {
            $data = Codec::stored($row['data']);
            if (($data['Art'] ?? '') !== 'Gesetz') {
                continue;
            }
            $created = (int)$row['created_at'];
            $effective = (int)$row['effective_at'];
            $ended = \DateTimeImmutable::createFromFormat('!d.m.Y', (string)($data['Aufgehoben am'] ?? ''), new \DateTimeZone('UTC'));
            if ($row['status'] === 'ended' && $ended !== false) {
                // Eine spätere Änderung am Eintrag macht die Aufhebung nicht wieder neu.
                $at = \min((int)$row['updated_at'], $ended->getTimestamp() + self::DAY - 1);
                $stories[] = $this->story($row, 'ended', $at, $at, [
                    ['Das Gesetz „{title}“ ist aufgehoben', 'Es gilt seit dem {date} nicht mehr. Im Gesetzblatt steht es unter der Nummer {number}.'],
                    ['„{title}“ gilt nicht mehr', 'Das Gesetz wurde am {date} aufgehoben. Im Gesetzblatt trägt es die Nummer {number}.'],
                ]);
            } elseif ($row['status'] === 'active' && $effective > $created + self::DAY / 2) {
                $stories[] = $this->story($row, 'active', $effective, $effective, [
                    ['Das Gesetz „{title}“ ist in Kraft', 'Es gilt seit dem {date}. Der Wortlaut steht im Gesetzblatt unter der Nummer {number}.'],
                    ['Neues Recht: „{title}“ gilt jetzt', 'Das Gesetz ist am {date} in Kraft getreten. Im Gesetzblatt trägt es die Nummer {number}.'],
                ]);
            }
            if ($row['status'] !== 'ended' && $created >= $since && !$this->isAnnounced($state, $row['id'], $created)) {
                $stories[] = $this->story($row, 'enacted', $created, $effective, [
                    ['Neues Gesetz: {title}', 'Es gilt ab dem {date}. Der Wortlaut steht im Gesetzblatt unter der Nummer {number}.'],
                    ['Das Gesetz „{title}“ ist verkündet', 'Im Gesetzblatt steht es unter der Nummer {number}. Es gilt ab dem {date}.'],
                ]);
            }
        }

        return $stories;
    }

    /** @param array<string, mixed> $row @param non-empty-list<array{0: string, 1: string}> $variants */
    private function story(array $row, string $what, int $at, int $date, array $variants): Story
    {
        // Lange Namen kürzen, sonst fiele das Ende der Überschrift weg.
        return new Story("{$row['id']}:{$what}", $at, $variants, ['title' => \mb_strimwidth($row['title'], 0, 150, '…'), 'number' => $row['number'], 'date' => $this->node->bulletin()->date($date)], "{$row['id']}:{$what}", [
            'register' => 'gesetzblatt', 'item' => $row['id'], 'number' => $row['number'],
        ]);
    }

    /** Hat das Gesetzblatt den Eintrag schon selbst bekannt gegeben? */
    private function isAnnounced(State $state, string $itemId, int $since): bool
    {
        return $this->node->db->value("SELECT 1 FROM {event} WHERE state_id = ? AND own = 1 AND topic = 'news.announcement' AND at >= ? AND data LIKE ? LIMIT 1", [$state->id, $since, '%"item":"' . $itemId . '"%']) !== null;
    }

    /** @param bool $public nur, wenn das Register öffentlich ist @return array<string, mixed>|null */
    private function find(State $state, string $ref, bool $public = false): ?array
    {
        $item = $this->node->registers()->item(\explode(':', $ref)[0]);

        return $item !== null && $item['state_id'] === $state->id && ((bool)$item['public'] || !$public) ? $item : null;
    }

    private function route(State $state, string $ref): string
    {
        $item = $this->find($state, $ref);

        return "register/{$item['register_id']}/eintrag/{$item['id']}";
    }
}
