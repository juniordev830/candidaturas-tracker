<?php
declare(strict_types=1);

namespace GX\Applications;

use DateTimeImmutable;
use InvalidArgumentException;

final class Applications
{
    public const TRANSITIONS = [
        'enviada' => ['triagem', 'rejeitada', 'retirada'],
        'triagem' => ['entrevista', 'rejeitada', 'retirada'],
        'entrevista' => ['proposta', 'rejeitada', 'retirada'],
        'proposta' => ['contratada', 'retirada'],
        'contratada' => [],
        'rejeitada' => [],
        'retirada' => [],
    ];

    public const MAX_RECORDS = 5000;
    public const MAX_AMOUNT_CENTS = 100_000_000_000;

    public static function day(string $value): string
    {
        // Reject malformed bytes before DateTime can throw a ValueError (e.g. NUL).
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Data inválida: use AAAA-MM-DD.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Data inválida: use AAAA-MM-DD.');
        }
        return $value;
    }

    private static function text(mixed $value, string $field, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit * 4) {
            throw new InvalidArgumentException("Campo $field inválido.");
        }
        // Inspect raw input before trim can discard leading or trailing controls.
        // Keep ordinary RTL letters, combining accents and joined emoji while
        // refusing blank labels and controls that split or reorder display fields.
        $clean = trim($value);
        if ($clean === '' || preg_match('//u', $value) !== 1 ||
            mbLength($clean) > $limit ||
            preg_match('/[\x00-\x1F\x7F-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]/u', $value) ||
            preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $clean) !== 1) {
            throw new InvalidArgumentException("Campo $field vazio, sem conteúdo visível, grande demais ou com controle.");
        }
        return $clean;
    }

    /** An opaque label, never a file path, URL or document content. */
    public static function resumeVersion(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Versão do currículo inválida: use 1–48 letras ASCII, números, hífen ou sublinhado, começando com letra ou número.');
        }
        return $value;
    }

    public static function create(
        string $id,
        string $company,
        string $role,
        string $submittedOn,
        string $source = 'outro',
        ?int $salaryCents = null,
        string $notes = '',
        ?string $resumeVersion = null
    ): array {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,50}$/D', $id)) {
            throw new InvalidArgumentException('ID inválido.');
        }
        self::day($submittedOn);
        if ($salaryCents !== null &&
            ($salaryCents < 0 || $salaryCents > self::MAX_AMOUNT_CENTS)) {
            throw new InvalidArgumentException('Salário esperado em centavos inválido.');
        }
        if (strlen($notes) > 1000 || preg_match('//u', $notes) !== 1 ||
            preg_match('/[\x00-\x08\x0B-\x1F\x7F-\x{009F}]/u', $notes)) {
            throw new InvalidArgumentException('Observações inválidas.');
        }
        $record = [
            'id' => $id,
            'empresa' => self::text($company, 'empresa', 120),
            'cargo' => self::text($role, 'cargo', 120),
            'origem' => self::text($source, 'origem', 60),
            'etapa' => 'enviada',
            'data_envio' => $submittedOn,
            'salario_centavos' => $salaryCents,
            'notas' => $notes,
            'historico' => [],
        ];
        if ($resumeVersion !== null) {
            $record['versao_curriculo'] = self::resumeVersion($resumeVersion);
        }
        return $record;
    }

    public static function validate(array $record): array
    {
        $required = [
            'id', 'empresa', 'cargo', 'origem', 'etapa',
            'data_envio', 'salario_centavos', 'notas', 'historico',
        ];
        if (array_key_exists('versao_curriculo', $record)) {
            $required[] = 'versao_curriculo';
        }
        sort($required);
        $actual = array_keys($record);
        sort($actual);
        if ($actual !== $required) {
            throw new InvalidArgumentException('Registro contém campos ausentes ou desconhecidos.');
        }
        $clean = self::create(
            $record['id'],
            $record['empresa'],
            $record['cargo'],
            $record['data_envio'],
            $record['origem'],
            $record['salario_centavos'],
            $record['notas'],
            array_key_exists('versao_curriculo', $record) ? self::resumeVersion($record['versao_curriculo']) : null
        );
        if (!is_string($record['etapa']) || !array_key_exists($record['etapa'], self::TRANSITIONS)) {
            throw new InvalidArgumentException('Etapa inválida.');
        }
        if (!is_array($record['historico']) || count($record['historico']) > 100) {
            throw new InvalidArgumentException('Histórico inválido.');
        }
        $previous = 'enviada';
        $previousDay = $record['data_envio'];
        foreach ($record['historico'] as $event) {
            if (!is_array($event)) {
                throw new InvalidArgumentException('Evento do histórico inválido.');
            }
            $eventFields = array_keys($event);
            sort($eventFields, SORT_STRING);
            if ($eventFields !== ['data', 'de', 'para']) {
                throw new InvalidArgumentException('Evento do histórico inválido.');
            }
            if ($event['de'] !== $previous ||
                !in_array($event['para'], self::TRANSITIONS[$previous], true)) {
                throw new InvalidArgumentException('Sequência de etapas inválida.');
            }
            $day = self::day($event['data']);
            if ($day < $previousDay) {
                throw new InvalidArgumentException('Histórico fora de ordem.');
            }
            $previous = $event['para'];
            $previousDay = $day;
        }
        if ($previous !== $record['etapa']) {
            throw new InvalidArgumentException('Etapa final não corresponde ao histórico.');
        }
        $clean['etapa'] = $record['etapa'];
        $clean['historico'] = array_values($record['historico']);
        return $clean;
    }

    /** @param list<array<string,mixed>> $items */
    public static function validateRegistry(array $items): array
    {
        if (!array_is_list($items)) {
            throw new InvalidArgumentException('Registro deve ser uma lista de candidaturas.');
        }
        if (count($items) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('Limite de 5000 candidaturas excedido.');
        }
        $ids = [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Registro inválido.');
            }
            $clean = self::validate($item);
            if (isset($ids[$clean['id']])) {
                throw new InvalidArgumentException('ID duplicado.');
            }
            $ids[$clean['id']] = true;
            $out[] = $clean;
        }
        return $out;
    }

    public static function add(array $items, array $record): array
    {
        $registry = self::validateRegistry($items);
        if (count($registry) >= self::MAX_RECORDS) {
            throw new InvalidArgumentException('Limite de candidaturas atingido.');
        }
        return self::validateRegistry([...$registry, $record]);
    }

    public static function advance(
        array $record, string $next, string $day
    ): array {
        $record = self::validate($record);
        if (!in_array($next, self::TRANSITIONS[$record['etapa']], true)) {
            throw new InvalidArgumentException('Transição de etapa inválida.');
        }
        self::day($day);
        $history = $record['historico'];
        $last = $history === []
            ? $record['data_envio']
            : $history[count($history) - 1]['data'];
        if ($day < $last) {
            throw new InvalidArgumentException('Evento anterior ao último registro.');
        }
        if (count($history) >= 100) {
            throw new InvalidArgumentException('Limite de histórico atingido.');
        }
        $history[] = ['de' => $record['etapa'], 'para' => $next, 'data' => $day];
        $record['etapa'] = $next;
        $record['historico'] = $history;
        return $record;
    }

    public static function advanceById(
        array $items, string $id, string $next, string $day
    ): array {
        $registry = self::validateRegistry($items);
        $changed = false;
        foreach ($registry as &$record) {
            if ($record['id'] === $id) {
                $record = self::advance($record, $next, $day);
                $changed = true;
                break;
            }
        }
        unset($record);
        if (!$changed) {
            throw new InvalidArgumentException('Candidatura não encontrada.');
        }
        return $registry;
    }

    /** Associate a label with a submission, or clear only that optional field. */
    public static function setResumeVersion(array $items, string $id, ?string $version): array
    {
        $registry = self::validateRegistry($items);
        if ($version !== null) {
            self::resumeVersion($version);
        }
        foreach ($registry as $index => $record) {
            if ($record['id'] !== $id) {
                continue;
            }
            if ($version === null) {
                unset($registry[$index]['versao_curriculo']);
            } else {
                $registry[$index]['versao_curriculo'] = $version;
            }
            return $registry;
        }
        throw new InvalidArgumentException('Candidatura não encontrada.');
    }

    public static function remove(array $items, string $id): array
    {
        $registry = self::validateRegistry($items);
        $filtered = array_values(array_filter(
            $registry, static fn (array $item): bool => $item['id'] !== $id
        ));
        if (count($registry) === count($filtered)) {
            throw new InvalidArgumentException('Candidatura não encontrada.');
        }
        return $filtered;
    }

    /**
     * Make Portuguese searches case-insensitive without extra PHP extensions.
     * Accent marks are preserved: "ação" and "acao" remain different terms.
     */
    private static function lowerForSearch(string $value): string
    {
        return strtolower(strtr($value, [
            'À' => 'à', 'Á' => 'á', 'Â' => 'â', 'Ã' => 'ã', 'Ä' => 'ä',
            'Ç' => 'ç', 'È' => 'è', 'É' => 'é', 'Ê' => 'ê', 'Ë' => 'ë',
            'Ì' => 'ì', 'Í' => 'í', 'Î' => 'î', 'Ï' => 'ï',
            'Ò' => 'ò', 'Ó' => 'ó', 'Ô' => 'ô', 'Õ' => 'õ', 'Ö' => 'ö',
            'Ù' => 'ù', 'Ú' => 'ú', 'Û' => 'û', 'Ü' => 'ü',
        ]));
    }

    public static function filter(
        array $items, string $status = 'all', string $query = ''
    ): array {
        if ($status !== 'all' && !array_key_exists($status, self::TRANSITIONS)) {
            throw new InvalidArgumentException('Filtro de etapa inválido.');
        }
        if (strlen($query) > 120) {
            throw new InvalidArgumentException('Consulta muito extensa.');
        }
        // Validate before normalization: a control-only search must not turn
        // into an unfiltered report containing every application.
        if (preg_match('//u', $query) !== 1 ||
            preg_match('/[\x00-\x1F\x7F-\x{009F}\x{2028}\x{2029}]/u', $query)) {
            throw new InvalidArgumentException('Consulta contém caracteres inválidos.');
        }
        $search = self::lowerForSearch(trim($query));
        $filtered = array_filter(
            self::validateRegistry($items),
            static function (array $item) use ($status, $search): bool {
                $match = $status === 'all' || $item['etapa'] === $status;
                $needle = self::lowerForSearch(
                    $item['empresa'] . ' ' . $item['cargo'] . ' ' . $item['id']
                );
                return $match && ($search === '' || str_contains($needle, $search));
            }
        );
        usort($filtered, static fn (array $a, array $b): int =>
            strcmp($b['data_envio'], $a['data_envio']) ?: strcmp($a['id'], $b['id']));
        return array_values($filtered);
    }

    public static function overdue(
        array $items, string $today, int $afterDays = 14
    ): array {
        self::day($today);
        if ($afterDays < 1 || $afterDays > 365) {
            throw new InvalidArgumentException('Janela precisa estar entre 1 e 365 dias.');
        }
        $closed = ['contratada', 'rejeitada', 'retirada'];
        $result = [];
        foreach (self::validateRegistry($items) as $record) {
            if (in_array($record['etapa'], $closed, true)) {
                continue;
            }
            $history = $record['historico'];
            $lastDay = $history === [] ? $record['data_envio']
                : $history[count($history) - 1]['data'];
            $days = (new DateTimeImmutable($lastDay))
                ->diff(new DateTimeImmutable($today))->days;
            if ($today >= $lastDay && $days >= $afterDays) {
                $result[] = $record;
            }
        }
        usort($result, static function (array $a, array $b): int {
            $aHistory = $a['historico'];
            $bHistory = $b['historico'];
            $aLast = $aHistory === [] ? $a['data_envio'] : $aHistory[count($aHistory) - 1]['data'];
            $bLast = $bHistory === [] ? $b['data_envio'] : $bHistory[count($bHistory) - 1]['data'];
            return strcmp($aLast, $bLast) ?: strcmp($a['id'], $b['id']);
        });
        return $result;
    }

    /**
     * Aggregate the overdue selection without exposing record details.
     * Empty counts remain a JSON object, consistent with the HTTP contract.
     */
    public static function overdueSummary(array $items, string $today, int $afterDays = 14): array
    {
        $overdue = self::overdue($items, $today, $afterDays);
        $counts = [];
        foreach ($overdue as $item) {
            $stage = $item['etapa'];
            $counts[$stage] = ($counts[$stage] ?? 0) + 1;
        }
        ksort($counts);
        return ['date' => $today, 'total' => count($overdue), 'por_etapa' => (object) $counts];
    }

    /**
     * Rank active applications that need a manual follow-up.
     *
     * Each result deliberately exposes only the details needed for a local
     * reminder list. It does not contact companies or change application data.
     *
     * @return list<array{id:string,empresa:string,cargo:string,etapa:string,ultima_atualizacao:string,dias_sem_atualizacao:int}>
     */
    public static function followUps(
        array $items, string $today, int $afterDays = 14, int $limit = 20
    ): array {
        self::day($today);
        if ($afterDays < 1 || $afterDays > 365) {
            throw new InvalidArgumentException('Janela precisa estar entre 1 e 365 dias.');
        }
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Limite precisa estar entre 1 e 100.');
        }

        $closed = ['contratada', 'rejeitada', 'retirada'];
        $todayDate = new DateTimeImmutable($today);
        $result = [];
        foreach (self::validateRegistry($items) as $record) {
            if (in_array($record['etapa'], $closed, true)) {
                continue;
            }
            $history = $record['historico'];
            $lastDay = $history === [] ? $record['data_envio']
                : $history[count($history) - 1]['data'];
            if ($today < $lastDay) {
                continue;
            }
            $days = (new DateTimeImmutable($lastDay))->diff($todayDate)->days;
            if ($days < $afterDays) {
                continue;
            }
            $result[] = [
                'id' => $record['id'],
                'empresa' => $record['empresa'],
                'cargo' => $record['cargo'],
                'etapa' => $record['etapa'],
                'ultima_atualizacao' => $lastDay,
                'dias_sem_atualizacao' => $days,
            ];
        }
        usort($result, static fn (array $a, array $b): int =>
            ($b['dias_sem_atualizacao'] <=> $a['dias_sem_atualizacao']) ?:
            strcmp($a['ultima_atualizacao'], $b['ultima_atualizacao']) ?:
            strcmp($a['id'], $b['id']));
        return array_slice($result, 0, $limit);
    }

    /** Aggregate applications submitted within inclusive dates, using their current stages. */
    public static function summaryPeriod(array $items, string $start, string $end): array
    {
        self::day($start);
        self::day($end);
        if ($start > $end) {
            throw new InvalidArgumentException('Data inicial posterior à data final.');
        }
        $selected = array_values(array_filter(self::validateRegistry($items),
            static fn(array $item): bool => $item['data_envio'] >= $start && $item['data_envio'] <= $end));
        return self::summary($selected);
    }

    /** Aggregate the recorded stages on a given civil day, inclusive of same-day events. */
    public static function summaryAsOf(array $items, string $date): array
    {
        self::day($date);
        $counts = array_fill_keys(array_keys(self::TRANSITIONS), 0);
        foreach (self::validateRegistry($items) as $record) {
            if ($record['data_envio'] > $date) {
                continue;
            }
            $stage = 'enviada';
            foreach ($record['historico'] as $event) {
                if ($event['data'] > $date) {
                    break;
                }
                $stage = $event['para'];
            }
            $counts[$stage]++;
        }
        return self::summaryCounts($counts);
    }

    public static function summary(array $items): array
    {
        $registry = self::validateRegistry($items);
        $counts = array_fill_keys(array_keys(self::TRANSITIONS), 0);
        foreach ($registry as $record) {
            $counts[$record['etapa']]++;
        }
        return self::summaryCounts($counts);
    }

    /** @param array<string,int> $counts */
    private static function summaryCounts(array $counts): array
    {
        return [
            'total' => array_sum($counts),
            'por_etapa' => $counts,
            'ativas' => $counts['enviada'] + $counts['triagem'] +
                $counts['entrevista'] + $counts['proposta'],
            'encerradas' => $counts['contratada'] + $counts['rejeitada'] +
                $counts['retirada'],
        ];
    }
}

// Keep the project dependency-free: grapheme limits use byte-safe fallbacks.
function mbLength(string $value): int
{
    return preg_match_all('/./us', $value) ?: 0;
}

