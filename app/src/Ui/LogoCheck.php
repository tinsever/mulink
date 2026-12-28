<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Site\Files;

/** Prüft, ob sich ein Logo in der hellen und in der dunklen Ansicht vom Kopf abhebt. */
final class LogoCheck
{
    private const SIDE = 64;

    /** @return list<string> Ansichten, in denen es kaum zu sehen ist: „hellen“, „dunklen“ */
    public static function weakViews(string $content, Design $design): array
    {
        $colors = self::colors($content);
        if ($colors === []) {
            return [];
        }
        $ground = $design->choices['logo']['ground'] ?? '';
        $light = Color::light($design->field(), $design->link());
        $dark = Color::dark($design->field(), $design->link());
        $views = match (true) {
            $ground === 'light' => ['hellen' => ['#ffffff'], 'dunklen' => ['#ffffff']],
            $ground === 'dark' => ['hellen' => [Color::DARK_PAGE], 'dunklen' => [Color::DARK_PAGE]],
            $design->head === 'band' => ['hellen' => [$light['field']], 'dunklen' => [$dark['field']]],
            // Der Einband ist auf der Startseite dunkel, auf den anderen Seiten wie die Seite selbst.
            $design->head === 'cover' => ['hellen' => [Color::LIGHT_PAGE, $light['deep']], 'dunklen' => [Color::DARK_PAGE, $dark['deep']]],
            default => ['hellen' => [Color::LIGHT_PAGE], 'dunklen' => [Color::DARK_PAGE]],
        };
        $weak = [];
        foreach ($views as $view => $grounds) {
            foreach ($grounds as $color) {
                $seen = \array_sum(\array_filter($colors, static fn (int $count, string $c): bool => Color::contrast($c, $color) >= 2.5, \ARRAY_FILTER_USE_BOTH));
                if ($seen < \array_sum($colors) * 0.4 && !\in_array($view, $weak, true)) {
                    $weak[] = $view;
                }
            }
        }

        return $weak;
    }

    /** Deckende Farben und wie oft sie vorkommen, aus einer kleinen Fassung. @return array<string, int> */
    private static function colors(string $content): array
    {
        $image = Files::image($content);
        if ($image === null) {
            return [];
        }
        [$width, $height] = [\imagesx($image), \imagesy($image)];
        $colors = [];
        $step = \max(1, (int)\ceil(\max($width, $height) / self::SIDE));
        for ($y = 0; $y < $height; $y += $step) {
            for ($x = 0; $x < $width; $x += $step) {
                $c = \imagecolorsforindex($image, (int)\imagecolorat($image, $x, $y));
                if ($c['alpha'] < 64) {
                    $color = \sprintf('#%02x%02x%02x', $c['red'], $c['green'], $c['blue']);
                    $colors[$color] = ($colors[$color] ?? 0) + 1;
                }
            }
        }

        return $colors;
    }
}
