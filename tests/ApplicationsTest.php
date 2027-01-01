<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Applications.php';
require_once dirname(__DIR__) . '/src/Storage.php';
require_once dirname(__DIR__) . '/src/CsvExporter.php';

use GX\Applications\Applications;
use GX\Applications\Storage;
use GX\Applications\CsvExporter;

$count = 0;

function ok(bool $value, string $description): void
{
    global $count;
    $count++;
    if (!$value) {
        throw new RuntimeException('Teste falhou: ' . $description);
    }
}

function fails(callable $action, string $description): void
{
    global $count;
    $count++;
    try {
        $action();
    } catch (InvalidArgumentException | RuntimeException | TypeError $error) {
        return;
    }
    throw new RuntimeException('Erro não lançado: ' . $description);
}

function example(string $id = 'vaga-1', string $date = '2026-10-01'): array
{
    return Applications::create(
        $id, 'Empresa Fictícia', 'Desenvolvedor Junior', $date,
        'portal', 250000, 'Registro fictício'
    );
}

$initial = example();
ok($initial['etapa'] === 'enviada', 'initial stage');
ok($initial['historico'] === [], 'no events');
ok($initial['salario_centavos'] === 250000, 'salary cents');
ok(Applications::validate($initial) === $initial, 'validated same record');
ok(Applications::day('2024-02-29') === '2024-02-29', 'leap year');
fails(static fn() => Applications::day('2026-02-29'), 'invalid leap day');
fails(static fn() => Applications::day('2026-2-1'), 'date format');
// Malformed dates must be ordinary domain errors, not parser ValueErrors.
foreach (["2026-10-01\0PRIVATE-FIXTURE", "2026-10-01\n", "２０２６-10-01"] as $invalidDate) {
    try {
        Applications::day($invalidDate);
        ok(false, 'malformed date rejected');
    } catch (InvalidArgumentException $error) {
        ok($error->getMessage() === 'Data inválida: use AAAA-MM-DD.', 'private date diagnostic');
    }
}

fails(static fn() => Applications::create('bad id', 'X', 'Dev', '2026-10-01'), 'bad id');
fails(static fn() => Applications::create('x', ' ', 'Dev', '2026-10-01'), 'empty company');
fails(static fn() => Applications::create('x', 'X', 'Dev', '2026-10-01', 'portal', -1), 'negative salary');
fails(static fn() => Applications::create('x', "Bad\nCompany", 'Dev', '2026-10-01'), 'controls');

// Invalid UTF-8 must be rejected before JSON serialization.
fails(static fn() => Applications::create('utf8-a', chr(0xFF), 'Dev', '2026-10-01'),
    'malformed UTF-8 in company');
fails(static fn() => Applications::create('utf8-b', 'Empresa', 'Dev', '2026-10-01',
    'portal', null, chr(0xC3) . chr(0x28)),
    'malformed UTF-8 in notes');
$unicode = Applications::create('unicode-ok', 'São José', 'Engenheira', '2026-10-01',
    'portal', null, 'Observação válida');
ok(Applications::validate($unicode) === $unicode, 'valid accented UTF-8 survives validation');


// Real labels must remain recognizable in CLI/CSV views.
foreach (["\u{200B}", "\u{0301}\u{FE0F}", " \u{200D} ",
    "Fictício\u{202E}", "Fictício\u{2028}", "Fictício\u{2029}", "Fictício\u{2066}"] as $bad) {
    fails(static fn() => Applications::create('x', $bad, 'Cargo', '2026-10-01'), 'invalid company label');
    fails(static fn() => Applications::create('x', 'Empresa', $bad, '2026-10-01'), 'invalid role label');
    fails(static fn() => Applications::create('x', 'Empresa', 'Cargo', '2026-10-01', $bad), 'invalid source label');
}
foreach (["A\u{0301}", "العربية", "👩‍💻", "123", "¡!"] as $label) {
    $entry = Applications::create('unicode-label', $label, $label, '2026-10-01', $label);
    ok(Applications::validate($entry) === $entry, 'valid graphic Unicode label roundtrip');
}

// Historical snapshot is based on recorded events, including same-day transitions.
$historic = Applications::advance(Applications::advance(example('history', '2026-12-30'),
    'triagem', '2026-12-31'), 'entrevista', '2026-12-31');
$future = example('future', '2027-01-01');
$before = Applications::summaryAsOf([$historic, $future], '2026-12-30');
ok($before['total'] === 1 && $before['por_etapa']['enviada'] === 1, 'snapshot before transitions');
$on = Applications::summaryAsOf([$historic, $future], '2026-12-31');
ok($on['total'] === 1 && $on['por_etapa']['entrevista'] === 1 && $on['por_etapa']['triagem'] === 0,
    'same-day transitions use last recorded stage');
ok(Applications::summaryAsOf([$historic, $future], '2027-01-01') === Applications::summary([$historic, $future]),
    'snapshot after all events matches current summary');
ok(Applications::summaryAsOf([$historic], '2026-12-29')['total'] === 0, 'before all submissions');
fails(static fn() => Applications::summaryAsOf([$historic], '2026-02-30'), 'invalid date');
$badFuture = $future;
$badFuture['etapa'] = 'contratada';
fails(static fn() => Applications::summaryAsOf([$historic, $badFuture], '2026-12-31'),
    'validates entire registry including excluded records');

// Validate strict state-machine transitions without changing originals.
$screening = Applications::advance($initial, 'triagem', '2026-10-02');
ok($screening['etapa'] === 'triagem', 'first step');
ok($initial['etapa'] === 'enviada', 'immutable previous record');
ok(count($screening['historico']) === 1, 'one history event');
$interview = Applications::advance($screening, 'entrevista', '2026-10-03');
$offer = Applications::advance($interview, 'proposta', '2026-10-04');
$hired = Applications::advance($offer, 'contratada', '2026-10-05');
ok($hired['etapa'] === 'contratada', 'hired stage');
ok(count($hired['historico']) === 4, 'four events');
ok(Applications::validate($hired) === $hired, 'valid roundtrip');
fails(static fn() => Applications::advance($initial, 'contratada', '2026-10-02'), 'invalid jump');
fails(static fn() => Applications::advance($screening, 'proposta', '2026-10-03'), 'invalid jump 2');
fails(static fn() => Applications::advance($screening, 'entrevista', '2026-10-01'), 'backdated event');
fails(static fn() => Applications::advance($hired, 'retirada', '2026-10-06'), 'terminal stage');
fails(static fn() => Applications::validate([
    ...$hired, 'etapa' => 'triagem',
]), 'invalid final stage');
fails(static fn() => Applications::validate([
    ...$hired, 'unexpected' => 'value',
]), 'unknown field');
fails(static fn() => Applications::validate([
    ...$hired, 'historico' => [
        ['de' => 'enviada', 'para' => 'contratada', 'data' => '2026-10-02']
    ],
]), 'invalid history');

// Registry, duplicate prevention, search and lifecycle updates.
$records = Applications::add([], $initial);
ok(count($records) === 1, 'registry insertion');
fails(static fn() => Applications::add($records, $initial), 'duplicate ID');
$records = Applications::add($records, example('vaga-2', '2026-10-08'));
ok(count($records) === 2, 'second record');
$updated = Applications::advanceById($records, 'vaga-2', 'triagem', '2026-10-09');
ok($updated[1]['etapa'] === 'triagem', 'transition by ID');
ok($records[1]['etapa'] === 'enviada', 'immutable registry');
fails(static fn() => Applications::advanceById($records, 'missing', 'triagem', '2026-10-09'), 'missing ID');
ok(count(Applications::filter($updated, 'triagem')) === 1, 'filter stage');
ok(count(Applications::filter($updated, 'all', 'desenvolvedor')) === 2, 'filter job');
ok(count(Applications::filter($updated, 'all', 'vaga-2')) === 1, 'filter ID');

// Regression: accented uppercase letters must match lowercase search terms.
$accented = Applications::create(
    'vaga-acentos', 'ÁGUA E AÇÃO', 'TÉCNICO DE MANUTENÇÃO', '2026-10-10'
);
ok(count(Applications::filter([$accented], 'all', 'água')) === 1,
    'uppercase accented company matches lowercase search');
ok(count(Applications::filter([$accented], 'all', 'ação')) === 1,
    'uppercase accented company with tilde matches lowercase search');
ok(count(Applications::filter([$accented], 'all', 'técnico')) === 1,
    'uppercase accented role matches lowercase search');
ok(Applications::filter([$accented], 'all', 'AGUA') === [],
    'search still distinguishes accented and unaccented terms');

ok(Applications::filter($updated)[0]['id'] === 'vaga-2', 'newest first');
fails(static fn() => Applications::filter($updated, 'unknown'), 'unknown stage');
// Search input must be validated before trim can turn a control-only query into all records.
foreach (["\t", "\n", "\r", "\x00", "\x1B", "\x7F", "\u{0085}", "\u{2028}", "\u{2029}", "\xFF"] as $invalidQuery) {
    fails(static fn() => Applications::filter($updated, 'all', $invalidQuery), 'invalid raw search rejected');
}
ok(Applications::filter($updated, 'all', '   ') === Applications::filter($updated), 'space-only search is still unfiltered');
ok(Applications::filter($updated, 'all', '  vaga-2  ') === Applications::filter($updated, 'all', 'vaga-2'), 'ordinary padded query preserved');


$removed = Applications::remove($updated, 'vaga-1');
ok(count($removed) === 1, 'remove selected application');
ok(count($updated) === 2, 'do not mutate list');
fails(static fn() => Applications::remove($updated, 'missing'), 'remove unknown');

$secondScreening = Applications::advance(example('vaga-2'), 'triagem', '2026-10-02');
$report = Applications::summary([$hired, $secondScreening]);
ok($report['total'] === 2, 'total summary');
ok($report['ativas'] === 1 && $report['encerradas'] === 1, 'status partition');
ok($report['por_etapa']['contratada'] === 1, 'hired count');

$thirdInitial = example('vaga-3');
$due = Applications::overdue([$thirdInitial, $hired, $secondScreening], '2026-11-01', 14);
ok(count($due) === 2, 'only active, stale applications');
ok(count(Applications::overdue([$initial], '2026-10-05', 14)) === 0, 'not due before interval');
fails(static fn() => Applications::overdue([$initial], '2026-11-01', 0), 'bad due interval');
$aggregate = Applications::overdueSummary([$thirdInitial, $hired, $secondScreening], '2026-11-01', 14);
ok($aggregate['total'] === 2 && (array) $aggregate['por_etapa'] === ['enviada' => 1, 'triagem' => 1],
    'aggregate omits closed items and includes stages only');
ok(Applications::overdueSummary([$initial], '2026-10-15', 14)['total'] === 1, 'aggregate includes threshold');
ok(Applications::overdueSummary([$initial], '2026-09-30', 14)['total'] === 0, 'aggregate excludes future');


// Follow-ups rank only active applications without modifying the registry.
$followUps = Applications::followUps(
    [$thirdInitial, $hired, $secondScreening], '2026-11-01', 14
);
ok(array_column($followUps, 'id') === ['vaga-3', 'vaga-2'], 'follow-ups rank oldest first');
ok($followUps[0]['ultima_atualizacao'] === '2026-10-01', 'follow-up last date');
ok($followUps[0]['dias_sem_atualizacao'] === 31, 'follow-up days inactive');
ok(count(Applications::followUps([$initial], '2026-10-05', 14)) === 0, 'recent application hidden');
ok(count(Applications::followUps([$thirdInitial, $secondScreening], '2026-11-01', 14, 1)) === 1,
    'follow-up limit');
fails(static fn() => Applications::followUps([$initial], '2026-11-01', 0), 'bad follow-up days');
fails(static fn() => Applications::followUps([$initial], '2026-11-01', 14, 0), 'bad follow-up limit');

// Spreadsheet export: all rows are quoted/escaped safely by fputcsv.
$malicious = Applications::create(
    'candidate-9', '=SUM(A1:A2)', 'QA, backend', '2026-10-01'
);
$csv = CsvExporter::export([$malicious, $screening]);
ok(str_contains($csv, 'empresa,cargo'), 'CSV heading');
ok(str_contains($csv, "'=SUM(A1:A2)"), 'CSV formula prefix');
ok(str_contains($csv, '"QA, backend"'), 'CSV embedded comma');
ok(substr_count($csv, "\n") === 3, 'CSV row count');

// Unicode whitespace/format characters must not bypass CSV formula protection.
foreach (["\u{00A0}", "\u{2003}", "\u{200B}", "\u{FEFF}"] as $prefix) {
    $unicodeFormula = Applications::create(
        'candidate-unicode', $prefix . '=SUM(1,1)', 'QA', '2026-10-01'
    );
    $unicodeCsv = CsvExporter::export([$unicodeFormula]);
    ok(str_contains($unicodeCsv, "'" . $prefix . '=SUM(1,1)'),
        'CSV neutralizes formula after Unicode whitespace or format character');
}
$ordinaryCsv = CsvExporter::export([
    Applications::create('candidate-safe', 'Empresa Segura', 'QA', '2026-10-01')
]);
ok(str_contains($ordinaryCsv, 'Empresa Segura') &&
   !str_contains($ordinaryCsv, "'Empresa Segura"),
   'ordinary CSV cells remain unchanged');

ok(substr_count(CsvExporter::export([]), "\n") === 1, 'empty CSV has header');

// Private, atomic JSON snapshots.
$folder = sys_get_temp_dir() . '/gx-app-tests-' . bin2hex(random_bytes(6));
if (!mkdir($folder, 0700, true)) {
    throw new RuntimeException('Cannot create temporary test folder');
}
$file = $folder . '/private/candidaturas.json';
try {
    ok(Storage::load($file) === [], 'missing catalog is empty');
    ok(Storage::save([$screening], $file) === 1, 'one record saved');
    ok(Storage::load($file) === [$screening], 'read after write');
    $original = file_get_contents($file);
    fails(static fn() => Storage::save([$screening, $screening], $file), 'duplicate store');
    ok(file_get_contents($file) === $original, 'failed save preserves original');
    file_put_contents($file, '{invalid');
    fails(static fn() => Storage::load($file), 'invalid JSON rejected');
    file_put_contents($file, '{"version":2,"applications":[]}');
    fails(static fn() => Storage::load($file), 'unknown version rejected');
    file_put_contents($file, str_repeat('x', 1_000_001));
    fails(static fn() => Storage::load($file), 'oversized JSON rejected');
} finally {
    @unlink($file);
    @rmdir(dirname($file));
    @rmdir($folder);
}

// Changes by another writer outside the common lock must not be overwritten.
$folder = sys_get_temp_dir() . '/gx-app-snapshot-' . bin2hex(random_bytes(6));
mkdir($folder, 0700);
$file = $folder . '/catalog.json';
try {
    foreach (['changed', 'removed', 'created'] as $scenario) {
        if ($scenario !== 'created') {
            Storage::save([$screening], $file);
        }
        $external = json_encode(['version' => 1, 'applications' => [example('external')]], JSON_THROW_ON_ERROR);
        fails(static function () use ($file, $scenario, $external): void {
            Storage::update(static function (array $records) use ($file, $scenario, $external): array {
                if ($scenario === 'removed') {
                    unlink($file);
                } else {
                    file_put_contents($file, $external);
                }
                return [...$records, example('new-record')];
            }, $file);
        }, 'update rejects externally ' . $scenario . ' catalog');
        ok($scenario === 'removed' ? !file_exists($file) : file_get_contents($file) === $external,
            'external ' . $scenario . ' catalog remains intact');
        ok(glob($folder . '/.gx-app-*') === [], 'no temporary file left');
        if (file_exists($file)) {
            unlink($file);
        }
    }
} finally {
    @unlink($file);
    @unlink($file . '.lock');
    @rmdir($folder);
}

// Object key ordering in JSON is not semantically meaningful.
$ordered = Applications::advance(example('reordered-history'), 'triagem', '2026-10-02');
$ordered['historico'][0] = ['data' => '2026-10-02', 'para' => 'triagem', 'de' => 'enviada'];
ok(Applications::validate($ordered)['etapa'] === 'triagem',
    'reordered history object keys are accepted');
$ordered['historico'][0]['unknown'] = true;
fails(static fn() => Applications::validate($ordered), 'extra history keys still rejected');




// A registry must be a JSON-style list, never an arbitrary associative map.
fails(static fn() => Applications::validateRegistry(['vaga-1' => example()]), 'associative application map rejected');
ok(Applications::validateRegistry([]) === [], 'empty application list accepted');

// Oldest follow-ups first, independently from input registry insertion order.
$old = example('old', '2026-09-01');
$new = example('new', '2026-10-01');
$same = example('alpha', '2026-09-01');
$overdueSorted = Applications::overdue([$new, $old, $same], '2026-11-01', 14);
ok(array_column($overdueSorted, 'id') === ['alpha', 'old', 'new'], 'overdue stable urgency order');


// Optional label is strict, backward-compatible, and independent of stage history.
$labelled = Applications::create('cv-domain', 'Empresa Teste', 'QA', '2026-10-01', resumeVersion: 'cv-v3');
ok(Applications::validate($labelled) === $labelled, 'optional label round trips');
ok(!array_key_exists('versao_curriculo', Applications::validate($initial)), 'legacy shape preserved');
ok(Applications::resumeVersion('a'.str_repeat('b', 47)) === 'a'.str_repeat('b', 47), 'maximum length');
foreach ([null, 123, [], '', ' v1', 'v1 ', 'á', 'a/b', 'https://a', 'v1.pdf', "v1\n", str_repeat('a',49)] as $invalid) {
    fails(static fn() => Applications::validate([...$labelled, 'versao_curriculo' => $invalid]), 'invalid stored metadata rejected');
}
$changed = Applications::setResumeVersion([$labelled], 'cv-domain', 'cv-v4');
ok($changed[0]['versao_curriculo'] === 'cv-v4' && $changed[0]['historico'] === [], 'replace label only');
ok(!array_key_exists('versao_curriculo', Applications::setResumeVersion($changed, 'cv-domain', null)[0]), 'clear field instead of null');
fails(static fn() => Applications::setResumeVersion([$labelled], 'unknown', 'cv-v5'), 'reject nonexistent application');
ok(!str_contains(CsvExporter::export([$labelled]), 'cv-v3'), 'CSV never exposes label');
// Submission periods are inclusive, use the current stage and validate all records.
$periodRecords = [
    example('earlier', '2026-09-30'),
    Applications::advance(example('start', '2026-10-01'), 'rejeitada', '2026-11-01'),
    example('end', '2026-10-31'),
    example('later', '2026-11-01'),
];
$period = Applications::summaryPeriod($periodRecords, '2026-10-01', '2026-10-31');
ok($period['total'] === 2 && $period['por_etapa']['rejeitada'] === 1
    && $period['ativas'] === 1 && $period['encerradas'] === 1,
    'inclusive period counts reflect current stages, not historical snapshot');
ok(Applications::summaryPeriod($periodRecords, '2026-10-31', '2026-10-31')['total'] === 1,
    'single day period');
ok(Applications::summaryPeriod($periodRecords, '2027-01-01', '2027-01-01')['total'] === 0,
    'empty period');
fails(static fn() => Applications::summaryPeriod($periodRecords, '2026-10-31', '2026-10-01'),
    'reversed period');
fails(static fn() => Applications::summaryPeriod($periodRecords, '2026-02-30', '2026-10-31'),
    'invalid period');
$corrupt = $periodRecords;
$corrupt[0]['etapa'] = 'unknown';
fails(static fn() => Applications::summaryPeriod($corrupt, '2026-10-01', '2026-10-31'),
    'records outside period still validated');
echo "Application tracker: {$count} checks passed.\n";
