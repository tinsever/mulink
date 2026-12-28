<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

/**
 * Der Name des Staates als Schriftzug. Staatsform und Eigenname sind getrennt, damit die Vorlage sie unterschiedlich setzt:
 * „Republik“ leise, „Navaria“ laut.
 */
final class Wordmark
{
    /** Stehen vor der Staatsform, etwa „Freie Stadt“. */
    private const BEFORE = '/^(das|der|die|freie[rs]?|vereinigte[rs]?|heilige[rs]?|demokratische[rs]?|föderale[rs]?|souveräne[rs]?|unabhängige[rs]?|sozialistische[rs]?|königliche[rs]?|kaiserliche[rs]?|autonome[rs]?)$/iu';

    private const FORM = '/(republik|staat|staaten|reich|tum|tümer|union|bund|föderation|stadt|kantone?|provinz(en)?|emirat|sultanat|inseln|grafschaft|territorium|gemeinschaft)$/iu';

    /** Stehen zwischen Staatsform und Name, etwa „Inseln von Kessau“. */
    private const BETWEEN = '/^(und|von|vom|zu|zum|der|des|die|im|am|an)$/iu';

    /** @return array{form: string, own: string} Ohne erkennbare Staatsform steht alles in `own`. */
    public static function split(string $name): array
    {
        $words = \preg_split('/\s+/u', \trim($name)) ?: [$name];
        $seen = false;
        // Das letzte Wort gehört immer zum Namen.
        for ($i = 0; $i < \count($words) - 1; $i++) {
            if (\preg_match(self::FORM, $words[$i]) === 1) {
                $seen = true;
            } elseif (\preg_match($seen ? self::BETWEEN : self::BEFORE, $words[$i]) !== 1) {
                break;
            }
        }

        return $seen ? ['form' => \implode(' ', \array_slice($words, 0, $i)), 'own' => \implode(' ', \array_slice($words, $i))] : ['form' => '', 'own' => \implode(' ', $words)];
    }

    public static function html(string $name, string $tag = 'span', string $class = 'app-name'): string
    {
        $e = static fn (string $t): string => \htmlspecialchars($t, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        ['form' => $form, 'own' => $own] = self::split($name);

        return "<{$tag} class=\"{$class}\">" . ($form === '' ? '' : '<span class="app-name-form">' . $e($form) . '</span> ') . '<span class="app-name-own">' . $e($own) . "</span></{$tag}>";
    }

    /** So viele Zeichen muss eine Zeile fassen, damit kein Wort des Eigennamens bricht. Danach richtet sich die Schriftgröße. */
    public static function fit(string $name): int
    {
        $own = self::split($name)['own'];
        $length = \mb_strlen($own);
        $longest = \max(\array_map(\mb_strlen(...), \preg_split('/\s+|(?<=-)/u', $own) ?: [$own]));

        return \max(4, $length <= 12 ? $length : \max($longest, (int)\ceil($length / 2)));
    }
}
