<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Http\Upload;
use MuLink\Standalone\Ui\Color;
use MuLink\Standalone\Ui\Css;
use MuLink\Standalone\Ui\Design;
use MuLink\Standalone\Ui\DesignFiles;
use MuLink\Standalone\Ui\DesignStore;
use MuLink\Standalone\Ui\Emblem;
use MuLink\Standalone\Ui\LogoCheck;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Screens\SiteScreen;
use MuLink\Ui\Ui;

/**
 * Aussehen eines Staates. Alles entsteht zuerst als Entwurf, den nur das eigene Konto sieht. Auf diesen Seiten gilt eigenes CSS
 * nie, damit sie auch nach einem Fehler bedienbar bleiben.
 *
 * @phpstan-import-type Choices from Design
 */
final class DesignScreen extends Screen
{
    public const ROUTE = 'verwaltung/aussehen';

    private const HEADS = ['band' => 'Farbfläche mit großem Namen', 'bar' => 'Schmale Zeile', 'cover' => 'Mittig, mit Wappen in der Mitte'];

    private const MENUS = ['top' => 'Oben, unter dem Kopf', 'side' => 'Links, in einer Spalte'];

    private const RADII = ['none' => 'Eckig', 'small' => 'Leicht gerundet', 'medium' => 'Gerundet', 'large' => 'Stark gerundet'];

    private const DENSITIES = ['dense' => 'Eng, mehr auf einen Blick', 'normal' => 'Mittel', 'roomy' => 'Weit, viel Luft'];

    private const GROUNDS = ['' => 'Ohne eigenen Grund', 'light' => 'Auf weißem Grund', 'dark' => 'Auf dunklem Grund'];

    private const FOCUS = ['top' => 'Oberer Teil', 'center' => 'Mitte', 'bottom' => 'Unterer Teil'];

    private DesignStore $store;

    public function register(Ui $ui): void
    {
        $this->store = new DesignStore($this->app);
        $this->store->register();
        $site = $this->app->node()->site();
        $site->addTab('Aussehen', self::ROUTE);
        // Mitteilungen stehen als Glocke im Kopf.
        $site->menu->elsewhere('mitteilungen');
        $o = ['operator' => true, 'nav' => 'auftritt'];
        $ui->route(self::ROUTE, $this->look(...), $o);
        $ui->route(self::ROUTE . '/entwurf', $this->draft(...), $o);
        $ui->route(self::ROUTE . '/css', $this->css(...), $o);
        $ui->route(self::ROUTE . '/datei', $this->file(...), $o);
        $ui->route(self::ROUTE . '/ausgeben', $this->export(...), $o);
    }

    private function log(Context $c, string $action = 'site.design'): void
    {
        $this->app->node()->audit()->add($c->state->id, $c->accountId(), $action, []);
    }

    /** Speichert den Entwurf und zeigt ihn. Auf Wunsch gilt er gleich für alle. @param Choices $choices */
    private function save(Context $c, array $choices, string $route): Response
    {
        $this->store->saveDraft($c->state, $c->accountId(), $choices);
        if ($c->post('sofort') !== '1') {
            return $c->redirect($route, 'Das ist dein Entwurf. Alle anderen sehen weiter die bisherige Gestaltung, bis du ihn übernimmst.', [], 'info');
        }
        $this->store->apply($c->state, $c->accountId());
        $this->log($c);

        return $c->redirect($route, 'Die neue Gestaltung gilt jetzt für alle.');
    }

    /** Knöpfe unter jedem Formular dieser Seiten. @return array<string, mixed> */
    private static function buttons(string $id): array
    {
        return ['id' => $id, 'secondary' => [['Gleich übernehmen', 'sofort', '1']]];
    }

    private function draft(Context $c): Response
    {
        if (!$c->request->isPost()) {
            return $c->redirect(self::ROUTE);
        }
        $back = \preg_match('#^[A-Za-z0-9/._~-]*$#D', $c->post('zurueck')) === 1 ? $c->post('zurueck') : self::ROUTE;
        if ($c->post('was') === 'verwerfen') {
            $this->store->discard($c->state, $c->accountId());

            return $c->redirect($back, 'Der Entwurf ist verworfen.');
        }
        try {
            $this->store->apply($c->state, $c->accountId());
        } catch (UserError $e) {
            return $c->redirect(self::ROUTE, $e->getMessage(), [], 'warning');
        }
        $this->log($c);

        return $c->redirect($back, 'Die neue Gestaltung gilt jetzt für alle.');
    }

    private function look(Context $c): Page|Response
    {
        $now = $this->store->current($c->state, $c->accountId());
        if ($c->isPost('gestaltung')) {
            return $this->save($c, $this->read($c, $now), self::ROUTE);
        }
        $templates = [];
        foreach (Design::all($this->app) as $id => $template) {
            $image = $this->app->paths->root . "/assets/vorlagen/{$id}/bild.webp";
            $templates[$id] = [$template['title'], $template['description'], \is_file($image) ? 'data:image/webp;base64,' . \base64_encode((string)\file_get_contents($image)) : ''];
        }
        $template = Design::of($this->app, $c->state, $now)->template;
        $f = 'gestaltung';
        $like = static fn (string $value): string => "Wie in der Vorlage ({$value})";
        $fonts = \array_map(static fn (array $font): string => $font['title'], Design::FONTS) + ['own' => 'Eigene Schriftdatei'];

        return new Page('Aussehen', [
            SiteScreen::tabs($c, self::ROUTE),
            ...$this->remarks($c, $now),
            Block::form(self::ROUTE, [
                Block::fieldset('Vorlage', [Field::radio('template', '', $templates, (string)$c->old('template', $template['id'], $f), ['required' => true])], 'Sie bestimmt den Grundton. Alles darunter ändert nur, was du anders haben willst.'),
                Block::fieldset('Farben', [
                    Field::make('color', 'color', 'Farbe des Staates', $c->old('color', $now['color'], $f), ['required' => true, 'help' => 'Sie steht im Profil deines Staates. Auch andere Staaten sehen sie dort.']),
                    Field::checkbox('field_own', 'Große Flächen in einer anderen Farbe', (bool)$c->old('field_own', $now['field'] !== '', $f)),
                    Field::make('color', 'field', 'Farbe der Flächen', $c->old('field', $now['field'] ?: $now['color'], $f), ['required' => true, 'help' => 'Kopf, Startseite und Ausweise']),
                    Field::checkbox('link_own', 'Knöpfe und Verweise in einer anderen Farbe', (bool)$c->old('link_own', $now['link'] !== '', $f)),
                    Field::make('color', 'link', 'Farbe der Knöpfe und Verweise', $c->old('link', $now['link'] ?: $now['color'], $f), ['required' => true]),
                ], 'Wo eine Farbe schlecht zu lesen wäre, nimmt µLink einen helleren oder dunkleren Ton davon. Das gilt für die helle und die dunkle Ansicht.'),
                Block::fieldset('Schriften', [
                    Field::select('text', 'Schrift für Texte', ['' => $like(\explode(',', Design::FONTS[$template['font']]['title'])[0])] + $fonts, $c->old('text', $now['text'], $f), ['settled' => true]),
                    Field::file('text_file', 'Datei für Texte', ['accept' => '.woff2,font/woff2', 'help' => self::fontHelp($now['textFile']['name'] ?? '')]),
                    Field::select('heading', 'Schrift für Überschriften und den Namen', ['' => $like(\explode(',', Design::FONTS[$template['font']]['title'])[0])] + $fonts, $c->old('heading', $now['heading'], $f), ['settled' => true]),
                    Field::file('heading_file', 'Datei für Überschriften', ['accept' => '.woff2,font/woff2', 'help' => self::fontHelp($now['headingFile']['name'] ?? '')]),
                ]),
                Block::fieldset('Kopf und Menü', [
                    Field::select('head', 'Kopf', ['' => $like(self::HEADS[$template['head']])] + self::HEADS, $c->old('head', $now['head'], $f), ['settled' => true]),
                    Field::select('menu', 'Menü auf breiten Bildschirmen', ['' => $like(self::MENUS[$template['menu']])] + self::MENUS, $c->old('menu', $now['menu'], $f), ['settled' => true, 'help' => 'Auf dem Telefon liegt es immer hinter einem Knopf.']),
                ]),
                Block::fieldset('Wappen und Logo', [
                    Field::make('static', '', 'Wappen oder Flagge', $c->state->text('flag') === '' ? 'Noch keines hinterlegt. Du änderst es im Staatsprofil.' : 'Kommt aus dem Staatsprofil. Dort änderst du es.'),
                    ...self::picture('logo', $now['logo']['id'] ?? ''),
                    Field::file('logo', 'Logo', ['accept' => 'image/png,image/webp,image/jpeg', 'help' => 'Steht statt Wappen und Name im Kopf und auf der Startseite. Am besten ein breites Bild mit durchsichtigem Grund, als PNG oder WebP.']),
                    Field::select('logo_ground', 'Grund hinter dem Logo', self::GROUNDS, $c->old('logo_ground', $now['logo']['ground'] ?? '', $f), ['settled' => true]),
                    ...($now['logo'] === null ? [] : [Field::checkbox('logo_remove', 'Logo entfernen', false)]),
                ]),
                Block::fieldset('Kopfbild', [
                    ...self::picture('banner', $now['banner']['id'] ?? ''),
                    Field::file('banner', 'Bild', ['accept' => 'image/png,image/jpeg,image/webp', 'help' => 'Ein breites Foto, zum Beispiel eine Landschaft. Es steht als Streifen unter dem Kopf der Startseite.']),
                    Field::text('banner_alt', 'Was ist darauf zu sehen?', $c->old('banner_alt', $now['banner']['alt'] ?? '', $f), ['max' => 300, 'help' => 'Für alle, die das Bild nicht sehen können. Bleibt leer, wenn es nur schmückt.']),
                    Field::select('banner_focus', 'Ausschnitt', self::FOCUS, $c->old('banner_focus', $now['banner']['focus'] ?? 'center', $f), ['help' => 'Welcher Teil zu sehen bleibt, wenn der Bildschirm schmal ist.']),
                    Field::checkbox('banner_everywhere', 'Auch auf den Seiten für Angemeldete, dort flacher', (bool)$c->old('banner_everywhere', $now['banner']['everywhere'] ?? false, $f)),
                    ...($now['banner'] === null ? [] : [Field::checkbox('banner_remove', 'Kopfbild entfernen', false)]),
                ]),
                Block::fieldset('Form und Ansicht', [
                    Field::select('radius', 'Ecken', ['' => 'Wie in der Vorlage'] + self::RADII, $c->old('radius', $now['radius'], $f), ['settled' => true]),
                    Field::select('density', 'Abstände', ['' => 'Wie in der Vorlage'] + self::DENSITIES, $c->old('density', $now['density'], $f), ['settled' => true]),
                    Field::select('scheme', 'Helle oder dunkle Ansicht', ['auto' => 'Jede Person wählt selbst', 'light' => 'Immer hell', 'dark' => 'Immer dunkel'], $c->old('scheme', $now['scheme'], $f), ['help' => 'Manche Menschen brauchen eine der beiden Ansichten. Lass ihnen möglichst die Wahl.']),
                ]),
            ], 'Vorschau', self::buttons($f)),
        ], 'Du probierst zuerst aus. Erst wenn du übernimmst, ändert sich die Seite für alle.', [
            new Button('Wappen ändern', 'verwaltung/staat', [], 'flag'), new Button('Eigenes CSS', self::ROUTE . '/css', [], 'code'), new Button('Als Datei', self::ROUTE . '/datei', [], 'file-export'),
        ]);
    }

    private static function fontHelp(string $name): string
    {
        return ($name === '' ? '' : "Zurzeit: {$name}. ") . 'Format WOFF2, höchstens 1 MB. Achte darauf, dass du die Schrift auf einer Webseite benutzen darfst.';
    }

    /** Das hinterlegte Bild über seinem Feld. @return list<Block> */
    private static function picture(string $name, string $id): array
    {
        return $id === '' ? [] : [Block::picture('seiten/bild/' . $id, $name === 'logo' ? 'Dein Logo' : 'Dein Kopfbild', 0, 0)];
    }

    /**
     * Was das Programm an der Gestaltung ändert und wovor es warnt.
     *
     * @param Choices $now
     * @return list<Block>
     */
    private function remarks(Context $c, array $now): array
    {
        $design = Design::of($this->app, $c->state, $now);
        $blocks = [];
        if ($now['logo'] !== null) {
            foreach (LogoCheck::weakViews($this->app->node()->site()->files->content($c->state->id, $now['logo']['id']) ?? '', $design) as $view) {
                $blocks[] = Block::notice("Dein Logo hebt sich in der {$view} Ansicht kaum vom Kopf ab. Gib ihm unter „Wappen und Logo“ einen Grund.", 'warning');
            }
        }
        if (!isset(Design::all($this->app)[$now['template'] === '' ? Design::DEFAULT : $now['template']])) {
            $blocks[] = Block::notice('Deine Vorlage gibt es nicht mehr. Du siehst die übliche.', 'warning');
        }
        $changes = Color::changes($design->field(), $design->link());
        $number = static fn (float $ratio): string => \number_format(\floor($ratio * 10) / 10, 1, ',', '') . ' zu 1';
        $rows = [];
        foreach (Color::contrasts($design->field(), $design->link()) as $place => [$light, $dark]) {
            $rows[] = ['place' => $place, 'light' => $number($light), 'dark' => $number($dark)];
        }
        $blocks[] = Block::details($changes === [] ? 'Deine Farben sind überall gut lesbar' : 'So bleiben deine Farben lesbar', [
            ...($changes === [] ? [] : [Block::text(\implode("\n", \array_map(static fn (string $change): string => '- ' . $change, $changes)))]),
            Block::table(['place' => 'Kontrast', 'light:num' => 'Hell', 'dark:num' => 'Dunkel'], $rows),
            Block::text('Üblich sind mindestens 4,5 zu 1.'),
        ]);

        return $blocks;
    }

    /** @param Choices $now @return Choices */
    private function read(Context $c, array $now): array
    {
        $upload = static fn (string $name): array|Upload|null => $c->request->files[$name] ?? null;
        $new = [
            'template' => $c->post('template'), 'head' => $c->post('head'), 'menu' => $c->post('menu'), 'color' => $c->post('color'), 'field' => $c->post('field_own') === '1' ? $c->post('field') : '', 'link' => $c->post('link_own') === '1' ? $c->post('link') : '',
            'text' => $c->post('text'), 'heading' => $c->post('heading'), 'radius' => $c->post('radius'), 'density' => $c->post('density'), 'scheme' => $c->post('scheme'),
        ] + $now;
        foreach (['color', 'field', 'link'] as $name) {
            if ($new[$name] !== '' && \preg_match('/^#[0-9a-f]{6}$/iD', $new[$name]) !== 1) {
                throw new UserError('Bitte wähle eine Farbe.', $name);
            }
        }
        foreach (['text' => 'textFile', 'heading' => 'headingFile'] as $use => $key) {
            $file = $upload("{$use}_file");
            if ($file !== null) {
                $new[$key] = $this->store->addFont($c->state, $file['content'], $file['name'], "{$use}_file");
                $new[$use] = 'own';
            } elseif ($new[$use] === 'own' && $new[$key] === null) {
                throw new UserError('Bitte wähle deine Schriftdatei aus.', "{$use}_file");
            }
        }
        $logo = $upload('logo');
        $new['logo'] = $logo !== null ? $this->store->addImage($c->state, $logo, 'logo') : ($c->post('logo_remove') === '1' ? null : $now['logo']);
        $banner = $upload('banner');
        $new['banner'] = $banner !== null ? $this->store->addImage($c->state, $banner, 'banner') : ($c->post('banner_remove') === '1' ? null : $now['banner']);
        if ($new['logo'] !== null) {
            $new['logo'] = ['ground' => $c->post('logo_ground')] + $new['logo'];
        }
        if ($new['banner'] !== null) {
            $new['banner'] = ['alt' => $c->post('banner_alt'), 'focus' => $c->post('banner_focus'), 'everywhere' => $c->post('banner_everywhere') === '1'] + $new['banner'];
        }

        return Design::clean($new);
    }

    // Eigenes CSS

    private function css(Context $c): Page|Response
    {
        $files = new DesignFiles($this->app);
        $route = self::ROUTE . '/css';
        $folder = $files->folder($c->state->handle);
        if ($c->isPost('ordner')) {
            $this->app->paths->prepareData('gestaltung');
            $this->app->paths->prepareData('gestaltung/' . $c->state->handle);

            return $c->redirect($route, 'Der Ordner ist angelegt.');
        }
        $now = $this->store->current($c->state, $c->accountId());
        $bundle = $files->bundle($c->state->id, $now['css']) ?? ['css' => '', 'files' => []];
        if ($c->isPost('css')) {
            $names = \array_diff_key($bundle['files'], \array_flip($c->postList('weg')));
            foreach ($c->request->files as $field => $file) {
                if (\str_starts_with($field, 'file')) {
                    $name = (string)\preg_replace('/[^A-Za-z0-9._-]+/', '-', $file['name']);
                    if (!Css::isName($name)) {
                        throw new UserError('Bitte gib der Datei einen einfachen Namen, zum Beispiel muster.png.', 'file');
                    }
                    $names[$name] = $this->store->addCssFile($c->state, $file['content'], $name, 'file');
                }
            }

            return $this->save($c, ['css' => $this->store->addCss($c->state, $c->request->post('css'), $names)] + $now, $route);
        }
        $rows = [];
        foreach ($bundle['files'] as $name => $id) {
            $file = $this->app->node()->site()->files->find($c->state->id, $id);
            $rows[] = ['name' => Inline::code("url({$name})"), 'size' => $file === null ? '' : \number_format($file['size'] / 1000, 0, ',', '.') . ' KB', 'remove' => Inline::check('weg[]', $name, "{$name} löschen", false)];
        }
        $problem = $files->folderVersion($c->state->handle) === '' ? '' : $files->folderProblem($c->state->handle);

        return new Page('Eigenes CSS', [
            Block::notice('Geht danach etwas nicht mehr, hänge an die Adresse der Seite ?gestaltung=aus an. Dieser Browser zeigt die Seiten dann ohne eigenes CSS. Hier und unter „Aussehen“ gilt es nie.', 'info'),
            Block::form($route, [
                Field::textarea('css', 'CSS', $c->old('css', $bundle['css'], 'css'), ['rows' => 22, 'max' => Css::MAX, 'code' => true, 'placeholder' => ":root {\n  --mu-radius: 12px;\n}", 'help' => 'Es gilt zusätzlich zur Vorlage. Die Namen der Werte und Bausteine stehen in der Hilfe für Betreiber unter „Eigenes CSS“.']),
                ...($rows === [] ? [] : [Block::table(['name' => 'Datei', 'size:num' => 'Größe', 'remove' => 'Löschen'], $rows)]),
                Field::file('file', 'Bilder und Schriften dafür', ['multiple' => true, 'accept' => 'image/png,image/jpeg,image/webp,.woff2,font/woff2', 'help' => 'PNG, JPEG, WebP oder WOFF2. Im CSS nennst du sie beim Namen, zum Beispiel url(muster.png).']),
            ], 'Vorschau', self::buttons('css') + ['wide' => true]),
            Block::section('Gestaltungsordner', [
                ...($problem === '' ? [] : [Block::notice('stil.css im Ordner gilt nicht. ' . $problem, 'warning')]),
                Block::text('Wer Zugang zum Server hat, kann auch mit Dateien arbeiten. Lege im Ordner eine Datei stil.css an und daneben Bilder und Schriften, die sie benutzt. Sie gilt sofort für alle, ohne Vorschau, und vor dem CSS von oben. Aktualisierungen lassen den Ordner in Ruhe. In Sicherungen ist er nicht enthalten.'),
                Block::copy('Ordner', $folder),
                ...(\is_dir($folder) ? [Block::facts(['Zustand' => match (true) {
                    $files->folderVersion($c->state->handle) === '' => 'Noch keine stil.css', $problem === '' => 'stil.css gilt', default => 'stil.css hat einen Fehler',
                }])] : [Block::form($route, [], 'Ordner anlegen', ['id' => 'ordner', 'style' => ''])]),
            ]),
        ], '', [], ['verwaltung/auftritt' => 'Auftritt', self::ROUTE => 'Aussehen']);
    }

    // Als Datei

    private function export(Context $c): Response
    {
        return Response::download($this->store->export($c->state, $c->accountId()), 'gestaltung-' . $c->state->handle . '.json', 'application/json');
    }

    private function file(Context $c): Page|Response
    {
        $route = self::ROUTE . '/datei';
        if ($c->isPost('einspielen')) {
            $file = $c->request->files['file'] ?? throw new UserError('Bitte wähle eine Datei.', 'file');
            $choices = $this->store->import($c->state, $file['content']);
            $this->store->saveDraft($c->state, $c->accountId(), $choices);

            return $c->redirect(self::ROUTE, 'Die Gestaltung aus der Datei ist jetzt dein Entwurf.' . ($choices['css'] === '' ? '' : ' Sie enthält eigenes CSS. Sieh es dir an, bevor du übernimmst.'), [], 'info');
        }
        if ($c->isPost('zurueck')) {
            $this->store->reset($c->state);
            $this->log($c, 'site.design-reset');

            return $c->redirect(self::ROUTE, 'Dein Staat hat wieder die übliche Gestaltung.');
        }

        return new Page('Gestaltung als Datei', [
            Block::section('Ausgeben', [Block::buttons([new Button('Datei herunterladen', self::ROUTE . '/ausgeben', [], 'file-arrow-down', true)])], 'Enthält Vorlage, Farben, Schriften, Logo, Kopfbild und eigenes CSS. Wappen, Startseite, Seiten und Menü sind nicht dabei.'),
            Block::section('Einspielen', [Block::form($route, [Field::file('file', 'Datei', ['required' => true, 'accept' => '.json,application/json'])], 'Als Entwurf öffnen', ['id' => 'einspielen'])], 'Eine Gestaltung aus einem anderen Staat oder von früher. Du siehst sie zuerst nur selbst.'),
            Block::section('Von vorn beginnen', [Block::form($route, [], 'Gestaltung zurücksetzen', ['id' => 'zurueck', 'style' => 'danger', 'confirm' => 'Vorlage, Farben, Schriften, Bilder und eigenes CSS zurücksetzen? Das gilt sofort für alle.'])], 'Setzt alles auf die übliche Vorlage zurück. Die Farbe des Staates, dein Wappen und der Gestaltungsordner bleiben.'),
        ], '', [], ['verwaltung/auftritt' => 'Auftritt', self::ROUTE => 'Aussehen']);
    }
}
