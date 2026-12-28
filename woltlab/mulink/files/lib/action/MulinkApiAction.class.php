<?php

declare(strict_types=1);

namespace wcf\action;

use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Support\ProtocolError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use wcf\http\attribute\DisableXsrfCheck;
use wcf\page\MulinkPage;
use wcf\system\mulink\MulinkAddress;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkWellKnown;
use wcf\system\WCF;

/**
 * Endpunkte für andere Staaten und Anwendungen. Sie weisen sich mit Unterschriften oder einem Zugangsschlüssel aus,
 * deshalb gelten Sitzung, Formularschutz, Wartungsmodus und Anmeldezwang hier nicht.
 */
#[DisableXsrfCheck]
final class MulinkApiAction implements RequestHandlerInterface
{
    public const AVAILABLE_DURING_OFFLINE_MODE = true;

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        WCF::getSession()->disableUpdate();
        WCF::getSession()->deleteIfNew();
        // Programme brauchen keine Sitzung, und ohne Cookies dürfen Zwischenspeicher öffentliche Antworten behalten.
        \header_remove('Set-Cookie');

        return MulinkPage::respond($this->answer());
    }

    private function answer(): Response
    {
        MulinkHandler::loadLibrary();
        $handler = MulinkHandler::getInstance();
        $status = $handler->status();
        if ($status === MulinkHandler::EMPTY) {
            return Response::error(new ProtocolError('not_found', 'Hier gibt es noch keinen Staat.'));
        }
        if ($status !== MulinkHandler::READY) {
            return Response::error(new ProtocolError('unavailable', 'µLink ist vorübergehend nicht erreichbar.'));
        }
        $node = $handler->node();
        [$path, $query] = MulinkAddress::parseQuery();
        if ($path === MulinkWellKnown::PATH) {
            return $node->endpoint()->wellKnown();
        }
        if (\str_ends_with($path, MulinkAddress::OPENID)) {
            [$handle, $name, $rest] = [\rtrim(\substr($path, 0, -\strlen(MulinkAddress::OPENID)), '/'), 'openid', ''];
        } else {
            [, $handle, $name, $rest] = \array_pad(\explode('/', $path, 4), 4, '');
        }
        $state = $handle === '' && $name === 'openid' ? $node->states()->default() : $node->states()->byHandle($handle);
        if ($state === null) {
            return Response::error(new ProtocolError('not_found', 'Diesen Staat gibt es hier nicht.'));
        }
        // Anwendungen dürfen den Pfad der Schnittstelle auch anhängen: `…/api/entities` statt `…/api&path=entities`.
        if ($name === 'api' && $rest !== '') {
            $query += ['path' => $rest];
        }
        $raw = Request::fromGlobals($path);
        $response = $node->endpoint()->handle($state, $name, new Request($raw->method, $raw->path, $query, $raw->post, $raw->body, $raw->headers, $raw->clientIp, $raw->files));
        $node->runDeferred();

        return $response;
    }
}
