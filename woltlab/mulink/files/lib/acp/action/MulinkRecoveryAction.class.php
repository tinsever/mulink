<?php

declare(strict_types=1);

namespace wcf\acp\action;

use MuLink\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use wcf\http\attribute\DisableXsrfCheck;
use wcf\page\MulinkPage;
use wcf\system\exception\IllegalLinkException;
use wcf\system\exception\InvalidSecurityTokenException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\WCF;

/**
 * Lädt die Wiederherstellungsdatei eines Staates herunter.
 */
#[DisableXsrfCheck]
final class MulinkRecoveryAction implements RequestHandlerInterface
{
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        WCF::getSession()->checkPermissions(['admin.mulink.canManage']);
        $handler = MulinkHandler::getInstance();
        if ($request->getMethod() !== 'POST' || !$handler->isReady()) {
            throw new IllegalLinkException();
        }
        $body = (array)$request->getParsedBody();
        // Ein gewöhnliches Formular schickt den Sicherheitsschlüssel als Feld, das Forum prüft bei Aktionen nur den Kopf.
        if (!WCF::getSession()->checkSecurityToken(\is_string($body['t'] ?? null) ? $body['t'] : '')) {
            throw new InvalidSecurityTokenException();
        }
        $node = $handler->node();
        $state = $node->states()->find(\is_string($body['state'] ?? null) ? $body['state'] : '');
        if ($state === null || !$state->hasRootSecret) {
            throw new IllegalLinkException();
        }
        $content = $node->states()->recoveryFile($state);
        $node->settings->set($state->id, 'recovery_saved', \TIME_NOW);
        $node->audit()->add($state->id, (string)WCF::getUser()->userID, 'key.recovery', []);

        return MulinkPage::respond(Response::download($content, "wiederherstellung-{$state->handle}.json", 'application/json'));
    }
}
