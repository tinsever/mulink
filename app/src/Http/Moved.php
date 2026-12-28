<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Http\Response;
use MuLink\Standalone\App;
use MuLink\Support\UserError;

/**
 * Die Anwendung wird unter einer anderen Adresse aufgerufen als eingerichtet, etwa nach einem Umzug der Domain.
 */
final class Moved
{
    public function __construct(private readonly App $app, private readonly Input $input)
    {
    }

    public function handle(string $target): void
    {
        $gate = new OperatorGate($this->app);
        $new = $this->input->url();
        $error = '';
        if ($gate->isSubmitted('adresse')) {
            try {
                $account = $gate->verify();
                if (!$this->input->https && !Input::isLocalHost($this->input->host)) {
                    throw new UserError('Rufe die Seite über https:// auf. Ohne HTTPS können sich andere Staaten nicht verbinden.');
                }
                self::change($this->app, $new, $account->id);
                Response::redirect($new . '/', 303)->send();

                return;
            } catch (UserError $e) {
                $error = $e->getMessage() . ' ';
            }
        }
        $e = static fn (string $t): string => \htmlspecialchars($t, \ENT_QUOTES);
        Plain::send(
            'Diese Anwendung hat eine andere Adresse',
            $error . 'Eingerichtet ist sie unter ' . $this->app->config->url() . '.',
            $error === '' ? 200 : 422,
            [],
            '<p><a class="mu-button mu-primary" href="' . $e($target) . '">Dorthin wechseln</a></p>'
            . \str_replace('<summary>Für Betreiber</summary><div class="mu-details-body">', '<summary>Für Betreiber: Adresse ändern</summary><div class="mu-details-body"><p>Bist du umgezogen? Dann übernimm hier ' . $e($new) . '. Verbundene Staaten erfahren die neue Adresse automatisch.</p>', $gate->form('adresse', 'Neue Adresse übernehmen'))
        );
    }

    /** Übernimmt eine neue Adresse und gibt sie allen Partnern bekannt. */
    public static function change(App $app, string $url, string $accountId): void
    {
        $old = $app->config->url();
        $app->config->save(['url' => $url]);
        // Mit neuer Konfiguration von vorn, damit alle Dienste die neue Adresse verwenden.
        $fresh = new App($app->paths);
        $node = $fresh->node();
        $node->audit()->add('', $accountId, 'Adresse geändert', ['from' => $old, 'to' => $url]);
        foreach ($node->states()->all() as $state) {
            $node->states()->publish($state->id);
            $node->peers()->announceProfile($node->states()->get($state->id));
        }
        $fresh->wellKnown()->install();
        $node->runDeferred();
    }
}
