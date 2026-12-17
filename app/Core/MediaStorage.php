<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use RuntimeException;

final class MediaStorage
{
    /** @var array<string, true> */
    private array $created = [];

    /** @var array<string, true> */
    private array $temporary = [];

    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/');
        if ($this->directory === '') {
            $this->directory = '/';
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public static function isValidName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/', $name) === 1
            && !str_contains($name, '..');
    }

    public function prepare(): void
    {
        if (
            !is_dir($this->directory)
            && !@mkdir($this->directory, 0755, true)
            && !is_dir($this->directory)
        ) {
            throw new RuntimeException("Mediamap kan niet worden aangemaakt: {$this->directory}");
        }

        if (!is_writable($this->directory)) {
            throw new RuntimeException("Mediamap is niet beschrijfbaar: {$this->directory}");
        }
    }

    public function path(string $name): string
    {
        if (!self::isValidName($name)) {
            throw new InvalidArgumentException(
                'Ongeldige bestandsnaam voor de mediamap: ' . $name
            );
        }

        return $this->directory . '/' . $name;
    }

    public function exists(string $name): bool
    {
        $path = $this->path($name);
        return file_exists($path) || is_link($path);
    }

    /**
     * Reserveert atomair een uniek tijdelijk bestand.
     */
    public function newTempPath(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $path = $this->directory . '/.tmp-' . bin2hex(random_bytes(16));
            $handle = @fopen($path, 'x+b');

            if ($handle === false) {
                continue;
            }

            fclose($handle);
            $this->temporary[$path] = true;

            return $path;
        }

        throw new RuntimeException(
            'Er kan geen uniek tijdelijk bestand worden aangemaakt.'
        );
    }

    /**
     * Controleert of een tijdelijk pad door deze instantie is gereserveerd.
     */
    public function isTempPath(string $path): bool
    {
        return isset($this->temporary[$path])
            && dirname($path) === $this->directory;
    }

    /**
     * Plaatst een tijdelijk bestand zonder een bestaand doel te overschrijven.
     */
    public function store(string $tempPath, string $name): void
    {
        $target = $this->path($name);

        if (!$this->isTempPath($tempPath)) {
            throw new RuntimeException(
                'Het tijdelijke bestand is niet door deze opslagoperatie gereserveerd.'
            );
        }

        if (
            !is_file($tempPath)
            || is_link($tempPath)
            || filesize($tempPath) === 0
        ) {
            $this->discardTemp($tempPath);
            throw new RuntimeException(
                "Het tijdelijke bestand voor {$name} is leeg of ontbreekt."
            );
        }

        if ($this->exists($name)) {
            $this->discardTemp($tempPath);
            throw new RuntimeException(
                "Bestand bestaat al en wordt niet overschreven: {$name}"
            );
        }

        // link() is atomair en weigert een bestaand doel.
        // Geen rename()-fallback: die kan een bestaand bestand overschrijven.
        // Waar de hosting geen hardlinks toestaat, maakt fopen('x') het doel: ook dat weigert een bestaand bestand.
        if (!@link($tempPath, $target) && !$this->copyExclusive($tempPath, $target)) {
            $this->discardTemp($tempPath);

            if ($this->exists($name)) {
                throw new RuntimeException(
                    "Bestand bestaat al en wordt niet overschreven: {$name}"
                );
            }

            throw new RuntimeException(
                "Bestand kan niet veilig worden opgeslagen: {$name}. "
                . 'Controleer hardlink-ondersteuning en maprechten.'
            );
        }

        $this->created[$name] = true;

        @unlink($tempPath);
        unset($this->temporary[$tempPath]);
    }

    private function copyExclusive(string $source, string $target): bool
    {
        $out = @fopen($target, 'xb');
        if ($out === false) {
            return false;
        }
        $data = (string)file_get_contents($source);
        $ok = @fwrite($out, $data) === strlen($data);
        $ok = fclose($out) && $ok;
        if (!$ok) {
            // Alleen het zojuist door deze aanroep aangemaakte bestand.
            @unlink($target);
        }
        return $ok;
    }

    /**
     * Verwijdert uitsluitend een tijdelijk bestand van deze instantie.
     */
    public function discardTemp(string $tempPath): void
    {
        if (!$this->isTempPath($tempPath)) {
            return;
        }

        unset($this->temporary[$tempPath]);

        if (
            is_file($tempPath)
            && !is_link($tempPath)
        ) {
            @unlink($tempPath);
        }
    }

    public function discard(string $name): bool
    {
        if (!isset($this->created[$name])) {
            return false;
        }

        unset($this->created[$name]);

        $path = $this->path($name);

        if (is_file($path) && !is_link($path)) {
            return @unlink($path);
        }

        return false;
    }

    public function keep(string $name): void
    {
        unset($this->created[$name]);
    }
}
