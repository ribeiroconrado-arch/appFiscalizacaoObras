<?php
// Diagnóstico local, no molde de bci-backend.php: roda numa transação DESFEITA
// no fim. Cobre o endereço do cadastro gravado no lote (EnderecosGravados).
//
//   php tests/endereco-do-lote-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\EnderecosGravados;
use App\Http\Controllers\BuscaController;
use App\Http\Controllers\MapaController;
use App\Models\Lote;
use App\Models\User;
use App\Support\InscricaoImobiliaria;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }
$salvo = fn ($id) => array_values((array) DB::table('lotes')->where('id', $id)
    ->first(['endereco_logradouro', 'endereco_numero', 'endereco_bairro', 'endereco_inscricao']));

$bairro = DB::table('cadastro_bairros')->whereNotNull('nome_gis')->pluck('nome_gis');
$lotes = Lote::query()->publicados()->whereIn('bairro', $bairro)->whereNotNull('inscricao_montada')->whereNull('terreno_id')
    ->where('quadra', '<>', '')->where('numero_lote', '<>', '')->whereNull('inscricao_imobiliaria')->limit(3)->get();
if ($lotes->count() < 3) { echo "Sem lotes amarrados nesta base: nada a conferir.\n"; exit(0); }

DB::beginTransaction();
try {
    [$a, $b, $c] = $lotes->all();
    $insc = fn (Lote $l) => InscricaoImobiliaria::normalizar((new BairrosDoDesenho())->inscricaoDe($l));
    foreach ([$a, $b, $c] as $l) {
        DB::table('cadastro_externo_imoveis')->whereIn('inscricao', [$insc($l), InscricaoImobiliaria::formatar($insc($l))])->delete();
    }
    $põe = fn (string $i, array $x) => DB::table('cadastro_externo_imoveis')->insert(['inscricao' => $i, 'codigo_bairro' => '105'] + $x);
    $põe($insc($a), ['logradouro' => 'AV. TESTE', 'numero_predial' => '0457', 'nome_bairro' => 'BAIRRO DO CADASTRO']);
    $põe(InscricaoImobiliaria::formatar($insc($b)), ['logradouro' => 'RUA PONTUADA', 'numero_predial' => '0000', 'nome_bairro' => 'OUTRO BAIRRO']);

    echo "Gravar\n";
    $quando = DB::table('lotes')->where('id', $a->id)->value('updated_at');
    $e = new EnderecosGravados();
    $e->gravar([$a->id, $b->id, $c->id]);
    confere($salvo($a->id) === ['AV. TESTE', '457', 'BAIRRO DO CADASTRO', $insc($a)], 'rua, número sem zero e bairro ficam no lote');
    confere($salvo($b->id) === ['RUA PONTUADA', null, 'OUTRO BAIRRO', $insc($b)], 'acha a inscrição gravada com pontos; "0000" é sem número');
    confere($salvo($c->id) === [null, null, null, $insc($c)], 'sem imóvel no cadastro, fica vazio e conferido');
    confere(DB::table('lotes')->where('id', $a->id)->value('updated_at') === $quando, 'não mexe na data do lote');
    confere($e->gravar([$a->id, $b->id, $c->id]) === 0, 'rodar de novo não muda nada');

    echo "Acompanhar\n";
    DB::table('cadastro_externo_imoveis')->where('inscricao', $insc($a))->update(['logradouro' => 'RUA NOVA', 'numero_predial' => null]);
    $e->gravar([$a->id]);
    confere($salvo($a->id) === ['RUA NOVA', null, 'BAIRRO DO CADASTRO', $insc($a)], 'mudou no cadastro, muda no lote — sem o número da rua antiga');
    DB::table('cadastro_externo_imoveis')->where('inscricao', $insc($a))->update(['logradouro' => null]);
    $e->gravar([$a->id]);
    confere($salvo($a->id)[0] === 'RUA NOVA', 'sumiu do cadastro, fica o último endereço conhecido');

    echo "Inscrição que muda\n";
    $outra = substr($insc($b), 0, 8) . '9999999';
    DB::table('lotes')->where('id', $b->id)->update(['inscricao_imobiliaria' => $outra]);
    $lb = Lote::find($b->id);
    confere($e->doLote($lb)['logradouro'] === null, 'o endereço da inscrição antiga não é mostrado');
    confere($e->desatualizados([$lb]) === [$b->id], 'e o lote é apontado como desatualizado');
    $e->gravar([$b->id]);
    confere($salvo($b->id) === [null, null, null, $outra], 'conferido, o endereço do outro imóvel é apagado');
    $põe($outra, ['logradouro' => 'RUA DA NOVA', 'numero_predial' => '9', 'nome_bairro' => 'X']);
    $e->gravar([$b->id]);
    confere($salvo($b->id) === ['RUA DA NOVA', '9', 'X', $outra], 'e vem o da inscrição nova (a informada tem precedência)');

    echo "Telas\n";
    $u = User::where('ativo', true)->where('perfil', 'admin')->first() ?? User::where('ativo', true)->first();
    Auth::guard('web')->setUser($u);
    $ficha = json_decode($app->make(BuscaController::class)->ficha($lb)->getContent(), true);
    confere(array_key_exists('logradouro', $ficha), 'a ficha da Consulta traz o endereço');
    // O mapa confere sozinho o que está desatualizado.
    DB::table('lotes')->where('id', $b->id)->update(['endereco_logradouro' => 'VELHA', 'endereco_inscricao' => str_repeat('1', 15)]);
    $p = DB::selectOne('SELECT ST_X(ST_PointN(ST_ExteriorRing(geom), 1)) lat, ST_Y(ST_PointN(ST_ExteriorRing(geom), 1)) lon FROM lotes WHERE id = ?', [$b->id]);
    $req = Illuminate\Http\Request::create('/api/mapa/lotes', 'GET', ['bbox' => implode(',', [$p->lon - .001, $p->lat - .001, $p->lon + .001, $p->lat + .001])]);
    $req->setUserResolver(fn () => $u);
    $app->instance('request', $req);
    $mapa = json_decode($app->make(MapaController::class)->lotes($req)->getContent(), true);
    $feicao = collect($mapa['features'])->first(fn ($f) => $f['properties']['id'] === $b->id);
    confere($feicao !== null, 'o lote está na resposta do mapa');
    confere(str_contains($feicao['properties']['logradouro'] ?? '', 'DA NOVA') && $feicao['properties']['numero_predial'] === '9', 'o mapa corrige e devolve o endereço certo');
    $g = Illuminate\Http\Request::create('/api/localizacao/identificar', 'POST', ['lat' => $p->lat, 'lon' => $p->lon, 'accuracy' => 10]);
    $r = json_decode($app->make(MapaController::class)->identificar($g)->getContent(), true);
    $l = $r['lote'] ?? $r['candidatos'][0];
    confere(array_key_exists('logradouro', $l) && ! array_key_exists('endereco_inscricao', $l), 'o GPS também traz o endereço');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
}
