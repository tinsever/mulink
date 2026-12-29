<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Federation\State;
use MuLink\Modules\Extent;
use MuLink\Standalone\App;
use MuLink\Standalone\Configuration;
use MuLink\Standalone\Maintenance\Requirements;
use MuLink\Standalone\Setup\Installer;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Support\UserError;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    public function testNewInstance(): void
    {
        $paths = Instance::paths();
        $installer = new Installer($paths);
        $app = $installer->prepare('https://navaria.example/', Instance::database());
        self::assertFalse($app->config->isInstalled());
        self::assertSame('https://navaria.example', $app->config->url());
        self::assertGreaterThanOrEqual(43, \strlen($app->config->text('secret')));
        self::assertFalse($app->config->allowsInsecure());
        self::assertFalse($app->migration()->isNeeded());
        $state = $installer->createState($app, 'Republik Navaria', 'navaria', 'Ein Inselstaat.', '#1D5C63', ['flughafen', 'gibtesnicht']);
        self::assertTrue($state->isDefault);
        self::assertSame('navaria.example', $state->address);
        self::assertTrue($app->node()->modules()->isActive($state, 'flughafen'));
        self::assertFalse($app->node()->modules()->isActive($state, 'gesetzblatt'));
    }

    public function testModulesBringWhatTheyNeed(): void
    {
        $installer = new Installer(Instance::paths());
        $app = $installer->prepare('https://navaria.example/', Instance::database());
        // Die Börse baut auf der Wirtschaft auf. Wer nur die Börse wählt, bekommt beide.
        $state = $installer->createState($app, 'Republik Navaria', 'navaria', '', '#1D5C63', ['boerse']);
        self::assertTrue($app->node()->modules()->isActive($state, 'boerse'));
        self::assertTrue($app->node()->modules()->isActive($state, 'wisim'));
    }

    public function testSmallExtentsFromTheCommandLine(): void
    {
        $installer = new Installer(Instance::paths());
        $app = $installer->prepare('https://navaria.example/', Instance::database());
        $modules = static fn (State $state): array => \array_keys($app->node()->modules()->active($state));
        $plain = $installer->createState($app, 'Republik Navaria', 'navaria', '', '#1D5C63', [], Extent::PLAIN);
        self::assertEqualsCanonicalizing(['bank', 'flughafen'], $modules($plain));
        self::assertTrue($app->node()->extent()->kits()['bank']->isReady($plain));
        self::assertFalse($app->node()->extent()->isBeginning($plain));
        self::assertTrue($app->node()->areas()->isOff($plain, 'mail'));
        $flights = $installer->createState($app, 'Südmark', 'suedmark', '', '#1D5C63', ['flughafen'], Extent::PLAIN);
        self::assertSame(['flughafen'], $modules($flights));
        // Ohne Wirtschaft keine Börse, ohne Bank keine Wirtschaft.
        $economy = $installer->createState($app, 'Ostmark', 'ostmark', '', '#1D5C63', ['boerse'], Extent::ECONOMY);
        self::assertEqualsCanonicalizing(['bank', 'wisim', 'boerse'], $modules($economy));
        $this->expectException(UserError::class);
        $installer->createState($app, 'Nordmark', 'nordmark', '', '#1D5C63', [], 'halb');
    }

    public function testBrowserSetupLeavesTheChoiceOpen(): void
    {
        $installer = new Installer(Instance::paths());
        $app = $installer->prepare('https://navaria.example/', Instance::database());
        $state = $installer->createState($app, 'Republik Navaria', 'navaria', '', '#1D5C63', [], '');
        self::assertTrue($app->node()->extent()->isBeginning($state));
        self::assertSame([], $app->node()->modules()->active($state));
    }

    public function testDataFolderIsProtected(): void
    {
        $app = Instance::create()->app;
        $data = $app->paths->data;
        self::assertStringContainsString('Require all denied', (string)\file_get_contents($data . '/.htaccess'));
        self::assertFileExists($data . '/index.php');
        self::assertStringContainsString("if (!defined('MULINK'))", (string)\file_get_contents($data . '/config.php'));
        if ($app->config->database()['driver'] === 'sqlite') {
            self::assertMatchesRegularExpression('/^db-[0-9a-f]{32}\.sqlite$/', $app->config->database()['file']);
        }
        if (\DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0, \fileperms($data . '/config.php') & 0007, 'Andere Benutzer des Servers dürfen die Zugangsdaten nicht lesen.');
        }
    }

    public function testFinishedInstanceCannotBeOverwritten(): void
    {
        $app = Instance::create()->app;
        $installer = new Installer($app->paths);
        $installer->discard();
        self::assertFileExists($app->paths->data('config.php'));
        $this->expectException(UserError::class);
        $installer->prepare('https://navaria.example', Instance::database());
    }

    public function testDiscardRemovesEverything(): void
    {
        $paths = Instance::paths();
        $installer = new Installer($paths);
        $app = $installer->prepare('https://navaria.example', Instance::database());
        $database = $app->config->database();
        $installer->discard();
        self::assertFileDoesNotExist($paths->data('config.php'));
        if ($database['driver'] === 'sqlite') {
            self::assertFileDoesNotExist($paths->data($database['file']));
        }
        self::assertFalse((new App($paths))->config->exists());
        // Danach geht ein neuer Anlauf mit derselben Datenbank.
        self::assertTrue($installer->prepare('https://navaria.example', $database)->config->exists());
    }

    public function testMysqlInput(): void
    {
        self::assertSame(['host' => 'db.example', 'port' => 3307], \array_intersect_key(Installer::mysql('db.example:3307', 3306, 'staat', 'nutzer', 'geheim', 'MULINK_'), ['host' => 1, 'port' => 1]));
        self::assertSame('mulink_', Installer::mysql('localhost', 3306, 'staat', 'nutzer', '', ' MULINK_ ')['prefix']);
        foreach ([['local host', 'staat', 'nutzer', 'mulink_', 'host'], ['localhost', '', 'nutzer', 'mulink_', 'dbname'], ['localhost', 'staat;x', 'nutzer', 'mulink_', 'dbname'], ['localhost', 'staat', '', 'mulink_', 'user'], ['localhost', 'staat', 'nutzer', 'mu-', 'prefix']] as [$host, $name, $user, $prefix, $field]) {
            try {
                Installer::mysql($host, 3306, $name, $user, 'geheim', $prefix);
                self::fail("Das Feld {$field} hätte auffallen müssen.");
            } catch (UserError $e) {
                self::assertSame($field, $e->field);
            }
        }
    }

    public function testMissingDatabaseServerIsExplained(): void
    {
        $this->expectException(UserError::class);
        $this->expectExceptionMessage(\extension_loaded('pdo_mysql') ? 'Der Datenbankserver antwortet nicht' : 'fehlt die PHP-Erweiterung pdo_mysql');
        (new Installer(Instance::paths()))->testDatabase(Installer::mysql('127.0.0.1', 1, 'staat', 'nutzer', 'geheim', 'mulink_'));
    }

    public function testRequirementsOfThisServer(): void
    {
        self::assertFalse(Requirements::isBlocked(Requirements::check(Instance::paths())));
        self::assertTrue(Requirements::isBlocked([['title' => 'PHP', 'tone' => 'danger', 'text' => '']]));
    }

    public function testConfigurationSurvivesSpecialCharacters(): void
    {
        $app = Instance::create(['backup_password' => "a'b\\c\"d\$e?>"])->app;
        $app->config->save(['database' => ['password' => "x'\\?><?php"] + $app->config->database()]);
        $again = Configuration::load($app->paths);
        self::assertSame("a'b\\c\"d\$e?>", $again->text('backup_password'));
        self::assertSame("x'\\?><?php", $again->database()['password']);
    }

    public function testLogHidesSecrets(): void
    {
        $app = Instance::create()->app;
        $number = $app->log->exception(new \RuntimeException('Zugang ' . $app->config->text('secret') . ' und ' . $app->config->text('backup_password')));
        $log = (string)\file_get_contents($app->paths->data('protokoll.php'));
        self::assertStringStartsWith('<?php http_response_code(404); exit;', $log);
        self::assertStringContainsString($number, $log);
        self::assertStringContainsString('Zugang *** und ***', $log);

        $repeat = static fn (): string => $app->log->exception(new \RuntimeException('immer wieder'));
        $first = $repeat();
        self::assertNotSame($first, $app->log->exception(new \RuntimeException('etwas anderes')));
        self::assertSame($first, $repeat());
        self::assertSame(1, \substr_count((string)\file_get_contents($app->paths->data('protokoll.php')), 'immer wieder'));
    }
}
