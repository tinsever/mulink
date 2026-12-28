<?php

declare(strict_types=1);

namespace wcf\acp\action;

use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use wcf\acp\page\MulinkOverviewPage;
use wcf\http\attribute\DisableXsrfCheck;
use wcf\system\exception\IllegalLinkException;
use wcf\system\exception\InvalidSecurityTokenException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;

/**
 * Bestätigt, dass dieses Forum unter der neuen Adresse weiterläuft und keine Kopie ist.
 */
#[DisableXsrfCheck]
final class MulinkMoveAction implements RequestHandlerInterface
{
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        WCF::getSession()->checkPermissions(['admin.mulink.canManage']);
        $handler = MulinkHandler::getInstance();
        if ($request->getMethod() !== 'POST' || $handler->status() !== MulinkHandler::MOVED) {
            throw new IllegalLinkException();
        }
        $body = (array)$request->getParsedBody();
        // Ein gewöhnliches Formular schickt den Sicherheitsschlüssel als Feld, das Forum prüft bei Aktionen nur den Kopf.
        if (!WCF::getSession()->checkSecurityToken(\is_string($body['t'] ?? null) ? $body['t'] : '')) {
            throw new InvalidSecurityTokenException();
        }
        $handler->confirmMove();

        return new RedirectResponse(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class, ['moved' => 1]));
    }
}
