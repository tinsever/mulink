<?php

// Fremder Server für SafeClientTest: `?warten=` Millisekunden, `?weiter=` Umleitungen, `?tropfen=` Stücke zu je 100 ms.
\usleep(1000 * (int)($_GET['warten'] ?? 0));
$n = (int)($_GET['weiter'] ?? 0);
if ($n > 0) {
    \header('Location: /?' . \http_build_query(['weiter' => $n - 1] + $_GET), true, 302);

    return;
}
for ($i = 0; $i < (int)($_GET['tropfen'] ?? 0); $i++) {
    echo '.';
    @\ob_flush();
    \flush();
    \usleep(100000);
}
echo 'fertig';
