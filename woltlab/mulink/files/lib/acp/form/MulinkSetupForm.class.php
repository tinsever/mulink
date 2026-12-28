<?php

declare(strict_types=1);

namespace wcf\acp\form;

use MuLink\Modules\Areas;
use MuLink\Modules\Module;
use MuLink\Support\UserError;
use wcf\acp\page\MulinkOverviewPage;
use wcf\form\AbstractForm;
use wcf\form\AbstractFormBuilderForm;
use wcf\system\exception\UserInputException;
use wcf\system\form\builder\container\FormContainer;
use wcf\system\form\builder\field\CheckboxFormField;
use wcf\system\form\builder\field\MultilineTextFormField;
use wcf\system\form\builder\field\RadioButtonFormField;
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
 * Legt den ersten Staat an. Weitere entstehen auf den Technikseiten.
 */
final class MulinkSetupForm extends AbstractFormBuilderForm
{
    /** Vorsatz der Felder für Module */
    private const MODULE = 'module_';

    /** Wörter, die im Kürzel nichts beitragen */
    private const COMMON = '/^(das|der|die|freie[rs]?|gro(ss|ß)?herzogtum|herzogtum|f(ue|ü)rstentum|k(oe|ö)nigreich|kaiserreich|republik|bundesrepublik|staat|stadtstaat|union|von|und)$/iu';

    public $activeMenuItem = 'wcf.acp.menu.link.mulink.overview';

    public $neededPermissions = ['admin.mulink.canManage'];

    /** @var array<string, Module> */
    private array $modules = [];

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        if (MulinkHandler::getInstance()->status() !== MulinkHandler::EMPTY) {
            HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class));

            exit;
        }
        $this->modules = MulinkHandler::getInstance()->describeModules()->all();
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
            MultilineTextFormField::create('description')
                ->label('wcf.acp.mulink.setup.description')
                ->description('wcf.acp.mulink.setup.description.description')
                ->maximumLength(3000)
                ->rows(4)
                ->value(WCF::getLanguage()->get(\PAGE_DESCRIPTION)),
        ];
        $this->form->appendChild(
            FormContainer::create('state')->label('wcf.acp.mulink.setup.state')->appendChildren($fields)
        );
        if ($this->modules !== []) {
            $titles = \array_map(static fn (Module $module): string => $module->manifest['title'], $this->modules);
            \asort($titles, \SORT_NATURAL | \SORT_FLAG_CASE);
            if (isset($this->modules['bank'])) {
                $this->form->appendChild(FormContainer::create('extentContainer')->label('wcf.acp.mulink.setup.extent')->appendChild(
                    RadioButtonFormField::create('extent')
                        ->label('wcf.acp.mulink.setup.extent.choice')
                        ->description('wcf.acp.mulink.setup.extent.description')
                        ->options([Areas::WHOLE => 'wcf.acp.mulink.setup.extent.whole', Areas::BANK => 'wcf.acp.mulink.setup.extent.bank'])
                        ->value(isset($this->modules['wisim']) ? Areas::WHOLE : Areas::BANK)
                        ->required()
                ));
            }
            $container = FormContainer::create('modulesContainer')
                ->label('wcf.acp.mulink.setup.modules')
                ->description('wcf.acp.mulink.setup.modules.description');
            foreach ($titles as $id => $title) {
                $manifest = $this->modules[$id]->manifest;
                $container->appendChild(
                    CheckboxFormField::create(self::MODULE . $id)
                        ->label('wcf.acp.mulink.setup.module', ['title' => $title])
                        ->description('wcf.acp.mulink.setup.module.description', [
                            'description' => (string)($manifest['description'] ?? ''),
                            'needs' => \implode(', ', \array_map(static fn (string $needed): string => $titles[$needed] ?? $needed, (array)($manifest['needs'] ?? []))),
                        ])
                );
            }
            $this->form->appendChild($container);
        }
    }

    #[\Override]
    protected function finalizeForm()
    {
        parent::finalizeForm();

        $this->form->getButton('submitButton')->label('wcf.acp.mulink.setup');
    }

    /** Kürzel aus dem Namen des Staates. Im Browser macht `js/mulink/setup.js` denselben Vorschlag. */
    private static function handle(string $name): string
    {
        $words = \preg_split('/\s+/u', \trim($name)) ?: [];
        $name = \implode(' ', \array_filter($words, static fn (string $word): bool => \preg_match(self::COMMON, $word) !== 1) ?: $words);
        $handle = \strtr(\mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ç' => 'c', 'ñ' => 'n']);
        $handle = \trim(\substr(\trim((string)\preg_replace('/[^a-z0-9]+/', '-', $handle), '-'), 0, 40), '-');

        return $handle === '' ? 'staat' : $handle;
    }

    #[\Override]
    public function save()
    {
        // Ohne die Datenbankklassen des Forums: Der Staat entsteht in der Bibliothek.
        AbstractForm::save();

        $data = $this->form->getData();
        $name = (string)$data['data']['name'];
        $handle = \trim((string)($data['data']['handle'] ?? '')) ?: self::handle($name);
        $chosen = \array_filter(\array_keys($this->modules), static fn (string $id): bool => (bool)($data['data'][self::MODULE . $id] ?? false));
        try {
            $node = MulinkHandler::getInstance()->node();
            $node->db->transaction(function () use ($node, $data, $name, $handle, $chosen): void {
                $state = $node->states()->create($name, $handle, ['description' => \trim((string)($data['data']['description'] ?? ''))]);
                $node->audit()->add($state->id, (string)WCF::getUser()->userID, 'state.create', ['name' => $state->name]);
                foreach ($chosen as $id) {
                    $node->modules()->enable($state, $id);
                }
                if (($data['data']['extent'] ?? Areas::WHOLE) === Areas::BANK) {
                    $node->areas()->onlyBank($state);
                }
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

        HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class, ['new' => 1]));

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
