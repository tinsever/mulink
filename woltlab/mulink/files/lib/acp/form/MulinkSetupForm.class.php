<?php

declare(strict_types=1);

namespace wcf\acp\form;

use MuLink\Federation\State;
use MuLink\Federation\States;
use MuLink\Support\UserError;
use wcf\acp\page\MulinkOverviewPage;
use wcf\form\AbstractForm;
use wcf\form\AbstractFormBuilderForm;
use wcf\system\exception\UserInputException;
use wcf\system\form\builder\container\FormContainer;
use wcf\system\form\builder\field\TextFormField;
use wcf\system\form\builder\field\validation\FormFieldValidationError;
use wcf\system\form\builder\IFormDocument;
use wcf\system\mulink\MulinkAddress;
use wcf\system\mulink\MulinkException;
use wcf\system\mulink\MulinkHandler;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;
use wcf\util\HeaderUtil;

/**
 * Legt den ersten Staat an. Was er kann, fragt danach die Einrichtung auf den Seiten des Staates.
 */
final class MulinkSetupForm extends AbstractFormBuilderForm
{
    public $activeMenuItem = 'wcf.acp.menu.link.mulink.overview';

    public $neededPermissions = ['admin.mulink.canManage'];

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        if (MulinkHandler::getInstance()->status() !== MulinkHandler::EMPTY) {
            HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class));

            exit;
        }
    }

    #[\Override]
    protected function createForm()
    {
        parent::createForm();

        $name = WCF::getLanguage()->get(\PAGE_TITLE);
        $fields = [
            TextFormField::create('name')
                ->label('wcf.acp.mulink.setup.name')
                ->description('wcf.acp.mulink.setup.name.description')
                ->required()
                ->maximumLength(120)
                ->value($name),
            TextFormField::create('handle')
                ->label('wcf.acp.mulink.setup.handle')
                ->description('wcf.acp.mulink.setup.handle.description')
                ->maximumLength(40),
        ];
        $this->form->appendChild(
            FormContainer::create('state')->label('wcf.acp.mulink.setup.state')->appendChildren($fields)
        );
    }

    #[\Override]
    protected function finalizeForm()
    {
        parent::finalizeForm();

        $this->form->getButton('submitButton')->label('wcf.acp.mulink.setup');
    }

    #[\Override]
    public function save()
    {
        // Ohne die Datenbankklassen des Forums: Der Staat entsteht in der Bibliothek.
        AbstractForm::save();

        $data = $this->form->getData();
        $name = (string)$data['data']['name'];
        $handle = \trim((string)($data['data']['handle'] ?? '')) ?: States::suggestHandle($name);
        try {
            $node = MulinkHandler::getInstance()->node();
            $state = $node->db->transaction(static function () use ($node, $name, $handle): State {
                // Die Beschreibung des Forums ist ohnehin öffentlich und lässt sich im Profil ändern.
                $state = $node->states()->create($name, $handle, ['description' => \mb_substr(\trim(WCF::getLanguage()->get(\PAGE_DESCRIPTION)), 0, 3000)]);
                $node->audit()->add($state->id, (string)WCF::getUser()->userID, 'state.create', ['name' => $state->name]);
                $node->extent()->begin($state);

                return $state;
            });
        } catch (UserError | MulinkException $e) {
            $field = $e instanceof UserError && $this->form->getNodeById((string)$e->field) !== null ? (string)$e->field : 'name';
            $this->form->getNodeById($field)->addValidationError(new FormFieldValidationError('mulink', 'wcf.acp.mulink.error', ['message' => $e->getMessage()]));
            // Der verworfene Staat liegt noch im Zwischenspeicher des Knotens.
            MulinkHandler::getInstance()->reset();

            throw new UserInputException($field);
        }
        MulinkHandler::getInstance()->synchronize();
        MulinkHandler::getInstance()->poke();
        $this->saved();

        HeaderUtil::redirect($node->config->urls->page('einrichten/ziel', $state));

        exit;
    }

    #[\Override]
    protected function setFormAction()
    {
        $this->form->action(LinkHandler::getInstance()->getControllerLink(self::class));
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        WCF::getTPL()->assign('address', MulinkAddress::protocol());
    }
}
