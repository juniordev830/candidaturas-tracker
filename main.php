<?php
declare(strict_types=1);
const STEPS=['enviada'=>['triagem','rejeitada','retirada'],'triagem'=>['entrevista','rejeitada','retirada'],'entrevista'=>['proposta','rejeitada','retirada'],'proposta'=>['contratada','retirada'],'contratada'=>[],'rejeitada'=>[],'retirada'=>[]];
function transition(array $record,string $next,string $date): array {
    if (!isset(STEPS[$record['etapa']??'']) || !in_array($next,STEPS[$record['etapa']],true)) throw new InvalidArgumentException('Transição de etapa inválida');
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if (!$parsed || $parsed->format('Y-m-d')!==$date) throw new InvalidArgumentException('Data inválida');
    $history=$record['historico']??[];
    if ($history && $date<$history[count($history)-1]['data']) throw new InvalidArgumentException('Data anterior ao último evento');
    $history[]=['de'=>$record['etapa'],'para'=>$next,'data'=>$date];
    $record['etapa']=$next; $record['historico']=$history; return $record;
}
// Legacy input/output intentionally remain separate from the multi-record catalog.
function readLegacy(string $path): string {
    $info = @lstat($path);
    if ($info === false || ($info['mode'] & 0170000) !== 0100000) {
        throw new RuntimeException('Entrada precisa ser arquivo regular sem link simbólico.');
    }
    $body = @file_get_contents($path, false, null, 0, 1_000_001);
    if ($body === false || strlen($body) > 1_000_000) {
        throw new RuntimeException('Entrada indisponível ou acima de 1 MB.');
    }
    return $body;
}

/** Publish only a complete private file, without replacing an existing name. */
function publishLegacy(string $path, string $body): void {
    if (str_ends_with(strtolower(basename($path)), '.lock')) {
        throw new RuntimeException('Nome reservado à trava do catálogo.');
    }
    if (strlen($body) > 1_000_000) {
        throw new RuntimeException('Saída excede 1 MB.');
    }
    $directory = dirname($path);
    if (!is_dir($directory) || @lstat($path) !== false) {
        throw new RuntimeException('Saída precisa ser um novo arquivo em diretório existente.');
    }
    $temp = @tempnam($directory, '.gx-legacy-');
    if ($temp === false) {
        throw new RuntimeException('Não foi possível preparar a saída.');
    }
    try {
        if (realpath(dirname($temp)) !== realpath($directory) || !@chmod($temp, 0600)) {
            throw new RuntimeException('Não foi possível preparar saída privada.');
        }
        $stream = @fopen($temp, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Não foi possível abrir a saída.');
        }
        try {
            if (@fwrite($stream, $body) !== strlen($body) || !@fflush($stream) || !@fsync($stream)) {
                throw new RuntimeException('Falha de gravação.');
            }
        } finally {
            fclose($stream);
        }
        // Exclusive publication, also when another process creates the destination.
        if (!@link($temp, $path)) {
            throw new RuntimeException('Não foi possível publicar sem sobrescrever.');
        }
    } finally {
        @unlink($temp);
    }
}

function expect(bool $ok): void { if (!$ok) throw new RuntimeException('Teste falhou'); }
try {
    if (($argv[1]??'')==='--self-test') {
        $a=['id'=>'vaga-1','etapa'=>'enviada','curriculo'=>'cv-v2.pdf'];
        $b=transition($a,'triagem','2026-01-01'); expect($b['curriculo']==='cv-v2.pdf' && count($b['historico'])===1 && $a['etapa']==='enviada');
        try { transition($a,'contratada','2026-01-01'); throw new RuntimeException('Falha'); } catch(InvalidArgumentException $e) {}
        try { transition($a,'triagem','2026-02-30'); throw new RuntimeException('Falha'); } catch(InvalidArgumentException $e) {}
        echo "3 cenários OK\n"; exit(0);
    }
    if (count($argv)!==5) throw new InvalidArgumentException('Uso: php main.php candidatura.json NOVA_ETAPA DATA saida.json');
    $text=readLegacy($argv[1]);
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    $data=json_decode($text,true,128,JSON_THROW_ON_ERROR); if (!is_array($data)) throw new InvalidArgumentException('Esperado objeto');
    $out=json_encode(transition($data,$argv[2],$argv[3]),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    publishLegacy($argv[4], $out);
    echo "Novo arquivo gerado; entrada preservada.\n";
} catch(Throwable $e) { fwrite(STDERR,"Erro: {$e->getMessage()}\n"); exit(2); }
