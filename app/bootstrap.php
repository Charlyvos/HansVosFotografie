<?php
declare(strict_types=1);

/**
 * Start van de applicatie: autoloader, configuratie, foutafhandeling.
 * Wordt geladen door public/index.php en door de scripts.
 */

defined('ROOT_PATH') || define('ROOT_PATH', dirname(__DIR__));

require ROOT_PATH . '/app/helpers.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = ROOT_PATH . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

\App\Core\Config::load(ROOT_PATH . '/config');
date_default_timezone_set((string)\App\Core\Config::get('timezone', 'Europe/Amsterdam'));

$logDir = ROOT_PATH . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $logDir . '/php-error.log');

$isLocal = \App\Core\Config::get('env') === 'local';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
        error_log("Deprecated: {$message} in {$file}:{$line}");
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $e) use ($isLocal): void {
    error_log((string)$e);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Fout: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $isLocal ? (string)$e : "Er is een fout opgetreden.\n";
});
