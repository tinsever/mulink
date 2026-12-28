<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Federation\State;
use MuLink\Http\Url;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Wer das Kontobuch eines Staates führt: µLink, eine eigene Bank-App oder niemand.
 *
 * Bei einer App bucht, prüft und entscheidet µLink nichts, was Konten betrifft. Jeder Schritt einer eigenen Bank wartet auf
 * sie, siehe `Bank::entrust()`. Als letzte Sicherung verweigert das Kontobuch dann jede Buchung.
 */
final class Keeper
{
    public const BUILTIN = 'builtin';

    public const APP = 'app';

    public const MANUAL = 'manual';

    /** Wert → Titel und was er bedeutet */
    public const MODES = [
        self::BUILTIN => ['µLink', 'µLink führt die Konten, prüft Guthaben und Limits und bucht Überweisungen von selbst.'],
        self::APP => ['Eigene Bank-App', 'Eure Bank-App führt die Konten. µLink bucht nichts und wartet bei jedem Schritt der Bank auf die App.'],
        self::MANUAL => ['Niemand', 'Es gibt keine Konten. Wer für eine Bank handelt, entscheidet jeden Schritt von Hand.'],
    ];

    public function __construct(private readonly Node $node)
    {
    }

    public function mode(State $state): string
    {
        $mode = $this->node->modules()->settings($state, 'bank')['ledger'] ?? self::BUILTIN;

        return isset(self::MODES[$mode]) ? $mode : self::BUILTIN;
    }

    public function isBuiltin(State $state): bool
    {
        return $this->mode($state) === self::BUILTIN;
    }

    public function isApp(State $state): bool
    {
        return $this->mode($state) === self::APP;
    }

    /** Hat jemand schon gewählt, oder gilt nur die Voreinstellung? */
    public function isChosen(State $state): bool
    {
        return isset($this->node->modules()->settings($state, 'bank')['ledger']);
    }

    /** Adresse der Bank-App, leer: keine genannt */
    public function address(State $state): string
    {
        return (string)($this->node->modules()->settings($state, 'bank')['appUrl'] ?? '');
    }

    /** @param string|null $address Adresse der Bank-App, null: wie bisher */
    public function change(State $state, string $mode, ?string $address = null): void
    {
        if (!isset(self::MODES[$mode])) {
            throw new UserError('Bitte wähle, wer die Konten führt.', 'ledger');
        }
        $address = $address === null ? $this->address($state) : \trim($address);
        if ($address !== '' && (\strlen($address) > 500 || !Url::isWeb($address, false))) {
            throw new UserError('Die Adresse der Bank-App muss mit https:// beginnen.', 'appUrl');
        }
        if ($mode === self::APP && $address === '') {
            throw new UserError('Bitte gib die Adresse eurer Bank-App an. Dorthin führen die Verweise in µLink.', 'appUrl');
        }
        $before = $this->mode($state);
        $this->node->db->transaction(function () use ($state, $mode, $address, $before): void {
            $this->node->db->lock("bank:keeper:{$state->id}");
            // Vorgemerktes Geld gehört zu Zahlungen, die noch laufen. Danach dürfte sie niemand mehr buchen oder auflösen.
            if ($mode === self::APP && $before !== self::APP && $this->node->db->value("SELECT 1 FROM {bank_hold} WHERE state_id = ? AND status = 'active' LIMIT 1", [$state->id]) !== null) {
                throw new UserError('Auf euren Konten ist noch Geld vorgemerkt. Schließt zuerst die laufenden Zahlungen ab.', 'ledger');
            }
            $this->node->modules()->saveSettings($state, 'bank', ['ledger' => $mode, 'appUrl' => $address] + $this->node->modules()->settings($state, 'bank'));
        });
        if ($mode !== $before) {
            $this->node->fire('bank.ledger', ['state' => $state->id, 'before' => $before, 'after' => $mode]);
        }
    }

    /** Bricht ab, wenn die Konten eine Bank-App führt. */
    public function assertOwn(State $state): void
    {
        if ($this->isApp($state)) {
            throw new ProtocolError('rejected_by_policy', 'Die Konten führt hier eine eigene Bank-App. µLink bucht nichts.');
        }
    }
}
