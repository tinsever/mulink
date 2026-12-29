<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Ui\Button;
use MuLink\Ui\Renderer;
use MuLink\Ui\Text;
use wcf\system\style\FontAwesomeIcon;
use wcf\system\WCF;

/**
 * Stellt die Bausteine mit den Elementen des Forums dar.
 */
final class MulinkRenderer extends Renderer
{
    /** Enthält das laufende Formular Pflichtfelder? */
    private bool $required = false;

    #[\Override]
    protected function icon(string $name): string
    {
        return FontAwesomeIcon::isValidName($name) ? FontAwesomeIcon::fromValues($name, true)->toHtml() . ' ' : '';
    }

    #[\Override]
    protected function buttonClass(string $style, bool $small = false): string
    {
        return 'button' . match ($style) {
            'primary' => ' buttonPrimary', 'danger' => ' mu-danger-button', default => '',
        } . ($small ? ' small' : '');
    }

    /** Aktionen neben der Überschrift der Seite. */
    public function headerButton(Button $button): string
    {
        return '<li>' . $this->button($button) . '</li>';
    }

    #[\Override]
    protected function badge(string $text, string $tone): string
    {
        return '<span class="badge mu-badge-' . self::e($tone) . '">' . self::e($text) . '</span>';
    }

    #[\Override]
    protected function time(int|string|null $time, bool $dateOnly): string
    {
        if ($time === null || $time === '') {
            return '';
        }
        if (\is_string($time) && \preg_match('/^\d{4}-\d{2}-\d{2}$/', $time) === 1) {
            // Ein Kalendertag hat keine Zeitzone.
            $date = new \DateTimeImmutable($time . ' 12:00', new \DateTimeZone('UTC'));

            return '<time datetime="' . $time . '">' . self::e((string)\IntlDateFormatter::formatObject($date, [\IntlDateFormatter::LONG, \IntlDateFormatter::NONE], WCF::getLanguage()->getLocale())) . '</time>';
        }
        $unix = \is_int($time) ? $time : (int)\strtotime($time);
        $date = (new \DateTimeImmutable('@' . $unix))->setTimezone(WCF::getUser()->getTimeZone());
        $text = self::e((string)\IntlDateFormatter::formatObject($date, [\IntlDateFormatter::LONG, $dateOnly ? \IntlDateFormatter::NONE : \IntlDateFormatter::SHORT], WCF::getLanguage()->getLocale()));

        return $dateOnly
            ? '<time datetime="' . $date->format('c') . '">' . $text . '</time>'
            : '<woltlab-core-date-time date="' . $date->format('c') . '"' . ($unix > \TIME_NOW ? ' static' : '') . '>' . $text . '</woltlab-core-date-time>';
    }

    #[\Override]
    protected function section(string $title, string $html, string $intro, array $actions, string $id): string
    {
        $buttons = $actions === [] ? '' : '<div class="mu-section-actions">' . \implode('', \array_map(fn (Button $b): string => $this->smallButton($b), $actions)) . '</div>';
        $head = $title === '' && $intro === '' && $buttons === '' ? '' : '<header class="sectionHeader mu-section-head"><div>'
            . ($title === '' ? '' : '<h2 class="sectionTitle">' . self::e($title) . '</h2>') . ($intro === '' ? '' : '<p class="sectionDescription">' . self::e($intro) . '</p>') . '</div>' . $buttons . '</header>';

        return '<section class="section"' . ($id === '' ? '' : ' id="' . self::e($id) . '"') . '>' . $head . $html . '</section>';
    }

    private function smallButton(Button $button): string
    {
        return '<a class="' . $this->buttonClass($button->primary ? 'primary' : '', true) . '" href="' . $this->url($button->route, $button->params) . '">' . ($button->icon === '' ? '' : $this->icon($button->icon)) . '<span>' . self::e($button->text) . '</span></a>';
    }

    #[\Override]
    protected function notice(string $text, string $tone, ?Button $action = null): string
    {
        $type = match ($tone) {
            'danger' => 'error', 'success', 'warning' => $tone, default => 'info',
        };

        return '<woltlab-core-notice type="' . $type . '"><div class="mu-notice-body"><span>' . Text::inline($text) . '</span>' . ($action === null ? '' : $this->smallButton($action)) . '</div></woltlab-core-notice>';
    }

    #[\Override]
    protected function empty(string $text): string
    {
        return '<woltlab-core-notice type="info">' . self::e($text) . '</woltlab-core-notice>';
    }

    #[\Override]
    protected function tableClass(): string
    {
        return 'table mu-table';
    }

    #[\Override]
    protected function tabs(array $tabs): string
    {
        $html = '';
        foreach ($tabs as $tab) {
            $html .= '<li' . ($tab['active'] ? ' class="active"' : '') . '><a href="' . $this->url($tab['route'], $tab['params'] ?? []) . '"' . ($tab['active'] ? ' aria-current="page"' : '') . '>' . self::e($tab['title'])
                . (($tab['count'] ?? 0) > 0 ? ' <span class="badge">' . (int)$tab['count'] . '</span>' : '') . '</a></li>';
        }

        return '<nav class="tabMenu mu-tab-menu"><ul>' . $html . '</ul></nav>';
    }

    #[\Override]
    protected function pages(int $page, int $pages, string $route, array $params): string
    {
        // Das Element des Forums hängt `pageNo` an. Die Seite übersetzt das in den Namen der Bibliothek.
        return $pages <= 1 ? '' : '<footer class="contentFooter"><div class="paginationBottom"><woltlab-core-pagination page="' . $page . '" count="' . $pages . '" url="' . $this->url($route, $params) . '"></woltlab-core-pagination></div></footer>';
    }

    #[\Override]
    protected function submitRow(string $buttons): string
    {
        $notice = $this->required ? '<p class="formFieldRequiredNotice"><span class="formFieldRequired">*</span> ' . WCF::getLanguage()->get('wcf.global.form.required') . '</p>' : '';
        $this->required = false;

        return $notice . '<div class="formSubmit">' . $buttons . '</div>';
    }

    /**
     * Das Skript des Forums (Core/Bootstrap) stellt jedes `form[method=get]` auf POST um. Ohne Angabe gilt im Browser
     * ebenfalls GET, und die Adresse behält die Filter.
     */
    #[\Override]
    protected function getMethod(): string
    {
        return '';
    }

    #[\Override]
    protected function getHidden(string $route): string
    {
        // Ohne freundliche Adressen steht die Route als erster Teil im Abfrageteil und darf Punkte enthalten.
        $html = '';
        foreach (\explode('&', (string)\parse_url($this->c->url($route), \PHP_URL_QUERY)) as $part) {
            if ($part !== '') {
                [$name, $value] = \array_pad(\explode('=', $part, 2), 2, '');
                $html .= '<input type="hidden" name="' . self::e(\urldecode($name)) . '" value="' . self::e(\urldecode($value)) . '">';
            }
        }

        return $html;
    }

    #[\Override]
    protected function fieldset(string $title, array $fields, string $intro, bool $collapsed, bool $optional = false): string
    {
        if ($collapsed) {
            return parent::fieldset($title, $fields, $intro, true);
        }
        $html = \implode('', \array_map(fn ($f): string => $f instanceof \MuLink\Ui\Field ? $this->field($f) : $this->block($f), $fields));

        return '<section class="section mu-fieldset' . ($optional ? ' mu-choice' : '') . '"><header class="sectionHeader"><h2 class="sectionTitle">' . self::e($title) . '</h2>' . ($intro === '' ? '' : '<p class="sectionDescription">' . self::e($intro) . '</p>') . '</header>' . $html . '</section>';
    }

    #[\Override]
    protected function fieldRow(string $label, string $control, bool $hasError, ?string $for, bool $required): string
    {
        $class = $hasError ? ' class="formError"' : '';
        // Eine Auswahl mit Vorgabe kann niemand leer lassen, sie braucht keinen Hinweis.
        $required = $required && \str_contains($control, ' required');
        $this->required = $this->required || ($required && $label !== '');
        if ($label === '') {
            return "<dl{$class}><dt></dt><dd>{$control}</dd></dl>";
        }
        $text = self::e($label) . ($required ? ' <span class="formFieldRequired" aria-hidden="true">*</span>' : '');
        if ($for !== null) {
            return "<dl{$class}><dt><label for=\"{$for}\">{$text}</label></dt><dd>{$control}</dd></dl>";
        }
        $id = $this->id('gruppe');

        // Die Gruppe steht im `dd`: Ein `dl` mit eigener Rolle wäre für Vorleseprogramme keine Liste mehr, `dt` und `dd` hingen frei.
        $role = \str_contains($control, 'type="radio"') ? 'radiogroup' : 'group';

        return "<dl{$class}><dt id=\"{$id}\">{$text}</dt><dd><div role=\"{$role}\" aria-labelledby=\"{$id}\">{$control}</div></dd></dl>";
    }
}
