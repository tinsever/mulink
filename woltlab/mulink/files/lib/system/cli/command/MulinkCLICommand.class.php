<?php

declare(strict_types=1);

namespace wcf\system\cli\command;

use MuLink\Storage\BackupFile;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use wcf\system\CLIWCF;
use wcf\system\mulink\MulinkException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\WCF;
use Zend\Console\Exception\RuntimeException as ArgvException;

/**
 * Sichert den Staat und spielt Sicherungen ein. Anders als im Browser gibt es hier keine Zeitgrenze des Webservers und
 * keine Obergrenze für hochgeladene Dateien.
 */
final class MulinkCLICommand implements ICLICommand
{
    #[\Override]
    public function canAccess()
    {
        return (bool)WCF::getSession()->getPermission('admin.mulink.canManage');
    }

    /** @param list<string> $parameters */
    #[\Override]
    public function execute(array $parameters)
    {
        [$action, $file] = $parameters + ['', ''];
        if (!\in_array($action, ['sichern', 'einspielen'], true) || $file === '') {
            throw new ArgvException('', WCF::getLanguage()->get('wcf.acp.mulink.cli.usage') . \PHP_EOL);
        }
        MulinkHandler::loadLibrary();
        Server::relax();
        // Das Kennwort steht nicht im Befehl, sonst bliebe es im Verlauf der Kommandozeile stehen.
        $password = (string)CLIWCF::getReader()->readLine(WCF::getLanguage()->get('wcf.acp.mulink.restore.password') . '> ', '*');
        try {
            $action === 'sichern' ? $this->save($file, $password) : $this->restore($file, $password);
        } catch (UserError | MulinkException $e) {
            throw new ArgvException($e->getMessage(), '');
        }
    }

    private function save(string $file, string $password): void
    {
        $handler = MulinkHandler::getInstance();
        if (!$handler->isReady()) {
            throw new MulinkException(WCF::getLanguage()->get('wcf.mulink.status.' . $handler->status()));
        }
        $node = $handler->node();
        $node->backup()->save($file, $password);
        @\chmod($file, 0600);
        $node->settings->set('', 'last_backup', $node->clock->now());
        $node->audit()->add('', (string)WCF::getUser()->userID, 'backup.export');
        CLIWCF::getReader()->println(WCF::getLanguage()->get('wcf.acp.mulink.cli.saved'));
    }

    private function restore(string $file, string $password): void
    {
        $handler = MulinkHandler::getInstance();
        $backup = BackupFile::open($file, $password);
        CLIWCF::getReader()->println(WCF::getLanguage()->getDynamicVariable('wcf.acp.mulink.cli.checked', ['time' => $backup->head['time'], 'count' => $backup->count]));
        if (!\in_array(CLIWCF::getReader()->readLine(WCF::getLanguage()->get('wcf.acp.mulink.cli.sure') . '> '), ['ja', 'yes'], true)) {
            CLIWCF::getReader()->println(WCF::getLanguage()->get('wcf.acp.mulink.cli.canceled'));

            return;
        }
        $handler->restore($backup);
        $handler->run(20);
        CLIWCF::getReader()->println(WCF::getLanguage()->getDynamicVariable('wcf.acp.mulink.done.restored'));
    }
}
