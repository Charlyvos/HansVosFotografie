<?php
declare(strict_types=1);

/**
 * Controleert of de server opgemaakte tekst (rich text) veilig kan verwerken: PHP-extensie dom (DOMDocument),
 * libxml, mbstring en een kleine opschoontest. Alleen lezen, geen gevoelige gegevens.
 *
 *   php scripts/check-rich-text.php
 *
 * Zonder SSH (STRATO): log in op het beheer en open /beheer/diagnose/. Zie docs/RICH_TEXT.md.
 * Dit bestand is bewust alleen via de opdrachtregel te gebruiken en staat buiten de publieke map.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
echo "Controle opgemaakte tekst\n\n";
foreach (\App\Core\Rich::diagnose() as $check) {
    echo $check['ok'] ? '  ok      ' : '  PROBLEEM ', $check['name'], ' - ', $check['detail'], "\n";
    $failed += $check['ok'] ? 0 : 1;
}
echo $failed === 0
    ? "\nAlles in orde: opgemaakte tekst kan op deze server worden gebruikt.\n"
    : "\n{$failed} probleem/problemen. Opgemaakte tekst wordt veilig geweigerd; gewone tekst blijft werken. Zet de PHP-extensie dom (php-xml) aan.\n";
exit($failed === 0 ? 0 : 1);
