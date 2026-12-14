<?php
declare(strict_types=1);

namespace GX\Applications;

require_once __DIR__ . '/Applications.php';

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

final class Storage
{
    private const VERSION = 1;
    private const MAX_BYTES = 1_000_000;

    public static function defaultPath(): string
    {
        $custom = getenv('GX_APPLICATIONS_FILE');
        if (is_string($custom) && $custom !== '') {
            return $custom;
        }
        $home = getenv('HOME') ?: sys_get_temp_dir();
        return rtrim($home, DIRECTORY_SEPARATOR) .
            DIRECTORY_SEPARATOR . '.gx-candidaturas' .
            DIRECTORY_SEPARATOR . 'candidaturas.json';
    }

    public static function load(?string $filename = null): array
    {
        return self::loadCatalog($filename ?? self::defaultPath());
    }

    private static function loadCatalog(string $path, bool $forUpdate = false): array
    {
        if (!file_exists($path)) {
            return [];
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Arquivo não pode ser lido.');
        }
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new RuntimeException('Arquivo excede 1 MB.');
        }
        $body = file_get_contents($path);
        if ($body === false) {
            throw new RuntimeException('Erro de leitura.');
        }
        try {
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            // Keep JSON objects distinct from lists, including {} and {"0": ...}.
            $document = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('JSON inválido.', 0, $error);
        }
        if (!$document instanceof stdClass ||
            ($document->version ?? null) !== self::VERSION ||
            !is_array($document->applications ?? null)) {
            throw new InvalidArgumentException('Formato ou versão do catálogo inválida.');
        }
        if ($forUpdate && array_diff(array_keys(get_object_vars($document)), ['version', 'applications']) !== []) {
            throw new InvalidArgumentException('Catálogo contém campos desconhecidos; nenhuma alteração gravada.');
        }
        $records = [];
        foreach ($document->applications as $record) {
            if (!$record instanceof stdClass) {
                throw new InvalidArgumentException('Registro inválido.');
            }
            if (!is_array($record->historico ?? null)) {
                throw new InvalidArgumentException('Histórico inválido.');
            }
            $events = [];
            foreach ($record->historico as $event) {
                if (!$event instanceof stdClass) {
                    throw new InvalidArgumentException('Evento do histórico inválido.');
                }
                $events[] = (array) $event;
            }
            $records[] = [...(array) $record, 'historico' => $events];
        }
        return Applications::validateRegistry($records);
    }

    /** Run a local read-modify-write while holding the catalog's writer lock. */
    public static function update(callable $modify, ?string $filename = null): int
    {
        $path = $filename ?? self::defaultPath();
        self::ensureDirectory(dirname($path));
        $lock = fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Não foi possível abrir a trava do catálogo.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Não foi possível travar o catálogo.');
            }
            // Keep the lock file in place so waiting writers share the same lock.
            return self::save($modify(self::loadCatalog($path, forUpdate: true)), $path);
        } finally {
            fclose($lock);
        }
    }

    public static function save(array $records, ?string $filename = null): int
    {
        $registry = Applications::validateRegistry($records);
        $path = $filename ?? self::defaultPath();
        $payload = [
            'version' => self::VERSION,
            'applications' => $registry,
        ];
        $body = json_encode(
            $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Catálogo excede 1 MB.');
        }
        $directory = dirname($path);
        self::ensureDirectory($directory);
        $temp = tempnam($directory, '.gx-app-');
        if ($temp === false) {
            throw new RuntimeException('Não foi possível criar arquivo temporário.');
        }
        try {
            chmod($temp, 0600);
            $written = file_put_contents($temp, $body, LOCK_EX);
            if ($written !== strlen($body)) {
                throw new RuntimeException('Falha ao gravar documento.');
            }
            if (!rename($temp, $path)) {
                throw new RuntimeException('Falha ao substituir documento.');
            }
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
        return count($registry);
    }

    private static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) &&
            !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Falha ao criar diretório.');
        }
    }
}
