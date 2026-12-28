<?php

declare(strict_types=1);

namespace MuLink\Standalone;

/**
 * Ordner der Anwendung. Der Datenordner darf auch außerhalb des Webordners liegen: über die Umgebungsvariable
 * MULINK_DATA oder eine Datei `datenordner.php`, die den Pfad zurückgibt.
 */
final class Paths
{
    public function __construct(public readonly string $root, public readonly string $data, public readonly string $library)
    {
    }

    public static function detect(?string $data = null): self
    {
        $root = \dirname(__DIR__);
        if ($data === null || $data === '') {
            $env = \getenv('MULINK_DATA') ?: ($_SERVER['MULINK_DATA'] ?? $_SERVER['REDIRECT_MULINK_DATA'] ?? '');
            $data = \is_string($env) ? $env : '';
        }
        if ($data === '' && \is_file($root . '/datenordner.php')) {
            $custom = require $root . '/datenordner.php';
            $data = \is_string($custom) ? $custom : '';
        }
        if ($data !== '' && \preg_match('#^(/|[A-Za-z]:[\\\\/])#', $data) !== 1) {
            $data = $root . '/' . $data;
        }

        return new self($root, \rtrim($data === '' ? $root . '/daten' : $data, '/\\'), \is_dir($root . '/lib/src') ? $root . '/lib' : \dirname($root) . '/lib');
    }

    /** @return list<string> */
    public function moduleDirs(): array
    {
        return \array_values(\array_filter([$this->root . '/module', \dirname($this->library) . '/modules'], \is_dir(...)));
    }

    public function data(string $name): string
    {
        return $this->data . '/' . $name;
    }

    /** Legt den Datenordner mit seinen Schutzdateien an. */
    public function prepareData(string $sub = ''): string
    {
        $dir = $sub === '' ? $this->data : $this->data($sub);
        if (!\is_dir($dir) && !@\mkdir($dir, 0750, true) && !\is_dir($dir)) {
            throw new \RuntimeException('Der Datenordner lässt sich nicht anlegen.');
        }
        foreach ([$this->data, $dir] as $folder) {
            if (!\is_file($folder . '/.htaccess')) {
                @\file_put_contents($folder . '/.htaccess', self::DENY);
            }
            if (!\is_file($folder . '/index.php')) {
                @\file_put_contents($folder . '/index.php', "<?php\n\nhttp_response_code(404);\n");
            }
        }

        return $dir;
    }

    public const DENY = <<<'HTACCESS'
        # Dieser Ordner ist von außen nicht abrufbar.
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order deny,allow
            Deny from all
        </IfModule>

        HTACCESS;
}
