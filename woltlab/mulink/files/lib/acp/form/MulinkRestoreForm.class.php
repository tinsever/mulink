<?php

declare(strict_types=1);

namespace wcf\acp\form;

use MuLink\Storage\BackupFile;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use wcf\acp\page\MulinkOverviewPage;
use wcf\form\AbstractForm;
use wcf\system\exception\UserInputException;
use wcf\system\mulink\MulinkException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkSecret;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;
use wcf\util\HeaderUtil;

/**
 * Bringt einen Staat zurück, solange µLink nicht läuft: aus einer Sicherung oder mit der alten Schlüsseldatei.
 * Im laufenden Betrieb gibt es dafür die Seite „Sicherung“.
 */
final class MulinkRestoreForm extends AbstractForm
{
    public $activeMenuItem = 'wcf.acp.menu.link.mulink.overview';

    public $neededPermissions = ['admin.mulink.canManage'];

    private string $status = '';

    private string $mode = '';

    private string $password = '';

    private bool $sure = false;

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        $this->status = MulinkHandler::getInstance()->status();
        if (!\in_array($this->status, [MulinkHandler::EMPTY, MulinkHandler::SECRET], true)) {
            HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class));

            exit;
        }
    }

    #[\Override]
    public function readFormParameters()
    {
        parent::readFormParameters();

        $this->mode = ($_POST['mode'] ?? '') === 'secret' ? 'secret' : 'backup';
        $this->password = (string)($_POST['password'] ?? '');
        $this->sure = isset($_POST['sure']);
    }

    #[\Override]
    public function save()
    {
        parent::save();

        $this->mode === 'secret' ? $this->importSecret() : $this->restore();
        MulinkHandler::getInstance()->poke();
        $this->saved();

        HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class, ['restored' => 1]));

        exit;
    }

    private function importSecret(): void
    {
        $content = (string)\file_get_contents($this->upload('secretFile'));
        try {
            if (!MulinkSecret::import(MulinkHandler::getInstance()->settings(), $content)) {
                throw new UserInputException('secretFile', WCF::getLanguage()->get('wcf.acp.mulink.restore.secret.error.wrong'));
            }
        } catch (MulinkException $e) {
            throw new UserInputException('secretFile', $e->getMessage());
        }
        MulinkHandler::getInstance()->reset();
    }

    private function restore(): void
    {
        $handler = MulinkHandler::getInstance();
        MulinkHandler::loadLibrary();
        $file = $this->upload('backupFile');
        Server::relax();
        try {
            $backup = BackupFile::open($file, $this->password);
            if ($this->status === MulinkHandler::SECRET && !$this->sure) {
                throw new UserInputException('sure', WCF::getLanguage()->getDynamicVariable('wcf.acp.mulink.restore.sure.error'));
            }
            $handler->restore($backup);
        } catch (UserError $e) {
            throw new UserInputException($e->field === 'password' ? 'password' : 'backupFile', $e->getMessage());
        } catch (MulinkException $e) {
            throw new UserInputException('backupFile', $e->getMessage());
        }
    }

    /** Ort der hochgeladenen Datei auf dem Server */
    private function upload(string $name): string
    {
        $file = $_FILES[$name] ?? [];
        $code = $file['error'] ?? \UPLOAD_ERR_NO_FILE;
        if ($code === \UPLOAD_ERR_OK && \is_string($file['tmp_name'] ?? null) && \is_uploaded_file($file['tmp_name'])) {
            return $file['tmp_name'];
        }

        throw new UserInputException($name, WCF::getLanguage()->getDynamicVariable(match ($code) {
            \UPLOAD_ERR_NO_FILE => 'wcf.global.form.error.empty',
            \UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE => 'wcf.acp.mulink.restore.file.error.size',
            default => 'wcf.upload.error.uploadFailed',
        }));
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        WCF::getTPL()->assign([
            'status' => $this->status,
            'sure' => $this->sure,
            'secretFile' => MulinkSecret::FILE,
        ]);
    }
}
