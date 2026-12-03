<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Response;
use Throwable;

/** Technische statuspagina, alleen beschikbaar als env = local (/_status). */
final class StatusController
{
    public function show(): void
    {
        $data = [
            'ok' => true,
            'php' => PHP_VERSION,
            'env' => Config::get('env'),
            'languages' => Config::get('languages'),
            'database' => [],
        ];

        try {
            $pdo = Database::connection();
            $migrator = new Migrator($pdo, Database::driver(), base_path('database/migrations'));
            $data['database'] = [
                'driver' => Database::driver(),
                'connected' => true,
                'applied' => $migrator->applied(),
                'pending' => array_keys($migrator->pending()),
            ];
        } catch (Throwable $e) {
            $data['ok'] = false;
            $data['database'] = ['connected' => false, 'error' => $e->getMessage()];
        }

        Response::json($data, $data['ok'] ? 200 : 500);
    }
}
