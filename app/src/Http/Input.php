<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

/**
 * Liest aus der Anfrage des Webservers, welche Seite gemeint ist. Seiten kommen als `/post/neu` oder, ohne
 * Umschreiben der Adressen, als `index.php?r=post/neu`.
 */
final class Input
{
    private function __construct(
        public readonly string $path,
        public readonly string $base,
        public readonly string $host,
        public readonly bool $https,
        public readonly string $endpoint,
        public readonly string $handle,
        public readonly ?bool $rewriteSeen,
    ) {
    }

    /** Liest `$_SERVER` und `$_GET` und entfernt dort die eigenen Steuerparameter. */
    public static function fromGlobals(): self
    {
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $base = \rtrim(\str_replace('\\', '/', \dirname($script)), '/');
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $uri = (string)\preg_replace('#^https?://[^/]+#i', '', $uri);
        $path = \rawurldecode((string)\strtok($uri, '?'));
        $path = $base !== '' && \str_starts_with($path, $base . '/') ? \substr($path, \strlen($base)) : ($path === $base ? '/' : $path);
        $path = (string)\preg_replace('#^/+(index\.php(/|$))?#', '', $path);
        if (\is_string($_GET['r'] ?? null)) {
            $path = $_GET['r'];
        }
        $endpoint = \is_string($_GET['x'] ?? null) ? $_GET['x'] : '';
        $handle = $endpoint !== '' && \is_string($_GET['s'] ?? null) ? $_GET['s'] : '';
        unset($_GET['r']);
        if ($endpoint !== '') {
            unset($_GET['x'], $_GET['s']);
        }
        if (\trim($path, '/') === '.well-known/mulink.json') {
            $endpoint = 'mulink';
        } elseif ($endpoint === '' && \preg_match('#^(?:([^/]+)/)?\.well-known/openid-configuration$#D', \trim($path, '/'), $m) === 1) {
            // Beschreibung für Standardbibliotheken von OpenID Connect, je Staat unter seiner eigenen Adresse
            [$endpoint, $handle] = ['openid', $m[1] ?? ''];
        }
        self::passAuthorization();

        return new self(\trim($path, '/'), $base, \strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')), self::isHttps(), $endpoint, $handle, self::rewriteSeen());
    }

    /** Adresse, unter der die Anwendung gerade aufgerufen wird. */
    public function url(): string
    {
        return ($this->https ? 'https://' : 'http://') . $this->host . $this->base;
    }

    public static function isHttps(): bool
    {
        $s = $_SERVER;

        return !\in_array(\strtolower((string)($s['HTTPS'] ?? '')), ['', 'off', '0'], true)
            || (string)($s['SERVER_PORT'] ?? '') === '443'
            || \strtolower(\trim(\explode(',', (string)($s['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https'
            || \strtolower((string)($s['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on'
            || \strtolower((string)($s['HTTP_FRONT_END_HTTPS'] ?? '')) === 'on';
    }

    /** Die .htaccess setzt eine Marke. Fehlt sie unter Apache, werden Adressen dort nicht umgeschrieben. */
    private static function rewriteSeen(): ?bool
    {
        foreach (['MULINK_REWRITE', 'REDIRECT_MULINK_REWRITE', 'REDIRECT_REDIRECT_MULINK_REWRITE'] as $name) {
            if (($_SERVER[$name] ?? '') !== '') {
                return true;
            }
        }
        if (\PHP_SAPI === 'cli-server') {
            return true;
        }

        return \preg_match('/apache|litespeed/i', (string)($_SERVER['SERVER_SOFTWARE'] ?? '')) === 1 ? false : null;
    }

    /** Auf CGI-Webspace steht der Kopf Authorization an wechselnden Stellen. */
    private static function passAuthorization(): void
    {
        if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '') {
            return;
        }
        $value = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($value === '' && \function_exists('getallheaders')) {
            $value = \array_change_key_case(\getallheaders() ?: [])['authorization'] ?? '';
        }
        if (\is_string($value) && $value !== '') {
            $_SERVER['HTTP_AUTHORIZATION'] = $value;
        } else {
            unset($_SERVER['HTTP_AUTHORIZATION']);
        }
    }

    public static function isLocalHost(string $host): bool
    {
        $name = \trim((string)\preg_replace('/:\d+$/', '', \strtolower($host)), '[]');

        return $name === 'localhost' || $name === '::1' || \str_starts_with($name, '127.') || \preg_match('/\.(test|localhost|internal)$/', $name) === 1 || !\str_contains($name, '.');
    }
}
