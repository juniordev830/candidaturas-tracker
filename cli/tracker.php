<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Applications.php';
require_once dirname(__DIR__) . '/src/Storage.php';
require_once dirname(__DIR__) . '/src/CsvExporter.php';

use GX\Applications\Applications;
use GX\Applications\Storage;
use GX\Applications\CsvExporter;

function usage(): string
{
    return implode("\n", [
        'Rastreador local de candidaturas — PHP 8.3',
        '  php cli/tracker.php [--file caminho.json] COMANDO [argumentos]',
        '',
        'Comandos:',
        '  add ID EMPRESA CARGO AAAA-MM-DD [ORIGEM] [SALARIO_CENTAVOS] [--resume-version VERSAO]',
        '  resume-version ID [VERSAO|--clear]',
        '  advance ID ETAPA AAAA-MM-DD',
        '  remove ID [--simular]',
        '  list [ETAPA|all] [BUSCA]',
        '  history ID',
        '  note ID [--stdin]',
        '  overdue AAAA-MM-DD [DIAS]',
        '  overdue-summary AAAA-MM-DD [DIAS]',
        '  followup AAAA-MM-DD [DIAS] [LIMITE]',
        '  followup-csv AAAA-MM-DD [DIAS] [LIMITE]',
        '  summary [ETAPA|all] [BUSCA]',
        '  summary-period DATA_INICIAL DATA_FINAL',
        '  summary-as-of DATA',
        '  csv [ETAPA|all] [BUSCA]',
        '  verify [--strict-schema]',
        '  backup NOVO_ARQUIVO',
        '  help',
        '',
        'Etapas válidas: enviada, triagem, entrevista, proposta, contratada, rejeitada, retirada.',
        'A exportação CSV vai para stdout e não grava dados no repositório.',
        '',
    ]);
}

function number(string $value, string $field): int
{
    if (preg_match('/^[0-9]+$/D', $value) !== 1) {
        throw new InvalidArgumentException("$field deve ser inteiro não negativo.");
    }
    // Treat padded values as base ten without casting (which can saturate on overflow).
    $decimal = ltrim($value, '0');
    $number = filter_var($decimal === '' ? '0' : $decimal, FILTER_VALIDATE_INT);
    if ($number === false || $number < 0) {
        throw new InvalidArgumentException("$field fora do intervalo.");
    }
    return $number;
}

// A failed receipt may follow a completed mutation. Never retry it implicitly.
function writeOutput(string $text): void
{
    if ($text === '') {
        return;
    }
    $written = @fwrite(STDOUT, $text);
    if ($written !== strlen($text) || !@fflush(STDOUT)) {
        throw new RuntimeException('Falha ao escrever a saída; confira o catálogo ou destino antes de repetir.');
    }
}

function run(array $args): int
{
    $path = null;
    if (($args[0] ?? '') === '--file') {
        if (!isset($args[1]) || trim($args[1]) === '') {
            throw new InvalidArgumentException('Informe o caminho após --file.');
        }
        $path = $args[1];
        $args = array_slice($args, 2);
    }

    $command = $args[0] ?? 'help';
    $values = array_slice($args, 1);
    if ($command === 'help' || $command === '--help') {
        writeOutput(usage());
        return 0;
    }

    if (!in_array($command, ['add', 'resume-version', 'advance', 'remove', 'list',
        'history', 'note', 'overdue', 'overdue-summary', 'followup', 'followup-csv', 'summary', 'summary-period', 'summary-as-of', 'csv',
        'verify', 'backup'], true)) {
        throw new InvalidArgumentException('Comando desconhecido. Use help.');
    }

    if ($command === 'verify') {
        if ($values !== [] && $values !== ['--strict-schema']) {
            throw new InvalidArgumentException('Uso: verify [--strict-schema]');
        }
        Storage::verify($path, $values !== []);
        writeOutput("Catálogo válido.\n");
        return 0;
    }

    if ($command === 'backup') {
        if (count($values) !== 1 || trim($values[0]) === '') {
            throw new InvalidArgumentException('Uso: backup NOVO_ARQUIVO');
        }
        Storage::backup($values[0], $path);
        writeOutput("Cópia validada criada.\n");
        return 0;
    }

    $writeNote = $command === 'note' && ($values[1] ?? null) === '--stdin';
    $writeVersion = $command === 'resume-version' && count($values) === 2;
    if (!in_array($command, ['add', 'advance', 'remove'], true) && !$writeNote && !$writeVersion) {
        $registry = Storage::load($path);
    }
    switch ($command) {
        case 'add':
            $version = null;
            // The optional switch is trailing; keep the original positional syntax intact.
            if (in_array('--resume-version', $values, true)) {
                if (count($values) < 6 || $values[count($values) - 2] !== '--resume-version' ||
                    count(array_keys($values, '--resume-version', true)) !== 1) {
                    throw new InvalidArgumentException('Informe --resume-version VERSAO após os argumentos posicionais.');
                }
                $version = Applications::resumeVersion(array_pop($values));
                array_pop($values);
            }
            if (count($values) < 4 || count($values) > 6) {
                throw new InvalidArgumentException('Uso: add ID EMPRESA CARGO DATA [ORIGEM] [SALARIO]');
            }
            $item = Applications::create(
                $values[0], $values[1], $values[2], $values[3],
                $values[4] ?? 'outro',
                isset($values[5]) ? number($values[5], 'salário') : null,
                resumeVersion: $version
            );
            Storage::update(static fn(array $records): array => Applications::add($records, $item), $path);
            writeOutput('Candidatura adicionada: ' . $item['id'] . "\n");
            return 0;

        case 'resume-version':
            if (count($values) < 1 || count($values) > 2) {
                throw new InvalidArgumentException('Uso: resume-version ID [VERSAO|--clear]');
            }
            if ($writeVersion) {
                $version = $values[1] === '--clear' ? null : Applications::resumeVersion($values[1]);
                Storage::update(static fn(array $records): array =>
                    Applications::setResumeVersion($records, $values[0], $version), $path);
                writeOutput("Associação atualizada: {$values[0]}\n");
                return 0;
            }
            foreach ($registry as $record) {
                if ($record['id'] === $values[0]) {
                    writeOutput(($record['versao_curriculo'] ?? 'Sem versão de currículo associada.') . "\n");
                    return 0;
                }
            }
            throw new InvalidArgumentException('Candidatura não encontrada.');

        case 'advance':
            if (count($values) !== 3) {
                throw new InvalidArgumentException('Uso: advance ID ETAPA DATA');
            }
            Storage::update(
                static fn(array $records): array => Applications::advanceById(
                    $records, $values[0], $values[1], $values[2]
                ),
                $path
            );
            writeOutput("Etapa atualizada: {$values[0]} => {$values[1]}\n");
            return 0;

        case 'remove':
            $preview = count($values) === 2 && $values[1] === '--simular';
            if (count($values) !== 1 && !$preview) {
                throw new InvalidArgumentException('Uso: remove ID [--simular]');
            }
            if ($preview) {
                // Validate the writable shape and serialized result, without acquiring the lock.
                Storage::previewUpdate(static fn(array $records): array => Applications::remove($records, $values[0]), $path);
                writeOutput("Simulação: 1 candidatura seria excluída; catálogo não alterado.\n");
                return 0;
            }
            Storage::update(static fn(array $records): array => Applications::remove($records, $values[0]), $path);
            writeOutput("Candidatura excluída: {$values[0]}\n");
            return 0;

        case 'list':
            if (count($values) > 2) {
                throw new InvalidArgumentException('Uso: list [ETAPA] [BUSCA]');
            }
            $selected = Applications::filter($registry, $values[0] ?? 'all', $values[1] ?? '');
            if (!$selected) {
                writeOutput("Nenhuma candidatura encontrada.\n");
            }
            foreach ($selected as $item) {
                writeOutput(implode(' | ', [
                    $item['id'], $item['empresa'], $item['cargo'],
                    $item['etapa'], $item['data_envio'],
                ]) . "\n");
            }
            return 0;

        case 'history':
            if (count($values) !== 1) {
                throw new InvalidArgumentException('Uso: history ID');
            }
            foreach ($registry as $item) {
                if ($item['id'] !== $values[0]) {
                    continue;
                }
                writeOutput("Histórico: {$item['id']}\n{$item['data_envio']} | enviada\n");
                foreach ($item['historico'] as $event) {
                    writeOutput("{$event['data']} | {$event['de']} → {$event['para']}\n");
                }
                return 0;
            }
            throw new InvalidArgumentException('Candidatura não encontrada.');

        case 'note':
            if (count($values) !== 1 && (count($values) !== 2 || !$writeNote)) {
                throw new InvalidArgumentException('Uso: note ID [--stdin]');
            }
            $id = $values[0];
            if (!$writeNote) {
                foreach ($registry as $item) {
                    if ($item['id'] === $id) {
                        writeOutput($item['notas']);
                        return 0;
                    }
                }
                throw new InvalidArgumentException('Candidatura não encontrada.');
            }

            // Read one byte beyond the domain limit so oversized notes are rejected.
            $note = stream_get_contents(STDIN, 1001);
            if ($note === false) {
                throw new RuntimeException('Falha ao ler a observação.');
            }
            Storage::update(static function (array $records) use ($id, $note): array {
                foreach ($records as $index => $item) {
                    if ($item['id'] === $id) {
                        $records[$index]['notas'] = $note;
                        return $records;
                    }
                }
                throw new InvalidArgumentException('Candidatura não encontrada.');
            }, $path);
            writeOutput("Observação atualizada: $id\n");
            return 0;

        case 'overdue':
            if (count($values) < 1 || count($values) > 2) {
                throw new InvalidArgumentException('Uso: overdue DATA [DIAS]');
            }
            $days = isset($values[1]) ? number($values[1], 'dias') : 14;
            $late = Applications::overdue($registry, $values[0], $days);
            writeOutput('Sem atualização há pelo menos ' . $days . ' dias: ' . count($late) . "\n");
            foreach ($late as $item) {
                writeOutput($item['id'] . ' | ' . $item['empresa'] . ' | ' .
                    $item['etapa'] . "\n");
            }
            return 0;

        case 'overdue-summary':
            if (count($values) < 1 || count($values) > 2) {
                throw new InvalidArgumentException('Uso: overdue-summary DATA [DIAS]');
            }
            $days = isset($values[1]) ? number($values[1], 'dias') : 14;
            $summary = Applications::overdueSummary($registry, $values[0], $days);
            writeOutput(json_encode($summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return 0;

        case 'followup':
            if (count($values) < 1 || count($values) > 3) {
                throw new InvalidArgumentException('Uso: followup DATA [DIAS] [LIMITE]');
            }
            $days = isset($values[1]) ? number($values[1], 'dias') : 14;
            $limit = isset($values[2]) ? number($values[2], 'limite') : 20;
            $followUps = Applications::followUps($registry, $values[0], $days, $limit);
            writeOutput('Prioridades de retorno: ' . count($followUps) . "\n");
            foreach ($followUps as $item) {
                writeOutput(implode(' | ', [
                    $item['id'], $item['empresa'], $item['cargo'], $item['etapa'],
                    $item['ultima_atualizacao'], $item['dias_sem_atualizacao'] . ' dias',
                ]) . "\n");
            }
            return 0;

        case 'followup-csv':
            if (count($values) < 1 || count($values) > 3) {
                throw new InvalidArgumentException('Uso: followup-csv DATA [DIAS] [LIMITE]');
            }
            $days = isset($values[1]) ? number($values[1], 'dias') : 14;
            $limit = isset($values[2]) ? number($values[2], 'limite') : 20;
            writeOutput(CsvExporter::exportFollowUps($registry, $values[0], $days, $limit));
            return 0;

        case 'summary-as-of':
            if (count($values) !== 1) {
                throw new InvalidArgumentException('Uso: summary-as-of DATA');
            }
            $summary = Applications::summaryAsOf($registry, $values[0]);
            writeOutput(json_encode($summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return 0;

        case 'summary-period':
            if (count($values) !== 2) {
                throw new InvalidArgumentException('Uso: summary-period DATA_INICIAL DATA_FINAL');
            }
            $summary = Applications::summaryPeriod($registry, $values[0], $values[1]);
            writeOutput(json_encode($summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return 0;

        case 'summary':
            if (count($values) > 2) {
                throw new InvalidArgumentException('Uso: summary [ETAPA|all] [BUSCA]');
            }
            $selected = $values === [] ? $registry : Applications::filter(
                $registry, $values[0], $values[1] ?? ''
            );
            $summary = Applications::summary($selected);
            writeOutput(json_encode($summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return 0;

        case 'csv':
            if (count($values) > 2) {
                throw new InvalidArgumentException('Uso: csv [ETAPA] [BUSCA]');
            }
            // Reutiliza a mesma validação da lista; o CSV nunca altera registros.
            $selected = Applications::filter(
                $registry, $values[0] ?? 'all', $values[1] ?? ''
            );
            writeOutput(CsvExporter::export($selected));
            return 0;

        default:
            throw new InvalidArgumentException('Comando desconhecido. Use help.');
    }
}

try {
    exit(run(array_slice($argv, 1)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Erro: ' . $error->getMessage() . "\n");
    exit(2);
}

