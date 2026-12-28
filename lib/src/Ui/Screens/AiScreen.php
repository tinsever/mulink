<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Mcp\Server;
use MuLink\Mcp\Tool;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Zugang für Programme mit KI: Schalter, Adresse, Beispiele und was sie damit können. */
final class AiScreen extends Screen
{
    private const ROUTE = 'anwendungen/ki';

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->show(...), ['nav' => 'anwendungen']);
    }

    private function show(Context $c): Page|Response
    {
        $server = $this->node->mcp();
        if ($c->isPost()) {
            $c->requireGameMaster();
            $server->enable($c->state, $c->post('enabled') === '1');
            $this->node->audit()->add($c->state->id, $c->accountId(), 'settings.save', ['name' => 'Programme mit KI']);

            return $c->redirect(self::ROUTE, $server->isEnabled($c->state) ? 'Der Zugang ist eingeschaltet.' : 'Der Zugang ist abgeschaltet.');
        }
        $isOn = $server->isEnabled($c->state);
        $blocks = [];
        if (!$isOn) {
            $blocks[] = Block::notice('Der Zugang ist zurzeit abgeschaltet.' . ($c->isGameMaster() ? '' : ' Einschalten kann ihn die Spielleitung.'));
        } else {
            $blocks = [...$this->steps($server->url($c->state)), $this->examples($server->url($c->state)), $this->tools($c, $server)];
        }
        $blocks[] = Block::section('Darauf kommt es an', [Block::text(
            "- **Klein anfangen:** Stelle die Anwendung zuerst auf „Darf nur lesen“. Mehr gibst du ihr, wenn du das Programm kennst.\n"
            . "- **Fremde Texte:** Viele Texte hier schreiben andere Spieler und Staaten. Jemand kann darin versuchen, deinem Programm Befehle zu geben. Der Server kennzeichnet solche Texte als Daten. Ganz verhindern lässt sich das nicht. Lass dir deshalb jeden Schritt zeigen, der etwas verändert.\n"
            . "- **Vertrauliches:** Was das Programm liest, geht meist an den Anbieter der KI. Gib ihm nur, was dorthin darf.\n"
            . '- **Verantwortung:** Was das Programm tut, tut es für den Teilnehmer der Anwendung. Im Verlauf steht, dass ein Programm gehandelt hat.'
        )]);
        if ($c->isGameMaster()) {
            $blocks[] = Block::section($isOn ? 'Zugang abschalten' : 'Zugang einschalten', [Block::form(self::ROUTE, [Field::hidden('enabled', $isOn ? '0' : '1')], $isOn ? 'Abschalten' : 'Einschalten', ['style' => $isOn ? 'danger' : 'primary'])], $isOn
                ? 'Verbundene Programme erreichen den Server dann nicht mehr. Die Schnittstelle für andere Anwendungen bleibt.'
                : 'Einschalten allein gibt noch nichts frei. Ein Programm braucht zusätzlich einen Zugangsschlüssel.');
        }

        return new Page('Programme mit KI', $blocks, 'Ein Assistent wie Claude oder ein Programm auf dem eigenen Rechner kann hier lesen und handeln, soweit du es erlaubst. µLink läuft auch ohne KI vollständig.', [new Button('Anleitung', 'hilfe/ki', [], 'circle-question')], ['anwendungen' => 'Anwendungen']);
    }

    /** @return list<Block> */
    private function steps(string $url): array
    {
        return [Block::section('In drei Schritten verbinden', [
            Block::text("1. Schließe eine Anwendung an. Ihre Befugnisse gelten auch für das Programm.\n2. Kopiere den Zugangsschlüssel. Er erscheint nur einmal.\n3. Trage Adresse und Schlüssel im Programm ein. Beispiele stehen darunter."),
            Block::buttons([new Button('Anwendung anschließen', 'anwendungen/neu', [], 'plus', true)]),
            Block::copy('Adresse für Programme mit KI', $url),
        ])];
    }

    private function examples(string $url): Block
    {
        $json = static fn (array $data): string => (string)\json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $header = ['Authorization' => 'Bearer mulink_…'];

        return Block::section('Beispiele', [
            Block::details('Claude im Browser und als App', [
                Block::text("1. Öffne in Claude „Customize“, „Connectors“.\n2. Wähle „Add“, „Add custom connector“ und trage die Adresse von oben ein.\n3. Wähle „No sign-in“ und öffne „Request headers“.\n4. Wähle als Namen authorization. Als Wert trägst du Bearer, ein Leerzeichen und deinen Zugangsschlüssel ein.\n5. Speichere mit „Add“.\n\nDer Server muss dafür aus dem Internet mit https:// erreichbar sein. Die Namen der Knöpfe können sich ändern."),
            ]),
            Block::details('Claude Code', [Block::copy('Befehl im Terminal', "claude mcp add --transport http mulink \"{$url}\" \\\n  --header \"Authorization: Bearer mulink_…\"")]),
            Block::details('Visual Studio Code', [Block::copy('Datei .vscode/mcp.json', $json([
                'inputs' => [['type' => 'promptString', 'id' => 'mulink', 'description' => 'Zugangsschlüssel', 'password' => true]],
                'servers' => ['mulink' => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ${input:mulink}']]],
            ]), 'Das Programm fragt beim ersten Start nach dem Zugangsschlüssel.')]),
            Block::details('Cursor und LM Studio', [Block::copy('Datei mcp.json', $json(['mcpServers' => ['mulink' => ['url' => $url, 'headers' => $header]]]), 'Bei Cursor liegt sie im eigenen Ordner unter .cursor. In LM Studio öffnest du sie im Programm.')]),
            Block::details('Codex', [Block::copy('Datei .codex/config.toml im eigenen Ordner', "[mcp_servers.mulink]\nurl = \"{$url}\"\nbearer_token_env_var = \"MULINK_KEY\"", 'Der Zugangsschlüssel steht in der Umgebungsvariable MULINK_KEY.')]),
            Block::details('Andere Programme', [Block::text("Das Programm muss das Model Context Protocol (MCP) über „Streamable HTTP“ beherrschen und einen festen Kopf mitschicken können:\n\nAuthorization: Bearer mulink_…\n\nProgramme, die nur eine Anmeldung mit OAuth kennen, lassen sich nicht verbinden.")]),
        ], 'Setze überall statt mulink_… deinen Zugangsschlüssel ein.');
    }

    private function tools(Context $c, Server $server): Block
    {
        return Block::section('Was ein Programm damit kann', [Block::details('Alle Werkzeuge', [Block::table(['title' => 'Werkzeug', 'name' => 'Name', 'kind' => 'Wirkung'], \array_map(static fn (Tool $t): array => [
            'title' => $t->title, 'name' => Inline::code($t->name),
            'kind' => $t->isRead ? Inline::badge('Liest nur') : ($t->isFinal ? Inline::badge('Verändert, meist endgültig', 'warning') : Inline::badge('Verändert', 'info')),
        ], $server->catalogue($c->state)))])], 'Jedes Programm sieht nur die Werkzeuge, für die seine Befugnisse reichen. Mehr als die Schnittstelle kann keines.');
    }
}
