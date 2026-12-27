<?php
use GX\Applications\Applications;
use GX\Applications\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

function applicationSummaryFields(array $record): array
{
    return array_intersect_key($record, array_flip([
        'id', 'empresa', 'cargo', 'origem', 'etapa', 'data_envio', 'historico',
    ]));
}

/**
 * Parse the original form-encoded query instead of PHP's normalized bag.
 * PHP can collapse repeated names, remove bracket suffixes or replace
 * spaces/dots before the route sees them. Reject ambiguous filters before
 * reading the catalogue; never include raw names or values in diagnostics.
 * Only '&' separates parameters; percent-encoded separators remain values.
 */
function applicationQuery(Request $request, array $allowed): array|\Illuminate\Http\JsonResponse
{
    $raw = $request->server->get('QUERY_STRING', '');
    $invalid = static fn () => response()->json(['error' => 'Parâmetros de consulta inválidos.'], 422);
    if (!is_string($raw) || strlen($raw) > 4096) {
        return $invalid();
    }
    if ($raw === '') {
        return [];
    }
    $query = [];
    foreach (explode('&', $raw) as $parameter) {
        $parts = explode('=', $parameter, 2);
        if (count($parts) !== 2 || preg_match('/%(?![0-9A-Fa-f]{2})/', $parameter)) {
            return $invalid();
        }
        $name = urldecode($parts[0]);
        if (!in_array($name, $allowed, true) || array_key_exists($name, $query)) {
            return $invalid();
        }
        $query[$name] = urldecode($parts[1]);
    }
    return $query;
}

function readApplicationsRegistry()
{
    try {
        return Storage::load();
    } catch (Throwable $error) {
        report($error);
        return response()->json(['error' => 'Não foi possível ler o catálogo local.'], 500);
    }
}

Route::get('/applications', function (Request $request) {
    $parameters = applicationQuery($request, ['stage', 'q', 'limit', 'offset']);
    if ($parameters instanceof \Illuminate\Http\JsonResponse) {
        return $parameters;
    }
    $stage = $parameters['stage'] ?? 'all';
    $query = $parameters['q'] ?? '';
    $limitRaw = $parameters['limit'] ?? '20';
    $offsetRaw = $parameters['offset'] ?? '0';

    if (!is_string($stage) || !is_string($query) ||
        !is_string($limitRaw) || !is_string($offsetRaw)) {
        return response()->json(['error' => 'Filtros devem ser valores simples.'], 422);
    }

    $limit = filter_var($limitRaw, FILTER_VALIDATE_INT);
    $offset = filter_var($offsetRaw, FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 100 ||
        $offset === false || $offset < 0 || $offset > 5000) {
        return response()->json(['error' => 'Paginação inválida.'], 422);
    }

    $registry = readApplicationsRegistry();
    if ($registry instanceof \Illuminate\Http\JsonResponse) {
        return $registry;
    }

    try {
        $items = Applications::filter($registry, $stage, $query);
    } catch (InvalidArgumentException $error) {
        return response()->json(['error' => $error->getMessage()], 422);
    }

    $total = count($items);
    $next = $offset + $limit < $total ? $offset + $limit : null;
    return response()->json([
        'total' => $total,
        'pagination' => ['limit' => $limit, 'offset' => $offset, 'next_offset' => $next],
        'items' => array_map('applicationSummaryFields', array_slice($items, $offset, $limit)),
    ]);
});

Route::get('/applications/summary', function (Request $request) {
    $parameters = applicationQuery($request, []);
    if ($parameters instanceof \Illuminate\Http\JsonResponse) {
        return $parameters;
    }
    $registry = readApplicationsRegistry();
    if ($registry instanceof \Illuminate\Http\JsonResponse) {
        return $registry;
    }
    return response()->json(Applications::summary($registry));
});

Route::get('/applications/follow-ups', function (Request $request) {
    $parameters = applicationQuery($request, ['date', 'days', 'limit']);
    if ($parameters instanceof \Illuminate\Http\JsonResponse) {
        return $parameters;
    }
    $date = $parameters['date'] ?? now()->toDateString();
    $daysRaw = $parameters['days'] ?? '14';
    $limitRaw = $parameters['limit'] ?? '20';
    if (!is_string($date) || !is_string($daysRaw) || !is_string($limitRaw)) {
        return response()->json(['error' => 'Parâmetros devem ser valores simples.'], 422);
    }
    $days = filter_var($daysRaw, FILTER_VALIDATE_INT);
    $limit = filter_var($limitRaw, FILTER_VALIDATE_INT);
    if ($days === false || $limit === false) {
        return response()->json(['error' => 'days e limit devem ser inteiros.'], 422);
    }
    $registry = readApplicationsRegistry();
    if ($registry instanceof \Illuminate\Http\JsonResponse) {
        return $registry;
    }
    try {
        return response()->json([
            'date' => $date,
            'items' => Applications::followUps($registry, $date, $days, $limit),
        ]);
    } catch (InvalidArgumentException $error) {
        return response()->json(['error' => $error->getMessage()], 422);
    }
});

Route::get('/applications/overdue', function (Request $request) {
    $parameters = applicationQuery($request, ['date', 'days', 'resumo']);
    if ($parameters instanceof \Illuminate\Http\JsonResponse) {
        return $parameters;
    }
    $date = $parameters['date'] ?? now()->toDateString();
    $daysRaw = $parameters['days'] ?? '14';
    $summary = $parameters['resumo'] ?? '0';
    if (!in_array($summary, ['0', '1'], true)) {
        return response()->json(['error' => 'resumo deve ser 0 ou 1.'], 422);
    }
    if (!is_string($date) || !is_string($daysRaw)) {
        return response()->json(['error' => 'Parâmetros devem ser valores simples.'], 422);
    }
    $days = filter_var($daysRaw, FILTER_VALIDATE_INT);
    if ($days === false) {
        return response()->json(['error' => 'days deve ser inteiro.'], 422);
    }
    $registry = readApplicationsRegistry();
    if ($registry instanceof \Illuminate\Http\JsonResponse) {
        return $registry;
    }
    try {
        $items = Applications::overdue($registry, $date, $days);
        if ($summary === '1') {
            $counts = [];
            foreach ($items as $item) {
                $stage = $item['etapa'];
                $counts[$stage] = ($counts[$stage] ?? 0) + 1;
            }
            ksort($counts);
            return response()->json(['date' => $date, 'total' => count($items), 'por_etapa' => (object) $counts]);
        }
        return response()->json([
            'date' => $date,
            'items' => array_map('applicationSummaryFields', $items),
        ]);
    } catch (InvalidArgumentException $error) {
        return response()->json(['error' => $error->getMessage()], 422);
    }
});

Route::get('/applications/{id}', function (Request $request, string $id) {
    $parameters = applicationQuery($request, []);
    if ($parameters instanceof \Illuminate\Http\JsonResponse) {
        return $parameters;
    }
    $registry = readApplicationsRegistry();
    if ($registry instanceof \Illuminate\Http\JsonResponse) {
        return $registry;
    }
    foreach ($registry as $record) {
        if ($record['id'] === $id) {
            return response()->json(applicationSummaryFields($record));
        }
    }
    return response()->json(['error' => 'Candidatura não encontrada.'], 404);
});
