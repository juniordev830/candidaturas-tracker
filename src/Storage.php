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
        $body = self::readCatalogBody($path, $forUpdate);
        return $body === null ? [] : self::decodeCatalog($body, $forUpdate);
    }

    private static function readCatalogBody(string $path, bool $forUpdate): ?string
    {
        self::checkCatalogPath($path, $forUpdate);
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Arquivo não pode ser lido.');
        }
        // Limit the actual read, not just a potentially stale filesize value.
        $body = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($body === false) {
            throw new RuntimeException('Erro de leitura.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('Arquivo excede 1 MB.');
        }
        return $body;
    }

    private static function decodeCatalog(string $body, bool $forUpdate): array
    {
        try {
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            // Keep JSON objects distinct from lists, including {} and {"0": ...}.
            $document = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            self::rejectDuplicateKeys($body);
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

    /**
     * Scan the already syntax-validated JSON for duplicate object members.
     * json_decode alone uses the last occurrence, which can silently lose data.
     * Each object has its own key set; escaped spellings are decoded first.
     */
    private static function rejectDuplicateKeys(string $body): void
    {
        $scopes = [];
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];
            if ($char === '{' || $char === '[') {
                $scopes[] = [];
            } elseif ($char === '}' || $char === ']') {
                array_pop($scopes);
            } elseif ($char === '"') {
                $start = $i++;
                while ($i < $length && $body[$i] !== '"') {
                    // Skip the escaped byte, including an escaped quote.
                    $i += $body[$i] === '\\' ? 2 : 1;
                }
                $next = $i + 1;
                while ($next < $length && str_contains(" \t\r\n", $body[$next])) {
                    $next++;
                }
                if ($next < $length && $body[$next] === ':') {
                    $scope = count($scopes) - 1;
                    $key = ':' . json_decode(substr($body, $start, $i - $start + 1), false, 64, JSON_THROW_ON_ERROR);
                    if (isset($scopes[$scope][$key])) {
                        throw new InvalidArgumentException('JSON inválido: chave repetida.');
                    }
                    $scopes[$scope][$key] = true;
                }
            }
        }
    }

    /** Validate an existing catalog snapshot without creating a lock or backup. */
    public static function verify(?string $filename = null, bool $strictSchema = false): void
    {
        $path = $filename ?? self::defaultPath();
        if ($strictSchema) {
            self::checkDestinationName($path);
        }
        $body = self::readCatalogBody($path, $strictSchema);
        if ($body === null) {
            throw new RuntimeException('Catálogo original indisponível.');
        }
        $records = self::decodeCatalog($body, $strictSchema);
        if ($strictSchema) {
            self::encodeCatalog($records);
        }
    }

    /** Run a local read-modify-write while holding the catalog's writer lock. */
    public static function update(callable $modify, ?string $filename = null): int
    {
        $path = $filename ?? self::defaultPath();
        self::checkDestinationName($path);
        self::ensureDirectory(dirname($path));
        self::checkCatalogPath($path, true);
        $lockPath = $path . '.lock';
        $lock = self::openLock($lockPath);
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Não foi possível travar o catálogo.');
            }
            self::checkOpenedLock($lock, $lockPath);
            // Keep the lock file in place so waiting writers share the same lock.
            $snapshot = self::readCatalogBody($path, true);
            $records = $snapshot === null ? [] : self::decodeCatalog($snapshot, true);
            return self::writeCatalog($modify($records), $path, true, $snapshot);
        } finally {
            fclose($lock);
        }
    }

    public static function save(array $records, ?string $filename = null): int
    {
        return self::writeCatalog($records, $filename ?? self::defaultPath());
    }

    /** Validate the same catalog transformation without creating a lock or writing. */
    public static function previewUpdate(callable $modify, ?string $filename = null): void
    {
        $path = $filename ?? self::defaultPath();
        self::checkDestinationName($path);
        $records = self::loadCatalog($path, true);
        self::encodeCatalog($modify($records));
    }

    /** @return array{string,int} */
    private static function encodeCatalog(array $records): array
    {
        $registry = Applications::validateRegistry($records);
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
        return [$body, count($registry)];
    }

    private static function writeCatalog(array $records, string $path, bool $guardSnapshot = false, ?string $snapshot = null): int
    {
        [$body, $count] = self::encodeCatalog($records);
        self::checkDestinationName($path);
        self::checkCatalogPath($path, true);
        $directory = dirname($path);
        self::ensureDirectory($directory);
        $temp = tempnam($directory, '.gx-app-');
        if ($temp === false) {
            throw new RuntimeException('Não foi possível criar arquivo temporário.');
        }
        try {
            if (realpath(dirname($temp)) !== realpath($directory) || !@chmod($temp, 0600)) {
                throw new RuntimeException('Falha ao preparar documento privado.');
            }
            $written = file_put_contents($temp, $body, LOCK_EX);
            if ($written !== strlen($body)) {
                throw new RuntimeException('Falha ao gravar documento.');
            }
            self::checkCatalogPath($path, true);
            // Detect non-cooperating writers before publication. This is not an
            // atomic compare-and-swap; the directory must remain trusted.
            if ($guardSnapshot && self::readCatalogBody($path, true) !== $snapshot) {
                throw new RuntimeException('Catálogo alterado externamente; nenhuma alteração gravada.');
            }
            if (!rename($temp, $path)) {
                throw new RuntimeException('Falha ao substituir documento.');
            }
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
        return $count;
    }

    /** Copy one validated, immutable snapshot without overwriting any destination. */
    public static function backup(string $destination, ?string $filename = null): void
    {
        self::checkDestinationName($destination);
        $path = $filename ?? self::defaultPath();
        self::checkCatalogPath($path);
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Catálogo original indisponível.');
        }
        $lockPath = $path . '.lock';
        $lock = self::openLock($lockPath);
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new RuntimeException('Catálogo original indisponível.');
            }
            self::checkOpenedLock($lock, $lockPath);
            self::checkCatalogPath($path);
            if (!is_file($path)) {
                throw new RuntimeException('Catálogo original indisponível.');
            }
            $body = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if ($body === false || strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('Catálogo original inválido ou acima de 1 MB.');
            }
            // Validate the same exact snapshot while the common writer lock is held.
            self::decodeCatalog($body, false);
        } finally {
            fclose($lock);
        }
        $directory = dirname($destination);
        if (!is_dir($directory) || file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Destino precisa ser um novo arquivo em diretório existente.');
        }
        $temp = @tempnam($directory, '.gx-backup-');
        if ($temp === false) {
            throw new RuntimeException('Não foi possível preparar a cópia.');
        }
        try {
            // tempnam may fall back to the system temp directory; require the same filesystem.
            if (realpath(dirname($temp)) !== realpath($directory) || !@chmod($temp, 0600)) {
                throw new RuntimeException('Falha ao preparar cópia.');
            }
            $stream = @fopen($temp, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Falha ao abrir cópia.');
            }
            try {
                if (@fwrite($stream, $body) !== strlen($body) || !@fflush($stream) || !@fsync($stream)) {
                    throw new RuntimeException('Falha ao gravar cópia.');
                }
            } finally {
                fclose($stream);
            }
            // Hard-link publication is exclusive even if the destination appears concurrently.
            if (!@link($temp, $destination)) {
                throw new RuntimeException('Não foi possível publicar a cópia sem sobrescrever.');
            }
        } finally {
            @unlink($temp);
        }
    }

    // A trusted private parent directory is required; these checks reject
    // accidental indirection and don't claim protection against directory races.
    private static function checkCatalogPath(string $path, bool $forUpdate = false): void
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if ($info === false) {
            return;
        }
        if (($info['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('Catálogo deve ser arquivo regular, sem link simbólico.');
        }
        // A path-based writer lock cannot coordinate aliases of the same inode.
        // Replacing one name would leave stale private data under another.
        if ($forUpdate && $info['nlink'] !== 1) {
            throw new RuntimeException('Catálogo com links físicos não pode ser gravado.');
        }
    }

    private static function checkDestinationName(string $path): void
    {
        // A writer or a backup must not create a catalog where another
        // process expects an empty, persistent lock file.
        $name = basename(rtrim($path, DIRECTORY_SEPARATOR));
        if (str_ends_with(strtolower($name), '.lock')) {
            throw new RuntimeException('Nome reservado à trava do catálogo.');
        }
    }

    private static function checkOpenedLock($lock, string $path): void
    {
        clearstatcache(true, $path);
        $current = @lstat($path);
        $opened = fstat($lock);
        if ($current === false || $opened === false ||
            ($current['mode'] & 0170000) !== 0100000 || $current['nlink'] !== 1 ||
            ($opened['mode'] & 0170000) !== 0100000 || $opened['nlink'] !== 1 ||
            $opened['size'] !== 0 || $current['size'] !== 0 ||
            $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
            throw new RuntimeException('Trava do catálogo inválida ou não vazia.');
        }
    }

    private static function openLock(string $path)
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before !== false && (($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1 || $before['size'] !== 0)) {
            throw new RuntimeException('Trava do catálogo inválida.');
        }
        $mask = umask(0077);
        try {
            $lock = @fopen($path, 'c');
        } finally {
            umask($mask);
        }
        if ($lock === false) {
            throw new RuntimeException('Não foi possível abrir a trava do catálogo.');
        }
        try {
            self::checkOpenedLock($lock, $path);
            if (!@chmod($path, 0600)) {
                throw new RuntimeException('Trava do catálogo inválida ou não privada.');
            }
            return $lock;
        } catch (\Throwable $error) {
            fclose($lock);
            throw $error;
        }
    }

    private static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) &&
            !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Falha ao criar diretório.');
        }
    }
}
