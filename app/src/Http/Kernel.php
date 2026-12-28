<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Standalone\Configuration;
use MuLink\Standalone\Log;
use MuLink\Standalone\Maintenance\Backups;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Setup\Wizard;
use MuLink\Standalone\Ui\DesignFiles;
use MuLink\Standalone\Ui\Emblem;
use MuLink\Standalone\Ui\Frame;
use MuLink\Support\ProtocolError;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Page;
use MuLink\Version;

/**
 * Ablauf einer Anfrage: Einrichtung, Aktualisierung, Endpunkte, Seiten, danach Arbeit im Hintergrund.
 */
final class Kernel
{
    /** Diese Seiten bleiben im Wartungsmodus für alle erreichbar. */
    private const OPEN_IN_MAINTENANCE = ['anmelden', 'anmelden/code', 'abmelden', 'darstellung', 'impressum', 'datenschutz', 'notzugang'];

    private const FILES = ['mu.css' => 'text/css; charset=utf-8', 'mu.js' => 'text/javascript; charset=utf-8'];

    private function __construct(private readonly App $app, private readonly Input $input)
    {
    }

    public static function main(): void
    {
        $paths = Paths::detect();
        self::guard(new Log($paths->data));
        \ignore_user_abort(true);
        \header_remove('X-Powered-By');
        if (\is_string($_GET['datei'] ?? null) && isset(self::FILES[$_GET['datei']])) {
            self::sendFile($paths, $_GET['datei']);

            return;
        }
        $config = Configuration::load($paths);
        // Die Einrichtung erkennt HTTPS auch hinter einem Vorschaltserver, den noch niemand eintragen konnte.
        if ($config->isInstalled()) {
            Proxies::apply($config->trustedProxies());
        }
        $input = Input::fromGlobals();
        $app = new App($paths, null, $input->rewriteSeen);
        self::guard($app->log);
        (new self($app, $input))->handle();
    }

    /** Fehler landen im Protokoll und nie auf der Seite. */
    public static function guard(Log $log): void
    {
        @\ini_set('display_errors', '0');
        \error_reporting(\E_ALL);
        \set_error_handler(static function (int $level, string $message, string $file, int $line) use ($log): bool {
            if ((\error_reporting() & $level) !== 0 && !\in_array($level, [\E_DEPRECATED, \E_USER_DEPRECATED], true)) {
                $log->exception(new \ErrorException($message, 0, $level, $file, $line));
            }

            return true;
        });
        \set_exception_handler(static function (\Throwable $e) use ($log): void {
            Plain::error($log->exception($e));
        });
        static $registered = false;
        if (!$registered) {
            $registered = true;
            \register_shutdown_function(static function () use ($log): void {
                $e = \error_get_last();
                if ($e !== null && \in_array($e['type'], [\E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR], true)) {
                    $number = $log->exception(new \ErrorException($e['message'], 0, $e['type'], $e['file'], $e['line']));
                    if (!\headers_sent()) {
                        Plain::error($number);
                    }
                }
            });
        }
    }

    /** Im Quelltext liegen die Dateien der Bibliothek nicht im Webordner. */
    private static function sendFile(Paths $paths, string $name): void
    {
        \header('Content-Type: ' . self::FILES[$name]);
        \header('Cache-Control: public, max-age=31536000, immutable');
        \header('X-Content-Type-Options: nosniff');
        \readfile($paths->library . '/resources/ui/' . $name);
    }

    private function handle(): void
    {
        if (!$this->app->config->isInstalled()) {
            if ($this->input->endpoint === 'pruefung') {
                $this->ping();
            } elseif ($this->input->endpoint !== '') {
                Response::error(new ProtocolError('unavailable', 'Dieser Server wird gerade eingerichtet.'))->send();
            } else {
                (new Wizard($this->app, $this->input))->handle();
            }

            return;
        }
        if ($this->input->endpoint === 'pruefung') {
            $this->ping();

            return;
        }
        try {
            $this->app->connection();
        } catch (\PDOException $e) {
            $number = $this->app->log->exception($e);
            if ($this->input->endpoint !== '') {
                Response::error(new ProtocolError('unavailable', 'Dieser Server ist vorübergehend nicht erreichbar.'))->send();
            } else {
                Plain::send('Die Datenbank antwortet nicht', 'Bitte versuche es in einigen Minuten noch einmal. Betreiber finden die Ursache im Protokoll unter der Nummer ' . $number . '.', 503, ['Retry-After' => '120']);
            }

            return;
        }
        if (!$this->migrate()) {
            return;
        }
        if (\is_string($_GET['zeichen'] ?? null)) {
            Emblem::response($this->app->node()->states()->byHandle($_GET['zeichen']), ($_GET['form'] ?? '') === 'quadrat')->send();

            return;
        }
        if (\is_string($_GET['auftritt'] ?? null)) {
            (new DesignFiles($this->app))->response($this->app->node()->states()->byHandle($_GET['auftritt']), $_GET)->send();

            return;
        }
        $this->input->endpoint !== '' ? $this->endpoint() : $this->page();
    }

    /** @return bool false, wenn die Antwort schon verschickt ist */
    private function migrate(): bool
    {
        if (!$this->app->migration()->isNeeded()) {
            return true;
        }
        if ($this->input->endpoint !== '') {
            Response::error(new ProtocolError('unavailable', 'Dieser Server wird gerade aktualisiert.', ['retryAfter' => 60]))->send();

            return false;
        }
        $gate = new OperatorGate($this->app);
        $withBackup = true;
        try {
            if ($gate->isSubmitted('aktualisieren')) {
                $gate->verify();
                $withBackup = ($_POST['ohne_sicherung'] ?? '') !== '1';
            }
            if ($this->app->migration()->run($withBackup)) {
                if ($gate->isSubmitted('aktualisieren')) {
                    Response::redirect($this->app->config->url() . '/', 303)->send();

                    return false;
                }

                return true;
            }
            Plain::send('Aktualisierung läuft', 'Die Anwendung wird gerade aktualisiert. Diese Seite lädt sich gleich neu.', 503, ['Retry-After' => '10', 'Refresh' => '5']);
        } catch (UserError $e) {
            Plain::send('Aktualisierung unterbrochen', $e->getMessage(), 503, ['Retry-After' => '300'], $gate->form('aktualisieren', 'Noch einmal versuchen', '<label class="mu-check"><input type="checkbox" name="ohne_sicherung" value="1"> <span>Ohne vorherige Sicherung aktualisieren</span></label>'));
        } catch (\Throwable $e) {
            $number = $this->app->log->exception($e);
            Plain::send('Aktualisierung unterbrochen', 'Beim Aktualisieren ist ein Fehler aufgetreten. Deine Daten sind unverändert. Betreiber finden die Ursache im Protokoll unter der Nummer ' . $number . '.', 503, ['Retry-After' => '300'], $gate->form('aktualisieren', 'Noch einmal versuchen', '<label class="mu-check"><input type="checkbox" name="ohne_sicherung" value="1"> <span>Ohne vorherige Sicherung aktualisieren</span></label>'));
        }

        return false;
    }

    private function ping(): void
    {
        $token = \is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
        if ($this->app->config->text('secret') === '' || !$this->app->checkPing($token)) {
            Response::error(new ProtocolError('not_found', 'Diesen Endpunkt gibt es nicht.'))->send();

            return;
        }
        // Lädt die ganze Anwendung. Eine unvollständige Aktualisierung fällt so sofort auf.
        $this->app->node();
        $this->app->migration()->fingerprint();
        Response::json([
            'version' => Version::NUMBER, 'authorization' => ($_SERVER['HTTP_AUTHORIZATION'] ?? '') === 'Bearer ' . $token,
            'body' => \hash('sha256', (string)\file_get_contents('php://input')), 'rewrite' => $this->input->rewriteSeen, 'https' => $this->input->https,
        ])->send();
    }

    private function endpoint(): void
    {
        $node = $this->app->node();
        if ($this->input->endpoint === 'mulink') {
            $response = $node->endpoint()->wellKnown();
        } else {
            $state = $this->input->handle === '' ? $node->states()->default() : $node->states()->byHandle($this->input->handle);
            try {
                $response = $state === null
                    ? Response::error(new ProtocolError('not_found', 'Diesen Staat gibt es hier nicht.'))
                    : $node->endpoint()->handle($state, $this->input->endpoint, Request::fromGlobals($this->input->path));
            } catch (UserError $e) {
                $response = Response::error(new ProtocolError('too_large', $e->getMessage()));
            }
        }
        $response->send();
        $finished = $this->finish();
        $node->runDeferred();
        if ($finished) {
            $this->app->backgroundRun()->afterPage(true);
        }
    }

    private function page(): void
    {
        if (!$this->isCanonical()) {
            return;
        }
        $node = $this->app->node();
        $states = $node->states()->all();
        [$state, $route] = Addresses::resolve($this->input->path, $states);
        if ($state === null) {
            throw new \RuntimeException('In der Datenbank gibt es keinen Staat.');
        }
        if ($state->isDefault && $route === $state->handle && $route !== '') {
            // Die ausgeschriebene Adresse des Standardstaats führt auch zum Ziel.
            Response::redirect($this->app->addresses()->page('', $state))->send();

            return;
        }
        if (\in_array($_GET['gestaltung'] ?? null, ['aus', 'an'], true)) {
            // Notausgang: Dieser Browser zeigt die Seiten einen Tag lang ohne eigenes CSS.
            $off = $_GET['gestaltung'] === 'aus';
            \setcookie(Frame::PLAIN, $off ? '1' : '', ['expires' => $off ? \time() + 86400 : 1, 'path' => $this->input->base . '/', 'secure' => $this->app->config->isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
            Response::redirect($this->app->addresses()->page($route, $state), 303)->send();

            return;
        }
        $session = new WebSession($node, $this->app->accounts(), $this->app->options(), $this->app->addresses(), $this->input->base . '/', $this->app->config->isHttps());
        $session->useState($state);
        $result = $this->result($state, $route, $session);
        $frame = new Frame($this->app, $session);
        if ($result instanceof Page) {
            $nonce = \base64_encode(\random_bytes(16));
            $result = new Response($result->status, $frame->render($result, $nonce), ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'] + $this->headers("'self' 'nonce-{$nonce}'") + ($result->status === 503 ? ['Retry-After' => '600'] : []));
        } else {
            $result = new Response($result->status, $result->body, $result->headers + $this->headers("'none'"), file: $result->file);
        }
        $session->save();
        $session->sendCookie();
        $this->send($result);
        $finished = $this->finish();
        $node->runDeferred();
        if ($this->input->path !== '' || $finished || $session->accountId() !== null) {
            $this->app->backgroundRun()->afterPage($finished);
        }
    }

    private function result(State $state, string $route, WebSession $session): Page|Response
    {
        $node = $this->app->node();
        $limit = Server::bytes((string)\ini_get('post_max_size'));
        $method = \strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $problem = null;
        if ($method === 'POST' && $_POST === [] && $limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
            $problem = 'Die Dateien sind zusammen zu groß. Dieser Server nimmt höchstens ' . Backups::limit('post_max_size') . ' auf einmal an.';
        } else {
            try {
                $request = Request::fromGlobals($route);
            } catch (UserError $e) {
                $problem = $e->getMessage() . ' Erlaubt sind ' . Backups::limit('upload_max_filesize', 'post_max_size') . ' je Datei.';
            }
        }
        if ($problem !== null) {
            $session->set('flash', ['text' => $problem, 'tone' => 'danger']);

            return Response::redirect($this->app->addresses()->page($route, $state), 303);
        }
        if ((bool)$this->app->options()->get('maintenance') && !$session->isOperator() && !\in_array($route, self::OPEN_IN_MAINTENANCE, true)) {
            $text = $this->app->options()->text('maintenance_text');
            $page = new Page('Wartungsarbeiten', [Block::notice($text === '' ? 'Wir arbeiten gerade an der Technik. Bitte schau später wieder vorbei.' : $text, 'warning'), ...($session->accountId() === null ? [Block::buttons([new Button('Anmelden', 'anmelden')])] : [])]);
            $page->status = 503;
            $page->context = new Context($node, $state, $request, $session, 'wartung');

            return $page;
        }

        return $node->ui()->handle($state, $request, $session);
    }

    /** Leitet auf die eingerichtete Adresse um. Nach einem Umzug bietet die Seite an, die neue zu übernehmen. */
    private function isCanonical(): bool
    {
        $url = $this->app->config->url();
        $host = \strtolower((string)\preg_replace('#^https?://([^/]+).*$#', '$1', $url));
        $given = \strtolower(\trim(\explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''))[0])) === $host ? $host : $this->input->host;
        $samePath = (string)\parse_url($url, \PHP_URL_PATH) === $this->input->base;
        if ($given === $host && $samePath && ($this->input->https || !$this->app->config->isHttps() || Proxies::claimsHttps() || isset($_COOKIE['mulink_https']))) {
            return true;
        }
        $target = $url . '/' . ($this->input->path === '' ? '' : ($this->app->usesRewrite() ? \implode('/', \array_map(\rawurlencode(...), \explode('/', $this->input->path))) : 'index.php?r=' . \rawurlencode($this->input->path)));
        if ($given === $host && $samePath) {
            // Hinter manchen Vorschaltservern ist HTTPS nicht zu erkennen. Die Marke verhindert eine Schleife.
            \setcookie('mulink_https', '1', ['expires' => \time() + 3600, 'path' => $this->input->base . '/', 'samesite' => 'Lax']);
            Response::redirect($target, 302)->send();

            return false;
        }
        if ($samePath && \preg_replace('/^www\./', '', $given) === \preg_replace('/^www\./', '', $host)) {
            Response::redirect($target, 301)->send();

            return false;
        }
        (new Moved($this->app, $this->input))->handle($target);

        return false;
    }

    /** @return array<string, string> */
    private function headers(string $style): array
    {
        return Headers::page($style, $this->app->config->allowsInsecure(), $this->app->config->isHttps() && $this->input->https);
    }

    private function send(Response $response): void
    {
        if (\ini_get('zlib.output_compression') === '' || \ini_get('zlib.output_compression') === '0') {
            \header('Content-Length: ' . $response->length());
        }
        $response->send();
    }

    /** Schließt die Antwort ab, wenn der Server das kann. Danach darf die Arbeit länger dauern. */
    private function finish(): bool
    {
        if (\function_exists('fastcgi_finish_request')) {
            return \fastcgi_finish_request();
        }
        if (\function_exists('litespeed_finish_request')) {
            \litespeed_finish_request();

            return true;
        }
        while (\ob_get_level() > 0) {
            \ob_end_flush();
        }
        \flush();

        return false;
    }
}
