<?php

declare(strict_types=1);

namespace wcf\page;

use Laminas\Diactoros\Response as PsrResponse;
use Laminas\Diactoros\Stream;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Page;
use Psr\Http\Message\ResponseInterface;
use wcf\system\exception\IllegalLinkException;
use wcf\system\MetaTagHandler;
use wcf\system\mulink\MulinkAddress;
use wcf\system\mulink\MulinkBreadcrumb;
use wcf\system\mulink\MulinkException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkNotifier;
use wcf\system\mulink\MulinkPageRoute;
use wcf\system\mulink\MulinkRenderer;
use wcf\system\mulink\MulinkSession;
use wcf\system\page\PageLocationManager;
use wcf\system\WCF;
use wcf\util\StringUtil;

/**
 * Rahmen für alle Seiten von µLink. Inhalt und Berechtigungen im Einzelnen liefert die Bibliothek.
 */
final class MulinkPage extends AbstractPage
{
    public const PAGE_IDENTIFIER = 'com.tinsever.wcf.mulink.Page';

    public $neededPermissions = ['user.mulink.canUse'];

    public $templateName = 'mulink';

    public $templateNameApplication = 'wcf';

    private string $route = '';

    /** @var array<string, mixed> */
    private array $query = [];

    private ?State $state = null;

    private ?Page $page = null;

    private string $status = '';

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        [$path, $this->query] = MulinkAddress::parseQuery();
        $route = MulinkPageRoute::strip($path) ?? '';
        $handle = null;
        if (\preg_match('#^~([a-z0-9-]+)(?:/(.*))?$#', $route, $m) === 1) {
            $handle = $m[1];
            $route = $m[2] ?? '';
        }
        $this->route = $route;
        // Die Blätterfunktion des Forums zählt mit eigenem Namen.
        if (isset($this->query['pageNo'])) {
            $this->query['seite'] = $this->query['pageNo'];
            unset($this->query['pageNo']);
        }

        $handler = MulinkHandler::getInstance();
        $this->status = $handler->status();
        if ($this->status !== MulinkHandler::READY) {
            return;
        }
        $this->state = $handler->stateByHandle($handle) ?? throw new IllegalLinkException();
        $this->canonicalURL = $handler->node()->config->urls->page($this->route, $this->state);
    }

    #[\Override]
    public function readData()
    {
        parent::readData();

        if ($this->state === null) {
            return $this->unavailable();
        }

        $handler = MulinkHandler::getInstance();
        $node = $handler->node();
        try {
            $request = Request::fromGlobals($this->route);
        } catch (UserError $e) {
            // Etwa eine zu große Datei. Ohne lesbare Anfrage bleibt nur die Meldung.
            $request = new Request('GET', '/' . $this->route);
            WCF::getSession()->register('mulink:flash', ['text' => $e->getMessage(), 'tone' => 'danger']);
        }
        // Routing des Forums gehört nicht zur Anfrage, sonst stünde es in Rücksprungadressen.
        $request = new Request($request->method, $request->path, $this->query, $request->post, $request->body, $request->headers, $request->clientIp, $request->files);

        $result = $node->ui()->handle($this->state, $request, new MulinkSession($node));
        $node->runDeferred();
        if ($request->isPost()) {
            $handler->poke();
        }
        if (WCF::getUser()->userID) {
            MulinkNotifier::getInstance()->synchronize(WCF::getUser()->userID);
        }
        if ($result instanceof Response) {
            return self::respond($result);
        }
        $this->page = $result;
        $this->locate();
    }

    public static function respond(Response $response): ResponseInterface
    {
        $body = new Stream($response->file ?? 'php://temp', 'wb+');
        if ($response->file === null) {
            $body->write($response->body);
        }
        $body->rewind();

        return new PsrResponse($body, $response->status, $response->headers);
    }

    private function unavailable(): void
    {
        \http_response_code(503);
        \header('Retry-After: 3600');
    }

    private function locate(): void
    {
        \assert($this->page !== null && $this->state !== null);
        $page = $this->page;
        $urls = MulinkHandler::getInstance()->node()->config->urls;
        if ($page->status !== 200) {
            \http_response_code($page->status);
        }
        if ($this->route === '') {
            return;
        }
        // Der nächste Vorgänger kommt zuerst, der Staat zuletzt.
        $crumbs = \array_reverse(['' => $this->state->name] + $page->breadcrumbs, true);
        $number = 0;
        foreach ($crumbs as $route => $title) {
            PageLocationManager::getInstance()->addParentLocation(self::PAGE_IDENTIFIER, --$number, new MulinkBreadcrumb($title, $urls->page((string)$route, $this->state)));
        }
    }

    /** Suchmaschinen sollen nur finden, was jeder Gast ohne Filter sieht. */
    private function isIndexable(): bool
    {
        return $this->page !== null && $this->page->status === 200 && MULINK_ALLOW_SPIDERS && !WCF::getUser()->userID && \array_diff_key($this->query, ['seite' => true]) === [];
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        if ($this->page === null || $this->state === null) {
            WCF::getTPL()->assign([
                'mulinkPage' => null,
                'mulinkStatus' => $this->status,
                'mulinkIsOperator' => (bool)WCF::getSession()->getPermission('admin.mulink.canManage'),
                'allowSpidersToIndexThisPage' => false,
            ]);

            return;
        }

        $node = MulinkHandler::getInstance()->node();
        $context = $this->page->context ?? throw new MulinkException('Die Seite stammt nicht aus der Bibliothek.');
        $renderer = new MulinkRenderer();
        $content = $renderer->content($this->page);
        $menu = $node->ui()->menu($context);
        $figures = $context->figures();
        $indexable = $this->isIndexable();

        if ($indexable) {
            $title = $this->page->title;
            $description = StringUtil::truncate($this->page->intro !== '' ? $this->page->intro : $this->state->text('description'), 250);
            MetaTagHandler::getInstance()->addTag('og:title', 'og:title', $title . ' - ' . WCF::getLanguage()->get(PAGE_TITLE), true);
            MetaTagHandler::getInstance()->addTag('og:url', 'og:url', $this->canonicalURL, true);
            MetaTagHandler::getInstance()->addTag('og:type', 'og:type', 'website', true);
            if ($description !== '') {
                MetaTagHandler::getInstance()->addTag('og:description', 'og:description', $description, true);
            }
        }

        $states = [];
        if (\count($node->states()->all()) > 1) {
            foreach ($node->states()->all() as $state) {
                $states[] = ['name' => $state->name, 'link' => $node->config->urls->page('', $state), 'active' => $state->id === $this->state->id];
            }
        }

        $figure = $node->members()->showsFigure($this->state, $context->figures()) ? $context->figure() : null;
        WCF::getTPL()->assign([
            'mulinkPage' => $this->page,
            'mulinkContent' => $content,
            'mulinkBadge' => $this->page->badge === null ? '' : (\is_string($this->page->badge) ? '<span class="badge">' . StringUtil::encodeHTML($this->page->badge) . '</span>' : $renderer->inline($this->page->badge)),
            'mulinkActions' => \implode('', \array_map($renderer->headerButton(...), $this->page->actions)),
            'mulinkMenu' => \array_map(static fn (array $group): array => $group + ['links' => \array_map(
                static fn (array $item): array => $item + ['link' => $context->url($item['route'])],
                $group['items']
            )], $menu),
            'mulinkFooter' => \array_map(static fn (array $link): array => $link + ['link' => $context->url($link['route'])], $node->site()->pages->footer($this->state->id, $context->session->accountId() !== null)),
            'mulinkState' => $this->state,
            'mulinkStates' => $states,
            'mulinkFigure' => $figure,
            'mulinkFigureAvatar' => $figure === null ? '' : $renderer->avatar($figure),
            'mulinkFigureLink' => $figure === null ? '' : $context->url('figuren/' . $figure->id),
            'mulinkFigures' => $figures,
            'mulinkFiguresLink' => $context->url('figuren'),
            'mulinkSwitchLink' => $context->url('figur-wechseln'),
            'mulinkRoute' => $this->route,
            'mulinkNoticeTypes' => ['success', 'warning', 'info'],
            'mulinkOverviewLink' => $context->url(''),
            'allowSpidersToIndexThisPage' => $indexable,
        ]);
        if (!$indexable && $this->page->status !== 200) {
            WCF::getTPL()->assign('canonicalURL', '');
        }
    }
}
