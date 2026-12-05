<?php
declare(strict_types=1);

/**
 * Maakt een beheerder aan, vanuit de Terminal. Het wachtwoord wordt gevraagd en niet getoond.
 *
 *   php scripts/create-admin.php
 *
 * Zonder Terminal (bijvoorbeeld op STRATO zonder SSH): gebruik /beheer/installatie/, zie docs/CMS.md.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminUsers;
use App\Core\Database;
use App\Core\Migrator;

if (!stream_isatty(STDIN)) {
    fwrite(STDERR, "Dit script vraagt om een wachtwoord en moet in een Terminal worden gestart.\n");
    exit(1);
}

/** Stelt een vraag. Met $hidden wordt wat er getypt wordt niet getoond. */
function ask(string $label, bool $hidden = false): string
{
    $hidden = $hidden && function_exists('shell_exec');
    fwrite(STDOUT, $label);
    if ($hidden) {
        shell_exec('stty -echo');
    }
    try {
        $line = fgets(STDIN);
    } finally {
        if ($hidden) {
            shell_exec('stty echo');
            fwrite(STDOUT, "\n");
        }
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

try {
    $pdo = Database::connection();
    (new Migrator($pdo, Database::driver(), base_path('database/migrations')))->migrate();

    $existing = AdminUsers::count($pdo);
    if ($existing > 0) {
        echo "Er bestaan al {$existing} beheerder(s).\n";
        if (strtolower(trim(ask('Nog een beheerder aanmaken? Typ "ja" om door te gaan: '))) !== 'ja') {
            echo "Afgebroken. Er is niets aangemaakt.\n";
            exit(0);
        }
    }

    $username = strtolower(trim(ask('Gebruikersnaam: ')));
    $display = trim(ask('Weergavenaam (optioneel): '));
    $password = ask('Wachtwoord (minimaal 12 tekens): ', true);
    $repeat = ask('Herhaal het wachtwoord: ', true);

    $errors = AdminUsers::validate($username, $password, $repeat);
    if ($errors !== []) {
        fwrite(STDERR, "\nNiet aangemaakt:\n");
        foreach ($errors as $error) {
            fwrite(STDERR, ' - ' . $error . "\n");
        }
        exit(1);
    }

    AdminUsers::create($pdo, $username, $password, $display);
    echo "\nBeheerder '{$username}' is aangemaakt. Inloggen kan via /beheer/inloggen/.\n";
} catch (DomainException $e) {
    fwrite(STDERR, "\nNiet aangemaakt: " . $e->getMessage() . "\n");
    exit(1);
}
