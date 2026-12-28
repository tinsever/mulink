<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use MuLink\Federation\State;
use MuLink\Http\Url;
use MuLink\Node;
use wcf\system\io\HttpFactory;
use wcf\system\WCF;

/**
 * Prüft, ob andere Staaten dieses Forum erreichen. Die Anfragen gehen wie von außen an die öffentliche Adresse.
 */
final class MulinkSelfTest
{
    public const OK = 'success';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    /** @var list<array{check: string, title: string, tone: string, text: string}> */
    private array $results = [];

    private readonly ClientInterface $client;

    public function __construct(private readonly Node $node, private readonly State $state)
    {
        $this->client = HttpFactory::makeClient([
            RequestOptions::TIMEOUT => 8,
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::HTTP_ERRORS => false,
        ]);
    }

    /** @return list<array{check: string, title: string, tone: string, text: string}> */
    public function run(): array
    {
        $this->results = [];
        $this->server();
        // Ohne erreichbare Adresse wären die übrigen Abfragen nur Folgefehler.
        if ($this->address()) {
            $this->wellKnown();
            if ($this->inbox()) {
                $this->authorization();
            }
            $this->secret();
        }
        $this->background();
        $this->modules();

        return $this->results;
    }

    /** @param array<string, mixed> $variables */
    private function add(string $check, string $tone, string $phrase = 'ok', array $variables = []): void
    {
        $this->results[] = [
            'check' => $check,
            'title' => WCF::getLanguage()->get('wcf.acp.mulink.selfTest.' . $check),
            'tone' => $tone,
            'text' => WCF::getLanguage()->getDynamicVariable("wcf.acp.mulink.selfTest.{$check}.{$phrase}", $variables),
        ];
    }

    private function server(): void
    {
        if (!\extension_loaded('sodium')) {
            $this->add('server', self::WARNING, 'slow');
        } elseif (!\extension_loaded('gmp') && !\extension_loaded('bcmath')) {
            $this->add('server', self::OK, 'math', ['php' => \PHP_VERSION]);
        } else {
            $this->add('server', self::OK, 'ok', ['php' => \PHP_VERSION]);
        }
    }

    private function address(): bool
    {
        $url = $this->node->config->urls->page('', $this->state);
        $host = (string)\parse_url($url, \PHP_URL_HOST);
        $variables = ['address' => $this->state->address, 'host' => $host];
        if ($host === 'localhost' || $host === '127.0.0.1' || \str_ends_with($host, '.localhost') || \str_ends_with($host, '.local')) {
            $this->add('address', self::ERROR, 'local', $variables);

            return false;
        }
        [$status, , $error] = $this->fetch('GET', $url);
        if ($status === 0) {
            $this->add('address', self::ERROR, \preg_match('/ssl|tls|certificate/i', $error) === 1 ? 'tls' : 'unreachable', $variables + ['error' => $error]);

            return false;
        }
        if ($status >= 500 && $status !== 503) {
            $this->add('address', self::ERROR, 'status', $variables + ['status' => $status]);

            return false;
        }
        $this->add('address', self::OK, 'ok', $variables);

        return true;
    }

    private function wellKnown(): void
    {
        $written = MulinkWellKnown::write($this->node);
        [$host, $path] = \array_pad(\explode('/', $this->state->address, 2), 2, '');
        $scheme = (string)\parse_url(MulinkAddress::base(), \PHP_URL_SCHEME);
        $root = "{$scheme}://{$host}/" . MulinkWellKnown::PATH;
        $variables = ['url' => $root, 'forumUrl' => MulinkWellKnown::url(), 'written' => $written];
        // Partner fragen zuerst das Hauptverzeichnis der Domain, danach den Ordner des Forums.
        foreach (\array_unique([$root, MulinkWellKnown::url()]) as $url) {
            // Eine Weiterleitung des Webservers ist erlaubt.
            [$status, $body] = $this->fetch('GET', $url, redirects: 3);
            $data = \json_decode($body, true);
            if ($status !== 200 || !\is_array($data)) {
                continue;
            }
            foreach (\is_array($data['states'] ?? null) ? $data['states'] : [] as $entry) {
                if (($entry['id'] ?? null) === $this->state->id) {
                    $this->add('wellKnown', self::OK, 'ok', ['url' => $url] + $variables);

                    return;
                }
            }
            $this->add('wellKnown', self::ERROR, 'foreign', ['url' => $url] + $variables);

            return;
        }
        $this->add('wellKnown', self::ERROR, $written ? 'blocked' : 'missing', $variables);
    }

    private function inbox(): bool
    {
        $url = $this->node->config->urls->endpoint('inbox', $this->state);
        [$status, $body, $error] = $this->fetch('POST', $url, ['Content-Type' => 'application/json'], '{}');
        $data = \json_decode($body, true);
        if (\is_string($data['error']['code'] ?? null)) {
            $this->add('inbox', self::OK);

            return true;
        }
        $this->add('inbox', self::ERROR, \in_array($status, [401, 403, 406, 419, 429], true) ? 'blocked' : 'broken', ['url' => $url, 'status' => $status, 'error' => $error]);

        return false;
    }

    /** Manche Webserver geben den Kopf „Authorization“ nicht an PHP weiter. Mit falschem Schlüssel muss die Antwort anders lauten als ohne. */
    private function authorization(): void
    {
        $url = Url::with($this->node->config->urls->endpoint('api', $this->state), ['path' => 'me']);
        [, $without] = $this->fetch('GET', $url);
        [, $with] = $this->fetch('GET', $url, ['Authorization' => 'Bearer mulink_' . \str_repeat('0', 40)]);
        $this->add('authorization', $with !== '' && $with !== $without ? self::OK : self::WARNING, $with !== '' && $with !== $without ? 'ok' : 'missing');
    }

    /** Die Datei mit dem Geheimnis muss beim Aufruf über das Web leer bleiben. */
    private function secret(): void
    {
        [, $body] = $this->fetch('GET', MulinkAddress::base() . MulinkSecret::FILE);
        $secret = (string)MulinkSecret::read();
        $this->add('secret', \str_contains($body, $secret) ? self::ERROR : self::OK, \str_contains($body, $secret) ? 'open' : 'ok', ['file' => MulinkSecret::FILE]);
    }

    private function background(): void
    {
        $lastRun = (int)$this->node->settings->get('', 'last_run', 0);
        $variables = [
            'time' => $lastRun,
            'url' => MulinkAddress::base() . 'index.php?cronjob-perform/',
        ];
        if ($lastRun === 0) {
            $this->add('background', self::WARNING, 'never', $variables);
        } elseif ($lastRun < \TIME_NOW - 900) {
            $this->add('background', self::WARNING, 'old', $variables);
        } else {
            $this->add('background', self::OK, 'ok', $variables);
        }
    }

    private function modules(): void
    {
        foreach ($this->node->modules()->errors as $id => $message) {
            $this->add('module', self::ERROR, 'error', ['id' => $id, 'message' => $message]);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string, string} Status, Inhalt und Fehlertext. Status 0 heißt: keine Verbindung.
     */
    private function fetch(string $method, string $url, array $headers = [], ?string $body = null, int $redirects = 0): array
    {
        try {
            $response = $this->client->request($method, $url, [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body,
                RequestOptions::ALLOW_REDIRECTS => $redirects === 0 ? false : ['max' => $redirects],
            ]);

            return [$response->getStatusCode(), (string)$response->getBody(), ''];
        } catch (GuzzleException $e) {
            return [0, '', $e->getMessage()];
        }
    }
}
