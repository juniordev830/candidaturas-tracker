<?php
declare(strict_types=1);
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

putenv('CACHE_STORE=array');
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
set_exception_handler(function (Throwable $error): void { fwrite(STDERR, (string) $error); exit(1); });
$checks = 0;
function http(string $method, string $uri, int $status, ?string $body = null, ?callable $verify = null, array $server = []) {
    global $kernel, $checks;
    $request = Request::create($uri, $method, [], [], [], $server + ['HTTP_ACCEPT'=>'application/json', 'CONTENT_TYPE'=>'application/json'], $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($response->getStatusCode() !== $status || ($verify && !$verify($response))) {
        throw new RuntimeException("$method $uri: expected $status, got ".$response->getStatusCode().' '.$response->getContent());
    }
    $checks++;
    return $response;
}
function payload($response): array { return json_decode($response->getContent(), true, 64, JSON_THROW_ON_ERROR); }

use GX\Applications\Applications;
use GX\Applications\Storage;
$fixture = tempnam(sys_get_temp_dir(),'api-access-');
putenv('GX_APPLICATIONS_FILE='.$fixture);
$kernel->bootstrap();
$token = bin2hex(random_bytes(32));
$app['config']->set('api.token',null);
http('GET','/api/applications',503);
$app['config']->set('api.token',$token);
http('GET','/api/applications',401);
http('GET','/api/applications/summary',401,null,null,['HTTP_AUTHORIZATION'=>'Bearer wrong']);
try {
    Storage::save([Applications::create('private-1','Empresa Fictícia','PHP','2026-11-01', 'site', 123456, 'segredo pessoal', 'private-resume-v2')]);
    $auth = ['HTTP_AUTHORIZATION'=>'Bearer '.$token];
    foreach (['prefix Bearer '.$token, 'Basic abc, Bearer '.$token, 'Bearer '.$token.', extra', 'Bearer '.$token.' Bearer '.$token] as $malformed) {
        http('GET','/api/applications',401,null,null,['HTTP_AUTHORIZATION'=>$malformed]);
    }
    http('GET','/api/applications',200,null,null,['HTTP_AUTHORIZATION'=>'bEaReR '.$token]);
    $duplicate = Request::create('/api/applications','GET',[],[],[],['HTTP_ACCEPT'=>'application/json']);
    $duplicate->headers->set('Authorization', ['Bearer '.$token, 'Bearer '.$token]);
    $response = $kernel->handle($duplicate);
    $kernel->terminate($duplicate, $response);
    if ($response->getStatusCode() !== 401) throw new RuntimeException('Cabeçalho Authorization múltiplo aceito.');
    $checks++;

    foreach (['/api/applications','/api/applications/private-1','/api/applications/overdue?date=2026-11-28','/api/applications/follow-ups?date=2026-11-28'] as $uri) {
        http('GET',$uri,200,null,fn ($r) => !str_contains($r->getContent(),'segredo pessoal') && !str_contains($r->getContent(),'salario_centavos') && !str_contains($r->getContent(),'notas') && !str_contains($r->getContent(),'private-resume-v2') && !str_contains($r->getContent(),'versao_curriculo'),$auth);
    }
    foreach (['limit=0','offset=-1','limit[]=1','days[]=14'] as $query) {
        $path = str_starts_with($query,'days') ? '/api/applications/overdue?' : '/api/applications?';
        http('GET',$path.$query,422,null,null,$auth);
    }
    $before = file_get_contents($fixture);
    foreach (['overdue', 'follow-ups'] as $endpoint) {
        http('GET', '/api/applications/'.$endpoint.'?date=2026-11-28%00PRIVATE-FIXTURE', 422, null,
            fn ($r) => payload($r) === ['error'=>'Data inválida: use AAAA-MM-DD.'], $auth);
    }
    if (file_get_contents($fixture) !== $before) throw new RuntimeException('Data inválida alterou catálogo.');

    // Query syntax must be checked before reading the catalogue; PHP's
    // parsed query bag can silently discard duplicates and normalize names.
    $invalidQueries = [
        '/api/applications?stag=triagem',
        '/api/applications?stage=triagem&stage=all',
        '/api/applications?stage=triagem&%73tage=all',
        '/api/applications?%20stage=enviada',
        '/api/applications?stage%00=enviada',
        '/api/applications?stage[]=all',
        '/api/applications?limit=1&limit=1',
        '/api/applications?q=ficcao&obscure=PRIVATE-FIXTURE',
        '/api/applications?stage=enviada&&q=Fict%C3%ADcia',
        '/api/applications?stage',
        '/api/applications?q=%ZZ',
        '/api/applications?stage=enviada&st.age=all',
        '/api/applications?limit%5B0%5D=1',
        '/api/applications?q='.str_repeat('a', 4095),
        '/api/applications/summary?stage=enviada',
        '/api/applications/private-1?q=Fict%C3%ADcia',
        '/api/applications/follow-ups?date=2026-11-28&days=14&days=1',
        '/api/applications/overdue?date=2026-11-28&resum=1',
        '/api/applications/overdue?resumo=1&resumo=0',
    ];
    foreach ($invalidQueries as $uri) {
        http('GET', $uri, 422, null, fn ($r) =>
            payload($r) === ['error'=>'Parâmetros de consulta inválidos.'] &&
            str_contains($r->headers->get('Cache-Control'), 'no-store'), $auth);
    }
    file_put_contents($fixture, 'synthetic-invalid-catalogue');
    foreach ($invalidQueries as $uri) {
        // No catalogue parsing should take precedence over the invalid query.
        http('GET', $uri, 422, null, fn ($r) =>
            payload($r) === ['error'=>'Parâmetros de consulta inválidos.'], $auth);
    }
    if (file_get_contents($fixture) !== 'synthetic-invalid-catalogue') throw new RuntimeException('Catálogo inválido foi alterado.');
    file_put_contents($fixture, $before);
    Cache::store('array')->flush();
    http('GET','/api/applications?%73tage=enviada&q=Empresa+Fict%C3%ADcia',200,null,
        fn ($r) => payload($r)['total'] === 1,$auth);
    http('GET','/api/applications?stage=triagem&q=Empresa%20Fict%C3%ADcia',200,null,
        fn ($r) => payload($r)['total'] === 0,$auth);
    http('GET','/api/applications?q=Fict%C3%ADcia%26stage%3Dtriagem',200,null,
        fn ($r) => payload($r)['total'] === 0,$auth);
    http('GET','/api/applications?q=',200,null,
        fn ($r) => payload($r)['total'] === 1,$auth);
    http('GET','/api/applications?q=%09PRIVATE-FIXTURE',422,null,
        fn ($r) => payload($r) === ['error'=>'Consulta contém caracteres inválidos.'],$auth);
    http('GET','/api/applications?q=PRIVATE%09FIXTURE',422,null,
        fn ($r) => payload($r) === ['error'=>'Consulta contém caracteres inválidos.'],$auth);
    if (file_get_contents($fixture) !== $before) throw new RuntimeException('A consulta alterou a fonte.');
    http('GET','/api/applications/overdue?date=2026-11-28&resumo=1',200,null,
        fn ($r) => payload($r) === ['date'=>'2026-11-28','total'=>1,'por_etapa'=>['enviada'=>1]],$auth);
    http('GET','/api/applications/overdue?date=2026-11-01&resumo=1',200,null,
        fn ($r) => payload($r)['total'] === 0 && str_contains($r->getContent(), '"por_etapa":{}'),$auth);
    http('GET','/api/applications/overdue?date=2026-11-28&resumo=0',200,null,
        fn ($r) => count(payload($r)['items']) === 1,$auth);
    http('GET','/api/applications/overdue?resumo=sim',422,null,null,$auth);
    http('GET','/api/applications/overdue?resumo[]=1',422,null,null,$auth);
    if (file_get_contents($fixture) !== $before) throw new RuntimeException('O resumo alterou a fonte.');
    foreach (["\u{200B}", "PRIVATE-FIXTURE\u{202E}", "PRIVATE-FIXTURE\u{2028}"] as $label) {
        $invalid = json_decode($before, true, flags: JSON_THROW_ON_ERROR);
        $invalid['applications'][0]['empresa'] = $label;
        $badBytes = json_encode($invalid, JSON_THROW_ON_ERROR);
        file_put_contents($fixture, $badBytes);
        http('GET','/api/applications',500,null,fn ($r) =>
            payload($r) === ['error'=>'Não foi possível ler o catálogo local.'],$auth);
        if (file_get_contents($fixture) !== $badBytes) throw new RuntimeException('Catálogo inválido foi alterado.');
    }
    $ambiguous = '{"version":2,"version":1,"applications":[],"metadata":{"private":"nota fictícia"}}';
    file_put_contents($fixture, $ambiguous);
    http('GET','/api/applications',500,null,fn ($r) => payload($r) === ['error'=>'Não foi possível ler o catálogo local.'],$auth);
    if (file_get_contents($fixture) !== $ambiguous) throw new RuntimeException('O catálogo ambíguo foi alterado.');
    file_put_contents($fixture,'broken');
    http('GET','/api/applications',500,null,fn ($r) => payload($r) === ['error'=>'Não foi possível ler o catálogo local.'],$auth);
    Cache::store('array')->flush();
    for ($i=0;$i<60;$i++) http('GET','/api/applications',401);
    http('GET','/api/applications',429);
    http('GET','/up',200);
    http('PUT','/storage/probe',404);
    echo "API regression checks passed: $checks\n";
} finally { unlink($fixture); putenv('GX_APPLICATIONS_FILE'); }
