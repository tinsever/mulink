<?php

declare(strict_types=1);

namespace MuLink\Mcp;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Ui\Screens\HelpScreen;

/**
 * Inhalte, die ein Programm mit KI ohne Werkzeug einbinden kann: Staatsprofil, öffentliche Register und die Hilfe.
 */
final class Resources
{
    private const STATE = 'mulink://state';
    private const REGISTERS = 'mulink://registers/';
    private const HELP = 'mulink://help/';

    public function __construct(private readonly Node $node, private readonly Tools $tools)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(State $state): array
    {
        $list = [['uri' => self::STATE, 'name' => 'state', 'title' => $state->name, 'description' => 'Öffentliches Profil des eigenen Staates, eingeschaltete Module und Feeds', 'mimeType' => 'application/json']];
        foreach ($this->node->areas()->isOff($state, 'registers') ? [] : $this->node->registers()->list($state, true) as $register) {
            $list[] = ['uri' => self::REGISTERS . $register['slug'], 'name' => 'register-' . $register['slug'], 'title' => $register['title'], 'description' => 'Öffentliches Register' . ($register['description'] === '' ? '' : ': ' . \mb_substr($register['description'], 0, 300)), 'mimeType' => 'application/json'];
        }
        foreach (HelpScreen::GUIDES as $name => $title) {
            $list[] = ['uri' => self::HELP . $name, 'name' => 'help-' . $name, 'title' => 'Hilfe: ' . $title, 'description' => 'Anleitung zur Bedienung der Oberfläche', 'mimeType' => 'text/markdown'];
        }

        return $list;
    }

    /** @return list<array<string, mixed>> */
    public function templates(State $state): array
    {
        return $this->node->areas()->isOff($state, 'registers') ? [] : [['uriTemplate' => self::REGISTERS . '{slug}', 'name' => 'register', 'title' => 'Öffentliches Register', 'description' => 'Die ersten Einträge eines öffentlichen Registers. Weiter blättert das Werkzeug registers_read.', 'mimeType' => 'application/json']];
    }

    /** @param array<string, mixed> $auth @return array<string, mixed>|null null: Das gibt es nicht. */
    public function read(State $state, array $auth, string $uri): ?array
    {
        if ($uri === self::STATE) {
            return self::json($uri, Answer::pack($this->node, $state, $this->tools->api($state, $auth, 'GET', 'state')));
        }
        if (\str_starts_with($uri, self::REGISTERS)) {
            $slug = \substr($uri, \strlen(self::REGISTERS));
            // Interne Register gibt es nur über das Werkzeug.
            if (!(bool)($this->node->registers()->bySlug($state, $slug)['public'] ?? false)) {
                return null;
            }
            try {
                return self::json($uri, Answer::pack($this->node, $state, $this->tools->api($state, $auth, 'GET', 'registers/' . Tools::part($slug, 'uri')), [], true));
            } catch (ProtocolError) {
                return null;
            }
        }
        $guide = \str_starts_with($uri, self::HELP) ? HelpScreen::text($this->node, $state, \substr($uri, \strlen(self::HELP))) : null;

        return $guide === null ? null : ['uri' => $uri, 'mimeType' => 'text/markdown', 'text' => (string)\preg_replace('/^<!-- .*? -->\n?/m', '', $guide)];
    }

    /** @return array<string, mixed> */
    private static function json(string $uri, string $text): array
    {
        return ['uri' => $uri, 'mimeType' => 'application/json', 'text' => $text];
    }
}
