<?php

declare(strict_types=1);

namespace MuLink;

use MuLink\Ui\AccountPassword;

/**
 * Einstellungen der Umgebung, in der die Bibliothek läuft.
 */
final class Config
{
    /**
     * @param string $address Basis der Adressen, etwa `navaria.example` oder `host.example/forum`
     * @param string $secret Anwendungsgeheimnis, schützt die Schlüssel in der Datenbank
     * @param list<string> $moduleDirs Ordner mit Modulen oder einzelne Modulordner
     * @param bool $allowInsecure Erlaubt HTTP und interne Adressen. Nur für Tests auf dem eigenen Rechner.
     * @param AccountPassword|null $password Kennwortabfrage vor Sicherungen und Schlüsseln. Ohne sie genügt dort die Sitzung, das ist nur für Tests gedacht.
     */
    public function __construct(
        public readonly string $address,
        public readonly string $secret,
        public readonly Urls $urls,
        public readonly string $software = 'MuLink',
        public readonly string $version = Version::NUMBER,
        public readonly array $moduleDirs = [],
        public readonly bool $allowInsecure = false,
        public readonly int $maxMessageBytes = 4194304,
        public readonly ?AccountPassword $password = null,
    ) {
    }
}
