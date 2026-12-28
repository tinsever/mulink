<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Entity;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Spec 07 §7: Eine Figur zieht um. Der Umzug gilt nur, wenn beide Staaten ihn bestätigen. */
final class FigureMoveTest extends TestCase
{
    public function testAFigureMovesOnlyIfBothHomesAgree(): void
    {
        $w = new World();
        [$a, $b, $c] = [$w->node('navaria.example'), $w->node('sorben.example'), $w->node('delmara.example')];
        [$na, $sb, $dc] = [$w->state('', 'Navaria', $a), $w->state('', 'Sorben', $b), $w->state('', 'Delmara', $c)];
        $w->connect($a, $na, $b, $sb);
        $w->connect($a, $na, $c, $dc);
        $w->connect($b, $sb, $c, $dc);
        $clara = World::figure($a, $na, 'Clara Degen', 'konto-tim');
        $office = World::office($a, $na, 'Amt', 'Leitung', $clara, ['*']);
        $new = World::figure($b, $sb, 'Clara Degen', 'konto-t');
        $false = World::figure($b, $sb, 'Falsche Clara', 'konto-x');
        World::figure($c, $dc, 'Lena', 'konto-lena');
        $w->run();
        $old = new Browser($a, $na, new TestSession('konto-tim'));
        $young = new Browser($b, $sb, new TestSession('konto-t'));
        $thief = new Browser($b, $sb, new TestSession('konto-x'));
        $lena = new Browser($c, $dc, new TestSession('konto-lena'));
        $sees = function (Entity $entity) use ($lena, $c, $w): string {
            $w->clock->advance(700);
            $c->entities()->refresh($c->entities()->resolve($entity->address));

            return $lena->get('adressbuch/' . $entity->id);
        };

        // Jeder kann behaupten, von Clara abzustammen. Anzeigen darf das niemand.
        $thief->get('figuren/' . $false->id);
        $thief->submit('Herkunft speichern', ['from' => $clara->address]);
        self::assertStringNotContainsString('clara.degen', $sees($false));

        // Ohne Bestätigung der neuen Heimat geht es nicht.
        $old->get('figuren/' . $clara->id);
        $old->submit('Umzug abschließen', ['to' => $new->address]);
        self::assertSame(422, $old->page->status);
        self::assertStringContainsString('verweist noch nicht auf', $old->html);

        $young->get('figuren/' . $new->id);
        $young->submit('Herkunft speichern', ['from' => $clara->address]);
        self::assertStringNotContainsString('Früher', $sees($new), 'Navaria hat noch nicht bestätigt.');
        $old->submit('Umzug abschließen', ['to' => $new->address]);
        self::assertStringContainsString('ist abgeschlossen', $old->html);

        self::assertStringContainsString('heißt jetzt clara.degen@sorben.example', $sees($clara));
        self::assertStringContainsString('Früher clara.degen@navaria.example', $sees($new));
        self::assertStringNotContainsString('clara.degen', $sees($false));

        // Die alte Figur handelt nicht mehr, und Rechte ziehen nicht mit.
        self::assertFalse($a->authority()->may(\MuLink\Identity\Actor::figure($a->entities()->local($clara->id)), $office->id, 'mail.send'));
        self::assertSame([], $b->authority()->officesOf($new->id));
        $lena->get('post/neu');
        $lena->submit('Absenden', ['to' => $clara->address, 'subject' => 'Hallo', 'text' => 'Bist du noch da?']);
        $w->run();
        self::assertSame([], $a->mailbox()->list([$clara->id], 'inbox'));

        // Nimmt die neue Heimat ihre Angabe zurück, ist der Umzug wieder nur eine Behauptung.
        $young->get('figuren/' . $new->id);
        $young->submit('Herkunft speichern', ['from' => '']);
        $sees($new);
        self::assertStringNotContainsString('heißt jetzt', $sees($clara));
        self::assertSame([], $w->errors);
    }
}
