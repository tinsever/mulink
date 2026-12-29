<?php

declare(strict_types=1);

namespace wcf\acp\page;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Node;
use MuLink\Ui\Context;
use wcf\page\AbstractPage;
use wcf\system\mulink\MulinkAddress;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkSecret;
use wcf\system\mulink\MulinkSession;
use wcf\system\WCF;

/**
 * Einstieg im Administrationsbereich. Zeigt je nach Zustand die Einrichtung, eine nötige Entscheidung oder die Staaten.
 */
final class MulinkOverviewPage extends AbstractPage
{
    public $activeMenuItem = 'wcf.acp.menu.link.mulink.overview';

    public $neededPermissions = ['admin.mulink.canManage'];

    /** So lange darf der Hintergrundlauf ausbleiben, bevor ein Hinweis erscheint. */
    private const QUIET = 1800;

    /** Was gerade gelungen ist: `restored` oder `moved`. */
    private string $done = '';

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        foreach (['restored', 'moved'] as $name) {
            if (isset($_GET[$name])) {
                $this->done = $name;
            }
        }
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        $handler = MulinkHandler::getInstance();
        $status = $handler->status();
        $variables = [
            'status' => $status,
            'missingFeatures' => \implode(', ', $handler->missingFeatures()),
            'oldAddress' => $handler->confirmedAddress(),
            'newAddress' => MulinkAddress::protocol(),
            'secretFile' => MulinkSecret::path(),
        ];
        if ($status === MulinkHandler::READY) {
            $variables += $this->ready();
        }
        WCF::getTPL()->assign($variables);
    }

    /** @return array<string, mixed> */
    private function ready(): array
    {
        $node = MulinkHandler::getInstance()->node();
        $lastRun = (int)$node->settings->get('', 'last_run', 0);
        $states = \array_map(static fn (State $state): array => [
            'id' => $state->id,
            'name' => $state->name,
            'address' => $state->address,
            'url' => $node->config->urls->page('', $state),
            'adminUrl' => $node->config->urls->page('verwaltung', $state),
            'recoverySaved' => $node->settings->get($state->id, 'recovery_saved') !== null,
            'peers' => \count($node->peers()->connected($state)),
            'modules' => \implode(', ', \array_map(static fn ($m): string => $m->manifest['title'], $node->modules()->active($state))),
        ], \array_values($node->states()->all()));
        $default = $node->states()->default();
        $plain = $default !== null && $node->extent()->isPlain($default);

        return [
            'done' => $this->done,
            'states' => $states,
            'recoveryMissing' => \array_values(\array_filter($states, static fn (array $s): bool => !$s['recoverySaved'])),
            'lastRun' => $lastRun,
            'backgroundQuiet' => \max($lastRun, (int)$node->db->value('SELECT MIN(created_at) FROM {state}')) < \TIME_NOW - self::QUIET,
            'moduleErrors' => $node->modules()->errors,
            'pages' => $default === null ? [] : $this->adminPages($node, $default),
            'administrationUrl' => $default === null ? '' : $node->config->urls->page('behoerden/aufbauen', $default),
            'peersUrl' => $default === null ? '' : $node->config->urls->page($plain ? 'einstellungen' : 'verwaltung/partner', $default),
            'setupUrl' => $default === null ? '' : $node->config->urls->page('einrichten/ziel', $default),
            'beginning' => $default !== null && $node->extent()->isBeginning($default),
            'plain' => $plain,
        ];
    }

    /**
     * Die Technikseiten der Bibliothek, damit Betreiber sie auch von hier aus finden.
     *
     * @return list<array{title: string, url: string, icon: string, count: int}>
     */
    private function adminPages(Node $node, State $state): array
    {
        $pages = [];
        foreach ($node->ui()->menu(new Context($node, $state, new Request('GET', '/'), new MulinkSession($node), '')) as $group) {
            foreach ($group['key'] === 'admin' ? $group['items'] : [] as $item) {
                foreach ([$item, ...$item['sub']] as $page) {
                    $pages[] = ['title' => $page['title'], 'url' => $node->config->urls->page($page['route'], $state), 'icon' => $page['icon'] ?? 'gear', 'count' => $page['count']];
                }
            }
        }

        return $pages;
    }
}
