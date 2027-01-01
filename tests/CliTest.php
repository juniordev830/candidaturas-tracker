<?php
declare(strict_types=1);

$folder = sys_get_temp_dir() . '/gx-candidates-cli-' . bin2hex(random_bytes(6));
if (!mkdir($folder, 0700, true)) {
    throw new RuntimeException('Test temp dir could not be created.');
}
$database = $folder . '/applications.json';

function cli(array $args, string $input = ''): array
{
    global $database, $folder;
    $command = [PHP_BINARY, dirname(__DIR__) . '/cli/tracker.php', '--file', $database, ...$args];
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $folder
    );
    if (!is_resource($process)) {
        throw new RuntimeException('CLI could not start.');
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $output, $errors];
}

function expectCli(bool $value, string $message): void
{
    $GLOBALS['cliCheckCount'] = ($GLOBALS['cliCheckCount'] ?? 0) + 1;
    if (!$value) {
        throw new RuntimeException('CLI test failed: ' . $message);
    }
}

try {
    [$exit, $text] = cli(['help']);
    expectCli($exit === 0 && str_contains($text, 'candidaturas'), 'help');

    [$exit, , $error] = cli(['add', 'zerado', 'Empresa Fictícia', 'Cargo Teste',
        '2026-10-01', 'portal', '0001250']);
    expectCli($exit === 0, 'padded decimal salary is accepted: ' . $error);
    $stored = json_decode(file_get_contents($database), true, flags: JSON_THROW_ON_ERROR);
    expectCli($stored['applications'][0]['salario_centavos'] === 1250,
        'padded salary is stored in exact cents');
    [$exit, $plain] = cli(['followup', '2026-10-20', '14', '1']);
    [$paddedExit, $padded] = cli(['followup', '2026-10-20', '014', '001']);
    expectCli($exit === 0 && $paddedExit === 0 && $plain === $padded,
        'padded window and limit are decimal and preserve the report');
    $original = file_get_contents($database);
    [$exit, $output] = cli(['add', 'enorme', 'Empresa Fictícia', 'Cargo Teste',
        '2026-10-01', 'portal', '000' . str_repeat('9', 30)]);
    expectCli($exit === 2 && $output === '' && file_get_contents($database) === $original,
        'padding does not bypass overflow validation or mutate the catalog');

    // Inclusive submission-date report: only counts, never record metadata.
    foreach ([
        ['2026-10-01', '2026-10-01', 1],
        ['2026-09-30', '2026-10-02', 1],
        ['2026-10-02', '2026-10-31', 0],
    ] as [$start, $end, $total]) {
        [$status, $json, $errors] = cli(['summary-period', $start, $end]);
        expectCli($status === 0 && $errors === '', 'period report succeeds');
        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expectCli($report['total'] === $total && $report['por_etapa']['enviada'] === $total
            && $report['ativas'] === $total && $report['encerradas'] === 0,
            'inclusive period counts');
        expectCli(!str_contains($json, 'Empresa Fictícia') && !str_contains($json, 'zerado')
            && file_get_contents($database) === $original, 'private and read-only period');
    }
    foreach ([['2026-10-02', '2026-10-01'], ['2026-02-30', '2026-10-01'], ['2026-10-01'],
        ['2026-10-01', '2026-10-02', 'extra']] as $dates) {
        [$status, $json] = cli(['summary-period', ...$dates]);
        expectCli($status === 2 && $json === '' && file_get_contents($database) === $original,
            'invalid period fails without partial output or mutation');
    }

    foreach ([
        ['2026-09-30', 0], ['2026-10-01', 1], ['2027-01-01', 1],
    ] as [$date, $total]) {
        [$status, $output, $errors] = cli(['summary-as-of', $date]);
        expectCli($status === 0 && $errors === '', 'snapshot CLI succeeds');
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expectCli($report['total'] === $total && $report['por_etapa']['enviada'] === $total,
            'snapshot inclusive count');
        expectCli(!str_contains($output, 'zerado') && !str_contains($output, 'Empresa Fictícia')
            && file_get_contents($database) === $original, 'snapshot output private and read-only');
    }
    foreach ([[], ['2026-02-30'], ['2026-10-01', 'extra']] as $dates) {
        [$status, $output] = cli(['summary-as-of', ...$dates]);
        expectCli($status === 2 && $output === '' && file_get_contents($database) === $original,
            'invalid snapshot invocation preserves catalog');
    }

    // Unknown command tokens may contain private text or terminal escapes.
    $unknown = "PRIVATE-FIXTURE\x1B[2J";
    [$exit, $stdout, $stderr] = cli([$unknown]);
    expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, 'PRIVATE-FIXTURE')
        && !str_contains($stderr, "\x1B"), 'unknown command diagnosis is private');
    expectCli(file_get_contents($database) === $original, 'unknown command preserves catalog');
    file_put_contents($database, '{invalid');
    [$exit, $stdout, $stderr] = cli([$unknown]);
    expectCli($exit === 2 && $stdout === '' && str_contains($stderr, 'Comando desconhecido')
        && file_get_contents($database) === '{invalid', 'unknown command is rejected before opening catalog');
    file_put_contents($database, $original);

    // A control-only query previously became an unfiltered report after trim.
    foreach (['list', 'summary', 'csv'] as $report) {
        foreach (["\t", "\n", "\r", "\x1B", "\u{0085}", "\u{2028}", "\u{2029}", "\xFF", "PRIVATE-FIXTURE\n"] as $query) {
            [$exit, $stdout, $stderr] = cli([$report, 'all', $query]);
            expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, 'PRIVATE-FIXTURE'),
                'invalid query never emits broad report in ' . $report);
            expectCli(file_get_contents($database) === $original, 'invalid query preserves catalog');
        }
        expectCli(cli([$report, 'all', '   ']) === cli([$report, 'all', '']), 'ordinary blank query remains supported');
    }


    // Invalid display labels must never be stored or rendered as misleading records.
    foreach (["\u{200B}", "\u{0301}\u{FE0F}", "PRIVATE-FIXTURE\u{202E}", "PRIVATE-FIXTURE\u{2028}"] as $label) {
        foreach ([2, 3, 5] as $field) {
            $args = ['add', 'invisible', 'Empresa Fictícia', 'Cargo Teste', '2026-10-01', 'portal'];
            $args[$field] = $label;
            [$exit, $stdout, $stderr] = cli($args);
            expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, 'PRIVATE-FIXTURE'),
                'invalid label never emits success or echoes input');
            expectCli(file_get_contents($database) === $original, 'invalid label preserves catalog');
        }
        $badCatalog = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $badCatalog['applications'][0]['empresa'] = $label;
        $invalid = json_encode($badCatalog, JSON_THROW_ON_ERROR);
        file_put_contents($database, $invalid);
        foreach (['verify', 'list', 'summary', 'csv'] as $report) {
            [$exit, $stdout, $stderr] = cli([$report]);
            expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, 'PRIVATE-FIXTURE'),
                'legacy invalid label never emits report');
            expectCli(file_get_contents($database) === $invalid, 'legacy invalid label preserves bytes');
        }
        file_put_contents($database, $original);
    }

    // On Linux a failed stdout must not look like a successful operation.
    if (is_file('/dev/full') || file_exists('/dev/full')) {
        foreach ([['list'], ['summary'], ['csv'], ['add', 'failed-receipt', 'Empresa Teste',
            'Cargo Teste', '2026-10-01']] as $args) {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/cli/tracker.php', '--file', $database, ...$args],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/full', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $folder
            );
            expectCli(is_resource($process), 'open process with failing stdout');
            fclose($pipes[0]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            expectCli(proc_close($process) === 2 && str_contains($stderr, 'Falha ao escrever'),
                'output error is not success in ' . $args[0]);
            expectCli(!str_contains($stderr, $folder), 'output error hides private path');
            if ($args[0] !== 'add') {
                expectCli(file_get_contents($database) === $original, 'failed report preserves catalog');
            }
        }
        $after = json_decode(file_get_contents($database), true, flags: JSON_THROW_ON_ERROR);
        expectCli(count($after['applications']) === 2
            && $after['applications'][1]['id'] === 'failed-receipt', 'failed receipt does not repeat mutation');
        file_put_contents($database, $original);
    }

    // IDs são texto, mesmo quando têm o mesmo valor numérico.
    foreach ([['2', '1a', '1', '01', '10'], ['10', '01', '1', '1a', '2']] as $ids) {
        file_put_contents($database, '{"version":1,"applications":[]}');
        foreach ($ids as $id) {
            [$exit, , $error] = cli(['add', $id, 'Empresa Fictícia', 'Cargo Teste', '2026-10-01']);
            expectCli($exit === 0, 'add textual ID: ' . $error);
        }
        $unchanged = file_get_contents($database);
        [$exit, $rows] = cli(['list']);
        preg_match_all('/^(\S+) \|/m', $rows, $listedIds);
        expectCli($exit === 0 && $listedIds[1] === ['01', '1', '10', '1a', '2'],
            'list breaks equal-date ties by textual ID');
        [$exit, $rows] = cli(['overdue', '2026-10-20']);
        preg_match_all('/^(\S+) \|/m', $rows, $overdueIds);
        expectCli($exit === 0 && $overdueIds[1] === ['01', '1', '10', '1a', '2'],
            'overdue breaks equal-date ties by textual ID');
        [$exit, $rows] = cli(['followup', '2026-10-20', '14', '1']);
        expectCli($exit === 0 && str_contains($rows, "\n01 |") && !str_contains($rows, "\n1 |"),
            'follow-up limit picks the same ID in any input order');
        [$exit, $rows] = cli(['followup-csv', '2026-10-20', '14', '1']);
        expectCli($exit === 0 && str_contains($rows, "\n01,") && !str_contains($rows, "\n1,"),
            'follow-up CSV agrees with text ranking');
        expectCli(file_get_contents($database) === $unchanged, 'reports preserve catalog bytes');
    }
    // The rest of the suite starts from an empty catalog.
    file_put_contents($database, '{"version":1,"applications":[]}');

    [$exit, $text] = cli([
        'add', 'job-01', 'Empresa Fictícia', 'Backend Júnior',
        '2026-10-01', 'portal', '300000',
    ]);
    expectCli($exit === 0, 'add first record: ' . $text);

    [$exit, $text] = cli([
        'add', 'job-02', 'Loja Teste', 'Suporte N1',
        '2026-10-05',
    ]);
    expectCli($exit === 0, 'add second record');

    [$exit, $text] = cli(['list']);
    expectCli($exit === 0 && str_contains($text, 'job-01'), 'list records');
    expectCli(str_contains($text, 'job-02'), 'list second record');

    [$exit, $text] = cli(['advance', 'job-01', 'triagem', '2026-10-03']);
    expectCli($exit === 0, 'advance to screening');
    [$exit, $text] = cli(['advance', 'job-01', 'entrevista', '2026-10-06']);
    expectCli($exit === 0, 'advance to interview');
    [$exit, $text] = cli(['list', 'entrevista']);
    expectCli(str_contains($text, 'job-01') && !str_contains($text, 'job-02'),
        'filter current stage');

    $beforeHistory = file_get_contents($database);
    [$exit, $text, $errors] = cli(['history', 'job-01']);
    expectCli($exit === 0 && $errors === '' && $text ===
        "Histórico: job-01\n2026-10-01 | enviada\n2026-10-03 | enviada → triagem\n" .
        "2026-10-06 | triagem → entrevista\n", 'history lists submission and ordered transitions');
    [$exit, $text] = cli(['history', 'job-02']);
    expectCli($exit === 0 && $text === "Histórico: job-02\n2026-10-05 | enviada\n",
        'history shows initial submission without transitions');
    [$exit, $stdout, $stderr] = cli(['note', 'job-01']);
    expectCli($exit === 0 && $stdout === '' && $stderr === '', 'read an empty note');
    $note = "Confirmar horário.\nLevar portfólio.";
    [$exit, $stdout, $stderr] = cli(['note', 'job-01', '--stdin'], $note);
    expectCli($exit === 0 && !str_contains($stdout, $note) && $stderr === '', 'save a private note');
    [$exit, $stdout, $stderr] = cli(['note', 'job-01']);
    expectCli($exit === 0 && $stdout === $note && $stderr === '', 'read a multiline accented note');
    $notedCatalog = file_get_contents($database);
    $notedRecords = json_decode($notedCatalog, true, 64, JSON_THROW_ON_ERROR);
    $notedRecords['applications'][0]['notas'] = '';
    expectCli($notedRecords === json_decode($beforeHistory, true, 64, JSON_THROW_ON_ERROR),
        'writing a note only changes its record notes, not the stage or history');
    foreach (['list', 'csv', 'history'] as $report) {
        [$exit, $stdout] = cli($report === 'history' ? ['history', 'job-01'] : [$report]);
        expectCli($exit === 0 && !str_contains($stdout, 'Confirmar horário'), 'note is private in ' . $report);
    }
    foreach ([['job-01', '--stdin', str_repeat('x', 1001)], ['inexistente', '--stdin', 'nota']] as $invalid) {
        [$id, $mode, $input] = $invalid;
        [$exit, $stdout, $stderr] = cli(['note', $id, $mode], $input);
        expectCli($exit === 2 && $stdout === '' && $stderr !== '' &&
            file_get_contents($database) === $notedCatalog, 'rejected note does not change catalog');
    }
    [$exit, , $stderr] = cli(['note', 'job-01', '--stdin']);
    expectCli($exit === 0 && $stderr === '', 'empty stdin clears the note');
    [$exit, $stdout] = cli(['note', 'job-01']);
    expectCli($exit === 0 && $stdout === '' && file_get_contents($database) === $beforeHistory,
        'cleared note and original catalog bytes');
    foreach ([[], ['job-01', 'extra'], ['JOB-01'], ['inexistente']] as $args) {
        [$exit, $text, $errors] = cli(['history', ...$args]);
        expectCli($exit === 2 && $text === '' && $errors !== '',
            'history rejects malformed inputs and unknown exact IDs');
    }
    expectCli(file_get_contents($database) === $beforeHistory, 'history is read-only');

    [$exit, $text] = cli(['overdue', '2026-11-01', '14']);
    expectCli($exit === 0 && str_contains($text, '2'), 'stale active applications');

    // The aggregate overdue report can be shared without exposing applications.
    $beforeOverdueSummary = file_get_contents($database);
    [$exit, $text, $errors] = cli(['overdue-summary', '2026-11-01']);
    expectCli($exit === 0 && $errors === '', 'aggregate overdue report succeeds');
    expectCli(json_decode($text, true, 32, JSON_THROW_ON_ERROR) === [
        'date' => '2026-11-01', 'total' => 2,
        'por_etapa' => ['entrevista' => 1, 'enviada' => 1],
    ], 'aggregate contains only date and counts');
    expectCli(cli(['overdue-summary', '2026-11-01', '014']) === [$exit, $text, $errors],
        'aggregate accepts padded decimal window');
    [$exit, $text, $errors] = cli(['overdue-summary', '2026-10-01']);
    expectCli($exit === 0 && $errors === '' && str_contains($text, '"por_etapa": {}')
        && json_decode($text, true, 32, JSON_THROW_ON_ERROR)['total'] === 0, 'aggregate empty stage object');
    foreach ([[], ['2026-02-30'], ['2026-11-01', '0'], ['2026-11-01', '366'],
        ['2026-11-01', '14', 'extra']] as $args) {
        [$exit, $text, $errors] = cli(['overdue-summary', ...$args]);
        expectCli($exit === 2 && $text === '' && $errors !== '', 'aggregate rejects invalid arguments');
    }
    expectCli(file_get_contents($database) === $beforeOverdueSummary, 'aggregate preserves catalog bytes');

    [$exit, $text] = cli(['followup', '2026-11-01', '14', '1']);
    expectCli($exit === 0 && str_contains($text, 'Prioridades de retorno: 1'),
        'follow-up summary');
    expectCli(str_contains($text, 'job-02') && !str_contains($text, 'job-01'),
        'follow-up ranks oldest active record');

    [$exit, $text] = cli(['summary']);
    $summary = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
    expectCli($exit === 0 && $summary['total'] === 2, 'summary count');
    expectCli($summary['por_etapa']['entrevista'] === 1, 'stage summary');

    $beforeFilteredSummary = file_get_contents($database);
    [$exit, $text, $errors] = cli(['summary', 'entrevista', 'FICTÍCIA']);
    expectCli($exit === 0 && $errors === '', 'summary accepts a stage and an accented search');
    $filteredSummary = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
    expectCli($filteredSummary['total'] === 1 && $filteredSummary['ativas'] === 1
        && $filteredSummary['por_etapa']['entrevista'] === 1
        && $filteredSummary['por_etapa']['enviada'] === 0, 'summary counts only matched applications');
    [$exit, $text] = cli(['summary', 'all', 'Loja']);
    expectCli($exit === 0 && json_decode($text, true, 32, JSON_THROW_ON_ERROR)['por_etapa']['enviada'] === 1,
        'summary accepts a search across all stages');
    [$exit, $text] = cli(['summary', 'contratada', 'FICTÍCIA']);
    expectCli($exit === 0 && json_decode($text, true, 32, JSON_THROW_ON_ERROR)['total'] === 0,
        'summary returns zero for an empty match');
    foreach ([['summary', 'etapa-invalida'], ['summary', 'all', 'Loja', 'extra']] as $args) {
        [$exit, $text, $errors] = cli($args);
        expectCli($exit === 2 && $text === '' && $errors !== '', 'summary rejects invalid filters');
    }
    expectCli(file_get_contents($database) === $beforeFilteredSummary, 'summary filters are read-only');

    [$exit, $text] = cli(['csv']);
    expectCli($exit === 0 && str_contains($text, 'empresa,cargo'), 'CSV header');
    expectCli(substr_count($text, "\n") === 3, 'CSV rows');

    [$exit, $filteredCsv] = cli(['csv', 'entrevista']);
    expectCli($exit === 0 && str_contains($filteredCsv, 'job-01'), 'filtered CSV has match');
    expectCli(!str_contains($filteredCsv, 'job-02'), 'filtered CSV excludes other stages');
    expectCli(substr_count($filteredCsv, "\n") === 2, 'filtered CSV includes one row');

    [$exit, $searchCsv] = cli(['csv', 'all', 'Loja']);
    expectCli($exit === 0 && str_contains($searchCsv, 'job-02'), 'CSV supports search');
    expectCli(!str_contains($searchCsv, 'job-01'), 'CSV search excludes unmatched records');

    [$exit, $emptyCsv] = cli(['csv', 'contratada']);
    expectCli($exit === 0 && substr_count($emptyCsv, "\n") === 1,
        'empty filtered CSV still has a header');

    [$exit] = cli(['csv', 'etapa-invalida']);
    expectCli($exit !== 0, 'invalid CSV stage rejected');
    [$exit] = cli(['csv', 'all', 'Loja', 'extra']);
    expectCli($exit !== 0, 'unexpected CSV args rejected');

    $beforeFollowupCsv = file_get_contents($database);
    [$exit, $priorityCsv] = cli(['followup-csv', '2026-11-01', '14', '1']);
    expectCli($exit === 0, 'follow-up CSV exported');
    expectCli(str_contains($priorityCsv, 'ultima_atualizacao,dias_sem_atualizacao'),
        'follow-up CSV includes age columns');
    expectCli(str_contains($priorityCsv, 'job-02') && !str_contains($priorityCsv, 'job-01'),
        'follow-up CSV respects priority limit');
    expectCli(substr_count($priorityCsv, "\n") === 2, 'one row plus header');
    expectCli(file_get_contents($database) === $beforeFollowupCsv,
        'export must never change JSON data');

    [$exit, $noneCsv] = cli(['followup-csv', '2026-10-06', '14']);
    expectCli($exit === 0 && substr_count($noneCsv, "\n") === 1,
        'empty follow-up CSV still includes header');
    foreach ([
        ['followup-csv'],
        ['followup-csv', '2026-02-30'],
        ['followup-csv', '2026-11-01', '0'],
        ['followup-csv', '2026-11-01', '14', '101'],
        ['followup-csv', '2026-11-01', '14', '1', 'extra'],
    ] as $badArgs) {
        [$exit] = cli($badArgs);
        expectCli($exit !== 0, 'invalid follow-up CSV arguments rejected');
        expectCli(file_get_contents($database) === $beforeFollowupCsv,
            'invalid export must preserve JSON data');
    }

    [$exit] = cli([
        'add', 'job-formula', '=2+3', '@role',
        '2026-09-01',
    ]);
    expectCli($exit === 0, 'created test input for CSV formula safety');
    [$exit, $safeCsv] = cli(['followup-csv', '2026-11-01', '14', '1']);
    expectCli($exit === 0 && str_contains($safeCsv, "'=2+3")
        && str_contains($safeCsv, "'@role"),
        'formula-like company and role are neutralized in follow-up CSV');
    expectCli(cli(['remove', 'job-formula'])[0] === 0,
        'removed formula safety test record');

    [$exit] = cli([
        'add', 'job-01', 'Duplicada', 'Dev', '2026-10-01',
    ]);
    expectCli($exit !== 0, 'duplicate rejection');

    [$exit] = cli(['advance', 'job-02', 'contratada', '2026-10-06']);
    expectCli($exit !== 0, 'invalid status jump');

    [$exit] = cli(['followup', '2026-11-01', '0']);
    expectCli($exit !== 0, 'invalid follow-up window');

    // Preview shares removal validation without changing even catalog formatting.
    $beforePreview = file_get_contents($database);
    $entriesBeforePreview = scandir($folder);
    [$exit, $text, $errors] = cli(['remove', 'job-01', '--simular']);
    expectCli($exit === 0 && $text === "Simulação: 1 candidatura seria excluída; catálogo não alterado.\n"
        && $errors === '', 'preview reports one removal without exposing record details');
    foreach ([['remove', 'ausente', '--simular'],
        ['remove', 'job-01', '--simular', '--simular'],
        ['remove', 'job-01', '--invalid']] as $invalid) {
        [$exit, $stdout, $stderr] = cli($invalid);
        expectCli($exit === 2 && $stdout === '' && $stderr !== '', 'preview rejects invalid removal');
    }
    expectCli(file_get_contents($database) === $beforePreview &&
        scandir($folder) === $entriesBeforePreview, 'preview preserves catalog and directory entries');

    [$exit, $text] = cli(['remove', 'job-01']);
    expectCli($exit === 0, 'remove record');
    [$exit, $text] = cli(['summary']);
    $report = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
    expectCli($report['total'] === 1, 'remaining count');
    expectCli($report['por_etapa']['enviada'] === 1, 'remaining stage');

    [$exit] = cli(['invalid-command']);
    expectCli($exit !== 0, 'bad command rejected');

    // With a lock held by another writer, a CLI update must not finish yet.
    $guard = fopen($database . '.lock', 'c');
    expectCli(is_resource($guard) && flock($guard, LOCK_EX), 'acquire test lock');
    $process = null;
    try {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/cli/tracker.php', '--file', $database,
             'add', 'job-parallel', 'Empresa Fictícia', 'Dev', '2026-10-07'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $folder
        );
        expectCli(is_resource($process), 'concurrent CLI starts');
        $read = [$pipes[1]];
        $write = $errors = null;
        expectCli(stream_select($read, $write, $errors, 0, 400000) === 0,
            'CLI waits for the catalog update lock');
    } finally {
        flock($guard, LOCK_UN);
        fclose($guard);
        if (is_resource($process)) {
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
        }
    }
    expectCli($status === 0 && str_contains($stdout, 'job-parallel'), 'add completes after unlock');
    $updated = json_decode(cli(['summary'])[1], true, 32, JSON_THROW_ON_ERROR);
    expectCli($updated['total'] === 2, 'both records survive');

    // Use only the synthetic record prepared above in this test's temp directory.
    $valid = json_decode(file_get_contents($database), false, 32, JSON_THROW_ON_ERROR);
    $sample = $valid->applications[0];
    $thisStage = ['data' => '2026-10-08', 'para' => 'triagem', 'de' => 'enviada'];
    $withHistory = (object) [...(array) $sample, 'etapa' => 'triagem', 'historico' => [$thisStage]];
    $badLists = [
        'empty catalog object' => [(object) [], 'Formato ou versão do catálogo inválida.'],
        'numbered catalog object' => [(object) [$sample], 'Formato ou versão do catálogo inválida.'],
        'empty history object' => [[(object) [...(array) $sample, 'historico' => (object) []]], 'Histórico inválido.'],
        'numbered history object' => [[(object) [...(array) $withHistory, 'historico' => (object) [$thisStage]]], 'Histórico inválido.'],
    ];
    $shapeFailures = [];
    foreach ($badLists as $label => [$records, $message]) {
        $fixture = json_encode(['version' => 1, 'applications' => $records], JSON_THROW_ON_ERROR);
        file_put_contents($database, $fixture);
        foreach ([['summary'], ['add', 'job-shape', 'Empresa Teste', 'Cargo Teste', '2026-10-09']] as $command) {
            [$exit, $stdout, $stderr] = cli($command);
            if ($exit !== 2 || $stdout !== '' || !str_contains($stderr, $message)
                || file_get_contents($database) !== $fixture) {
                $shapeFailures[] = $label . ': ' . $command[0];
            }
        }
    }
    expectCli($shapeFailures === [], 'reject malformed list shapes without rewriting: '
        . implode(', ', $shapeFailures));

    $legacy = "\xEF\xBB\xBF" . json_encode(
        ['version' => 1, 'applications' => [$withHistory]], JSON_THROW_ON_ERROR
    );
    file_put_contents($database, $legacy);
    [$exit, $stdout] = cli(['summary']);
    expectCli($exit === 0 && json_decode($stdout, true, 32, JSON_THROW_ON_ERROR)['por_etapa']['triagem'] === 1,
        'valid ordered history list, reordered object keys and BOM continue readable');
    expectCli(file_get_contents($database) === $legacy, 'valid fixture unchanged by summary');

    // A recovery check must distinguish an absent file from a valid empty catalog,
    // without revealing records, creating a lock or writing a backup.
    $verifyEntries = scandir($folder);
    foreach ([['verify'], ['verify', '--strict-schema']] as $command) {
        [$exit, $stdout, $stderr] = cli($command);
        expectCli($exit === 0 && $stdout === "Catálogo válido.\n" && $stderr === '',
            'verify accepts valid BOM catalog without exposing its records');
        expectCli(file_get_contents($database) === $legacy && scandir($folder) === $verifyEntries,
            'verification does not modify the catalog or directory entries');
    }
    unlink($database);
    foreach ([['verify'], ['verify', '--strict-schema']] as $command) {
        [$exit, $stdout, $stderr] = cli($command);
        expectCli($exit === 2 && $stdout === '' && $stderr !== '' && !file_exists($database),
            'verification rejects a missing catalog without creating it');
    }
    file_put_contents($database, '{"version":1,"applications":[]}');
    expectCli(cli(['verify']) === [0, "Catálogo válido.\n", ''], 'verify accepts empty catalog');
    expectCli(cli(['verify', 'unexpected'])[0] === 2, 'verify rejects unknown argument');
    expectCli(cli(['verify', '--strict-schema', 'extra'])[0] === 2, 'verify rejects extra argument');
    expectCli(scandir($folder) === $verifyEntries, 'verify creates no new directory entries');
    foreach (['{"version":1,"applications":[],"applications":[]}', '{broken'] as $badCatalog) {
        file_put_contents($database, $badCatalog);
        foreach ([['verify'], ['verify', '--strict-schema']] as $command) {
            [$exit, $stdout, $stderr] = cli($command);
            expectCli($exit === 2 && $stdout === '' && $stderr !== '' &&
                file_get_contents($database) === $badCatalog, 'verify rejects malformed and duplicate-key JSON');
        }
    }
    // Verify an independent backup without a preexisting writer lock.
    $originalDatabase = $database;
    $database = $folder . '/verification-copy.json';
    file_put_contents($database, $legacy);
    $withoutLock = scandir($folder);
    expectCli(cli(['verify', '--strict-schema'])[0] === 0 && scandir($folder) === $withoutLock &&
        !file_exists($database . '.lock'), 'verify does not create a writer lock for an independent copy');
    unlink($database);
    $database = $originalDatabase;


    $withMetadata = json_encode([
        'version' => 1, 'applications' => [$withHistory], 'metadata' => ['source' => 'fixture'],
    ], JSON_THROW_ON_ERROR);
    file_put_contents($database, $withMetadata);
    [$exit, $stdout] = cli(['summary']);
    expectCli($exit === 0 && json_decode($stdout, true, 32, JSON_THROW_ON_ERROR)['por_etapa']['triagem'] === 1,
        'summary still reads additional catalog metadata');
    [$exit, $stdout, $stderr] = cli(['add', 'new-test', 'Fictícia', 'Teste', '2026-12-01']);
    expectCli($exit === 2 && $stdout === '' && str_contains($stderr, 'campos desconhecidos'),
        'updates refuse to discard unknown catalog metadata');
    expectCli(file_get_contents($database) === $withMetadata, 'failed update leaves bytes unchanged');

    expectCli(cli(['verify']) === [0, "Catálogo válido.\n", ''], 'verify accepts readable root metadata');
    [$exit, $stdout, $stderr] = cli(['verify', '--strict-schema']);
    expectCli($exit === 2 && $stdout === '' && str_contains($stderr, 'campos desconhecidos'),
        'strict verification rejects metadata the writer cannot preserve');
    expectCli(file_get_contents($database) === $withMetadata, 'strict verification preserves metadata');

    // Preview must reject the same catalog shape and size as an actual edit.
    $entries = scandir($folder);
    [$exit, $stdout, $stderr] = cli(['remove', $sample->id, '--simular']);
    expectCli($exit === 2 && $stdout === '' && str_contains($stderr, 'campos desconhecidos'),
        'preview refuses unknown root metadata just like actual removal');
    expectCli(file_get_contents($database) === $withMetadata && scandir($folder) === $entries,
        'metadata preview leaves exact bytes and directory entries unchanged');

    $records = [];
    for ($i = 0; $i < 820; $i++) {
        $records[] = [...(array) $sample, 'id' => 'large-' . $i, 'notas' => str_repeat('x', 1000)];
    }
    $fixture = json_encode(['version' => 1, 'applications' => $records], JSON_THROW_ON_ERROR);
    $after = json_encode(['version' => 1, 'applications' => array_slice($records, 1)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    expectCli(strlen($fixture) <= 1000000 && strlen($after) > 1000000, 'fixture crosses serialized limit');
    file_put_contents($database, $fixture);
    expectCli(cli(['summary'])[0] === 0, 'large compact catalog is readable');
    expectCli(cli(['verify'])[0] === 0, 'verify accepts readable compact catalog');
    [$exit, $stdout, $stderr] = cli(['verify', '--strict-schema']);
    expectCli($exit === 2 && $stdout === '' && str_contains($stderr, '1 MB'),
        'strict verification rejects oversized canonical representation');
    expectCli(file_get_contents($database) === $fixture && scandir($folder) === $entries,
        'strict size check leaves original and directory entries unchanged');
    foreach ([['remove', 'large-0', '--simular'], ['remove', 'large-0']] as $command) {
        [$exit, $stdout, $stderr] = cli($command);
        expectCli($exit === 2 && $stdout === '' && str_contains($stderr, '1 MB'),
            'oversized canonical remainder rejected by ' . implode(' ', $command));
        expectCli(file_get_contents($database) === $fixture && scandir($folder) === $entries,
            'failed removal leaves exact original and directory entries unchanged');
    }

    // Duplicate JSON keys must never silently discard records or private notes.
    $duplicateDocuments = [
        '{"version":2,"version":1,"applications":[]}',
        '{"version":1,"applications":[],"applicatio\\u006es":[]}',
        '{"version":1,"applications":[' . str_replace(
            '"empresa":', '"empresa":"Empresa Privada Fictícia","empresa":',
            json_encode($withHistory, JSON_THROW_ON_ERROR)) . ']}',
        '{"version":1,"applications":[],"metadata":{"escapado":1,"escapad\\u006f":2}}',
    ];
    foreach ($duplicateDocuments as $fixture) {
        file_put_contents($database, $fixture);
        foreach ([['summary'], ['add', 'dup-test', 'Fictícia', 'Teste', '2026-12-01']] as $command) {
            [$exit, $stdout, $stderr] = cli($command);
            expectCli($exit === 2 && $stdout === '' && str_contains($stderr, 'chave repetida') &&
                !str_contains($stderr, 'Empresa Privada Fictícia'), 'reject ambiguous JSON without leaking data');
            expectCli(file_get_contents($database) === $fixture, 'duplicate JSON leaves bytes unchanged');
        }
    }
    // Strings can contain bracket/colon syntax; escaped Unicode keys are legal once.
    $fixture = '{"versi\\u006fn":1,"applications":[],"metadata":{"free":"{\\"x\\":1}","repeated":[{"a":1},{"a":2}]}}';
    file_put_contents($database, $fixture);
    expectCli(cli(['summary'])[0] === 0, 'valid escaped key, delimiters in string and distinct objects accepted');
    expectCli(file_get_contents($database) === $fixture, 'valid metadata remains intact');

    $minimal = '{"version":1,"applications":[]}';
    foreach ([999_999, 1_000_000, 1_000_001] as $size) {
        $fixture = $minimal . str_repeat(' ', $size - strlen($minimal));
        file_put_contents($database, $fixture);
        [$exit, $stdout, $stderr] = cli(['summary']);
        expectCli($size <= 1_000_000 ? $exit === 0 : (
            $exit === 2 && $stdout === '' && str_contains($stderr, 'Arquivo excede 1 MB.')
        ), 'actual read respects inclusive byte ceiling');
        expectCli(file_get_contents($database) === $fixture, 'size check does not alter input');
    }

    // Keep catalog and writer-lock paths local and reject indirect files.
    if (DIRECTORY_SEPARATOR === '/') {
        $target = $folder . '/unrelated-synthetic.json';
        $minimal = '{"version":1,"applications":[]}';
        file_put_contents($target, $minimal);
        unlink($database);
        symlink($target, $database);
        expectCli(cli(['summary'])[0] === 2, 'read refuses catalog symlink');
        expectCli(cli(['add', 'link-test', 'Fictícia', 'Teste', '2026-12-01'])[0] === 2,
            'writer refuses catalog symlink');
        expectCli(is_link($database) && file_get_contents($target) === $minimal,
            'catalog symlink and target preserved');
        unlink($database);
        symlink($folder . '/missing.json', $database);
        expectCli(cli(['summary'])[0] === 2 && cli(['add', 'dangling', 'Fictícia', 'Teste', '2026-12-01'])[0] === 2,
            'broken catalog symlink rejected, not replaced');
        expectCli(is_link($database), 'broken link preserved');
        unlink($database);
        file_put_contents($database, $minimal);
        unlink($database . '.lock');
        symlink($target, $database . '.lock');
        expectCli(cli(['add', 'bad-lock', 'Fictícia', 'Teste', '2026-12-01'])[0] === 2,
            'writer refuses lock symlink');
        expectCli(is_link($database . '.lock') && file_get_contents($target) === $minimal &&
            file_get_contents($database) === $minimal, 'invalid lock preserves both files');
        expectCli(cli(['backup', $folder . '/invalid-backup.json'])[0] === 2 &&
            !file_exists($folder . '/invalid-backup.json'), 'backup shares symlink lock rejection');
        unlink($database . '.lock');
        link($target, $database . '.lock');
        expectCli(cli(['add', 'hard-lock', 'Fictícia', 'Teste', '2026-12-01'])[0] === 2,
            'writer refuses multiply linked lock');
        expectCli(file_get_contents($target) === $minimal && file_get_contents($database) === $minimal,
            'hardlinked lock preserves both files');
        expectCli(cli(['backup', $folder . '/invalid-backup.json'])[0] === 2 &&
            !file_exists($folder . '/invalid-backup.json'), 'backup shares hardlink lock rejection');
        unlink($database . '.lock');
        unlink($target);
        expectCli(cli(['add', 'private-file', 'Fictícia', 'Teste', '2026-12-01'])[0] === 0, 'valid local write');
        clearstatcache();
        expectCli((fileperms($database) & 0777) === 0600 && (fileperms($database . '.lock') & 0777) === 0600,
            'catalog and writer lock private');
    }

    // Resume metadata is an opaque local label: never included in reports.
    file_put_contents($database, '{"version":1,"applications":[]}');
    [$exit] = cli(['add', 'cv-legacy', 'Empresa Fictícia', 'QA', '2026-10-01']);
    expectCli($exit === 0, 'legacy add remains valid');
    [$exit, $stdout] = cli(['resume-version', 'cv-legacy']);
    expectCli($exit === 0 && $stdout === "Sem versão de currículo associada.\n", 'legacy label missing');
    [$exit] = cli(['add', 'cv-new', 'Empresa Fictícia', 'Dev', '2026-10-02', '--resume-version', 'portfolio-v2']);
    expectCli($exit === 0, 'associate version during submission');
    [$exit, $stdout] = cli(['resume-version', 'cv-new']);
    expectCli($exit === 0 && $stdout === "portfolio-v2\n", 'read label');
    [$exit] = cli(['resume-version', 'cv-legacy', 'portfolio-v1']);
    expectCli($exit === 0, 'associate legacy record');
    [$exit] = cli(['advance', 'cv-legacy', 'triagem', '2026-10-03']);
    expectCli($exit === 0 && cli(['resume-version', 'cv-legacy'])[1] === "portfolio-v1\n", 'transition preserves metadata');
    $before = hash_file('sha256', $database);
    foreach ([['resume-version', 'cv-new', '../privado.pdf'], ['resume-version', 'cv-new', 'https://example.com'], ['resume-version', 'cv-new', str_repeat('a', 49)], ['resume-version', 'cv-new', ''], ['resume-version', 'ausente', 'v3'], ['add', 'cv-bad', 'Empresa', 'Cargo', '2026-10-01', '--resume-version', 'private@example.com'], ['add', 'cv-bad', 'Empresa', 'Cargo', '2026-10-01', '--resume-version'], ['add', 'cv-bad', 'Empresa', 'Cargo', '2026-10-01', '--resume-version', '--resume-version', 'v1']] as $bad) {
        expectCli(cli($bad)[0] === 2 && hash_file('sha256', $database) === $before, 'invalid metadata preserves SHA-256');
    }
    foreach ([['list'], ['history','cv-new'], ['csv'], ['summary'], ['followup-csv','2026-10-30']] as $report) {
        [$exit, $stdout] = cli($report);
        expectCli($exit === 0 && !str_contains($stdout, 'portfolio-v'), 'default output excludes metadata');
    }
    expectCli(hash_file('sha256', $database) === $before, 'reads preserve SHA-256');
    [$exit] = cli(['resume-version', 'cv-new', '--clear']);
    expectCli($exit === 0 && cli(['resume-version', 'cv-new'])[1] === "Sem versão de currículo associada.\n", 'clear optional association');
    $stored = json_decode(file_get_contents($database), true, flags: JSON_THROW_ON_ERROR);
    expectCli(!array_key_exists('versao_curriculo', $stored['applications'][1]), 'cleared field omitted from JSON');

    // The local terminal must not receive control sequences from saved fields.
    $before = file_get_contents($database);
    $unsafe = ["\tEmpresa", "Empresa\n", "Empresa\u{009B}", "Empresa\u{0085}", "Empresa\x7F"];
    foreach ($unsafe as $field) {
        foreach ([['unsafe', $field, 'Cargo', '2026-12-01'],
                  ['unsafe', 'Empresa', $field, '2026-12-01'],
                  ['unsafe', 'Empresa', 'Cargo', '2026-12-01', $field]] as $values) {
            [$exit, $stdout, $stderr] = cli(['add', ...$values]);
            expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, $field)
                && file_get_contents($database) === $before, 'reject text controls without changing catalog');
        }
    }
    foreach (["nota\x7F", "nota\u{009B}", "nota\u{0085}", "nota\x1B"] as $note) {
        [$exit, $stdout, $stderr] = cli(['note', 'cv-new', '--stdin'], $note);
        expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, $note)
            && file_get_contents($database) === $before, 'reject note controls without changing catalog');
    }
    $safe = "Observação fictícia ☀️\nSegunda linha\tcom tabulação";
    expectCli(cli(['note', 'cv-new', '--stdin'], $safe)[0] === 0
        && cli(['note', 'cv-new'])[1] === $safe, 'notes preserve valid UTF-8, newline and tab');
    $validFixture = file_get_contents($database);
    $damaged = json_decode($validFixture, true, flags: JSON_THROW_ON_ERROR);
    $damaged['applications'][1]['empresa'] = "Fictícia\u{009B}";
    $damaged = json_encode($damaged, JSON_THROW_ON_ERROR);
    file_put_contents($database, $damaged);
    [$exit, $stdout, $stderr] = cli(['list']);
    expectCli($exit === 2 && $stdout === '' && !str_contains($stderr, 'Fictícia')
        && file_get_contents($database) === $damaged, 'reject preexisting controls without exposing or rewriting them');
    file_put_contents($database, $validFixture);

    echo "CLI: {$GLOBALS['cliCheckCount']} checks passed.\n";
} finally {
    @unlink($database . ".lock");
    @unlink($database);
    @rmdir($folder);
}

