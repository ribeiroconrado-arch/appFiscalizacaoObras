<?php

/**
 * O mapa não pode cair porque a área do bairro não pôde ser guardada
 * (AreaOficial::areasDoBairro). Em 24/12/2026 dois pedidos do mesmo bairro
 * disputaram a gravação, e o que perdeu devolveu erro em vez dos lotes.
 * Aqui uma segunda conexão segura a chave, como o outro pedido fazia.
 */

use App\Cadastro\AreaOficial;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }

config(['cache.default' => 'database', 'database.connections.outra' => config('database.connections.' . config('database.default'))]);
$imovel = DB::table('cadastro_externo_imoveis')->whereNotNull('area_terreno_m2')->where('area_terreno_m2', '>', 0)->whereRaw('LENGTH(inscricao) >= 15')->first();
if (! $imovel) { throw new RuntimeException('Sem cadastro local para o teste.'); }
$lote = (object) ['bairro' => '', 'quadra' => null, 'numero_lote' => null, 'desmembramento' => null, 'inscricao_imobiliaria' => $imovel->inscricao, 'inscricao_montada' => null];
$insc = App\Support\InscricaoImobiliaria::normalizar($imovel->inscricao);
$chave = 'cadastro:areas-por-inscricao:' . (ltrim(substr($insc, 2, 3), '0') ?: '0');
$area = (float) $imovel->area_terreno_m2;

Cache::forget($chave);
DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
$outra = DB::connection('outra');
$outra->beginTransaction();
try {
    $outra->table('cache')->insert(['key' => config('cache.prefix') . $chave, 'value' => serialize([]), 'expiration' => time() + 60]);

    $perdeu = false;
    try { Cache::put($chave, [], 60); } catch (QueryException) { $perdeu = true; }
    confere($perdeu, 'a disputa é real: guardar falha');
    confere((new AreaOficial)->doCadastro($lote) === $area, 'mesmo assim a área sai certa');

    // Dentro de transação o banco pode ter desfeito o que veio antes: aí o erro tem de aparecer.
    $avisou = false;
    DB::beginTransaction();
    try { (new AreaOficial)->doCadastro($lote); } catch (QueryException) { $avisou = true; } finally { DB::rollBack(); }
    confere($avisou, 'no meio de uma gravação, o erro não é escondido');
} finally {
    $outra->rollBack();
}
confere((new AreaOficial)->doCadastro($lote) === $area && is_array(Cache::get($chave)), 'sem disputa, guarda como antes');
Cache::put($chave, [$insc => 123.0], 60);
confere((new AreaOficial)->doCadastro($lote) === 123.0, 'e lê o que está guardado');
Cache::forget($chave);
echo "\n{$ok} conferências.\n";
