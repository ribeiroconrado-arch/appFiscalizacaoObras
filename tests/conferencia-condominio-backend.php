<?php
// Condomínio em que a "Área Terreno" do cadastro inclui a parte comum
// (App\Cadastro\AreaComum). Tudo roda numa transação DESFEITA no fim.
//
//   php tests/conferencia-condominio-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Cadastro\AreaComum;
use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\FonteDoCadastro;
use App\Cadastro\RetratoBci;
use App\Models\Lote;
use App\Services\ConferenciaComCadastro;
use App\Support\InscricaoImobiliaria;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $cond, string $o_que): void {
    global $ok;
    if (! $cond) { throw new RuntimeException('FALHOU: ' . $o_que); }
    $ok++;
    echo "  ok  {$o_que}\n";
}

echo "A proporção sai dos próprios lotes\n";
$F = 0.7763459;
$pares = fn (int $n, float $f, float $passo = 7.31) => array_map(fn ($i) => [450 + $i * $passo, round((450 + $i * $passo) / $f, 2)], range(0, $n - 1));
$d = AreaComum::descobrir($pares(30, $F));
confere($d && abs($d['proporcao'] - $F) < 0.00001 && $d['lotes'] === 30, 'trinta lotes na mesma proporção: descoberta');
confere(AreaComum::descobrir($pares(19, $F)) === null, 'menos de vinte lotes: não arrisca');
confere(AreaComum::descobrir($pares(30, 1.0)) === null, 'loteamento comum, com as áreas iguais: não é o caso');
confere(AreaComum::descobrir($pares(30, 0.99)) === null, 'quase igual (1% menor): continua sendo diferença a corrigir');
confere(AreaComum::descobrir($pares(30, 1.2)) === null, 'desenho MAIOR que o cadastro: não é parte comum');
$misto = [...$pares(23, $F), ...array_map(fn ($i) => [400.0 + $i, 520.0 + $i * 9], range(0, 6))];
confere(AreaComum::descobrir($misto) === null, '23 de 30 (77%) não é a grande maioria');
confere(AreaComum::descobrir([...$pares(27, $F), [450, 450], [500, 700], [480, 0]])['lotes'] === 27, 'poucos lotes fora da proporção não a escondem');

$bairros = new BairrosDoDesenho();
$campos = ['id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'inscricao_imobiliaria', 'inscricao_montada', 'importacao_id', 'area_gis_m2'];
$bairro = null; $lotes = collect();
foreach (array_keys($bairros->codigos()) as $chave) {
    $nome = DB::table('lotes')->where('situacao', 'ativo')->distinct()->pluck('bairro')
        ->first(fn ($b) => BairrosDoDesenho::chave((string) $b) === $chave);
    if (! $nome) { continue; }
    $lotes = DB::table('lotes')->where('situacao', 'ativo')->where('bairro', $nome)->whereNotNull('area_gis_m2')->whereNull('terreno_id')->whereNull('fracao_ideal_m2')
        ->whereNotExists(fn ($q) => $q->from('lotes as u')->whereColumn('u.terreno_id', 'lotes.id'))->limit(400)->get($campos)
        ->filter(fn ($l) => ctype_digit((string) $l->numero_lote))
        ->map(fn ($l) => [$l, InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l))])
        ->filter(fn ($p) => $p[1] !== null)->unique(fn ($p) => $p[1])->values();
    if ($lotes->count() >= 30) { $bairro = $nome; break; }
}
if (! $bairro) { throw new RuntimeException('Sem bairro ligado ao cadastro, com 30 lotes, para o teste local.'); }

$fonte = new class implements FonteDoCadastro {
    public array $linhas = [];
    public function consultar(Lote $l): ?RetratoBci { return null; }
    public function porQueVazio(Lote $l): string { return ''; }
    public function nome(): string { return 'exportacao'; }
    public function imoveisDoBairro(string $c): iterable { return $this->linhas; }
    public function proprietarios(Lote $l): array { return []; }
    public function situacao(Lote $l): array { return ['inscricoes' => [], 'carga_id' => null, 'em' => null, 'alterado_em' => null, 'ausente_desde' => null]; }
};

DB::beginTransaction();
try {
    $usados = $lotes->take(30);
    $fonte->linhas = [];
    foreach ($usados as $i => [$l, $insc]) {
        $area = 450 + $i * 7.31;
        DB::table('lotes')->where('id', $l->id)->update(['area_gis_m2' => $area]);
        $fonte->linhas[] = ['inscricao' => $insc, 'quadra' => $l->quadra, 'lote' => $l->numero_lote, 'isencao' => 'Ativo',
            'area_terreno_m2' => round($area / $F, 2), 'endereco' => null];
    }
    $id = fn (int $i) => (int) $usados[$i][0]->id;
    $svc = app(ConferenciaComCadastro::class);
    $rodar = fn () => $svc->conferirBairro($bairro, $fonte, 'Teste de condomínio');

    echo "Conferência do condomínio\n";
    $r = $rodar();
    confere($r['casaram'] === 30 && ! $r['area_diferente'] && $r['area_comum']['lotes'] === 30, 'área com parte comum não é divergência');

    DB::table('lotes')->where('id', $id(1))->update(['area_gis_m2' => 457.31 + 0.04]);
    DB::table('lotes')->where('id', $id(2))->update(['area_gis_m2' => 464.62 + 0.08]);
    $dif = collect($rodar()['area_diferente'])->pluck('lote_id')->all();
    confere($dif === [$id(2)], 'até 0,05 m² é arredondamento da conta; acima disso, divergência');
    DB::table('lotes')->where('id', $id(2))->update(['area_gis_m2' => 464.62]);

    $fonte->linhas[3]['area_terreno_m2'] = round(DB::table('lotes')->where('id', $id(3))->value('area_gis_m2'), 2); // só a privativa
    $fonte->linhas[5]['area_terreno_m2'] += 40;                                                                     // erro do cadastro
    DB::table('lotes')->where('id', $id(7))->update(['area_gis_m2' => 6306.28]);
    $fonte->linhas[7] = ['isencao' => 'Imune', 'area_terreno_m2' => 6306.28] + $fonte->linhas[7];                   // área pública, por inteiro
    $r = $rodar();
    $dif = collect($r['area_diferente'])->keyBy('lote_id');
    confere($dif->count() === 2 && $dif->has($id(3)) && $dif->has($id(5)), 'só os dois lançamentos errados aparecem');
    confere($dif[$id(3)]['area_desenho'] === $dif[$id(3)]['area_cadastro'] && $dif[$id(3)]['diferenca'] > 0,
        'lote lançado sem a parte comum aparece, mesmo com as duas áreas iguais');
    confere(abs($dif[$id(5)]['diferenca'] + 40 * $F) <= 0.02 && isset($dif[$id(5)]['area_propria']), 'a diferença é medida na área própria do lote');
    confere(! $dif->has($id(7)), 'área pública (imune) é comparada por inteiro');

    DB::table('lotes')->where('id', $id(7))->update(['area_gis_m2' => 6300]);
    $dif = collect($rodar()['area_diferente'])->keyBy('lote_id');
    confere($dif[$id(7)]['diferenca'] === -6.28 && ! isset($dif[$id(7)]['area_propria']), 'área pública diferente continua apontada, sem proporção');

    echo "Revisão sem planilha\n";
    $rv = $svc->revisarBairro($bairro);
    confere(count($rv['area_diferente']) === 3 && $rv['area_comum'] == $r['area_comum'], 'a revisão mantém a proporção e as mesmas pendências');
    DB::table('lotes')->where('id', $id(7))->update(['area_gis_m2' => 6306.28]);
    DB::table('lotes')->where('id', $id(5))->update(['area_gis_m2' => $dif[$id(5)]['area_propria']]);
    $rv = $svc->revisarBairro($bairro);
    confere(collect($rv['area_diferente'])->pluck('lote_id')->all() === [$id(3)], 'desenho acertado para a área própria sai da lista; a pública também');

    echo "Aba Erros do cadastro\n";
    // O bairro inteiro com medidas de verdade: 30 m de lado, frente = área ÷ 30.
    $cod = str_pad((string) $r['codigo_bairro'], 3, '0', STR_PAD_LEFT);
    DB::table('cadastro_pendencias')->where('inscricao', 'like', '01' . $cod . '%')->delete();
    DB::table('cadastro_externo_imoveis')->where('insc_digitos', 'like', '01' . $cod . '%')->delete();
    foreach ($fonte->linhas as $i => $x) {
        $frente = round((float) DB::table('lotes')->where('id', $id($i))->value('area_gis_m2') / 30, 2);
        DB::table('cadastro_externo_imoveis')->insert(['inscricao' => $x['inscricao'], 'codigo_bairro' => $cod,
            'quadra' => $x['quadra'], 'lote' => $x['lote'], 'isencao' => $x['isencao'], 'area_terreno_m2' => $x['area_terreno_m2'],
            'testada_m' => $frente, 'medida_fundo' => $frente, 'medida_lado_direito' => 30, 'medida_lado_esquerdo' => 30,
            'created_at' => now(), 'updated_at' => now()]);
    }
    App\Services\PendenciasDoCadastro::atualizarSemFalhar((string) $r['codigo_bairro']);
    $pend = DB::table('cadastro_pendencias')->where('inscricao', 'like', '01' . $cod . '%')->get()->keyBy('inscricao');
    $insc3 = InscricaoImobiliaria::normalizar($fonte->linhas[3]['inscricao']);
    confere($pend->count() === 1 && $pend->has($insc3), 'só o lançamento errado é suspeito, e não o condomínio inteiro');
    confere(str_contains($pend[$insc3]->motivo, 'parte comum') && str_contains($pend[$insc3]->motivo, number_format($fonte->linhas[3]['area_terreno_m2'], 2, ',', '.')),
        'o motivo diz que as áreas são as próprias e mostra a lançada');

    echo "Loteamento comum não muda\n";
    foreach ($fonte->linhas as $i => &$x) { $x['isencao'] = 'Ativo'; $x['area_terreno_m2'] = round((float) DB::table('lotes')->where('id', $id($i))->value('area_gis_m2'), 2); }
    unset($x);
    $fonte->linhas[2]['area_terreno_m2'] += 1;
    $r = $rodar();
    confere($r['area_comum'] === null && count($r['area_diferente']) === 1 && $r['area_diferente'][0]['diferenca'] === -1.0
        && ! isset($r['area_diferente'][0]['area_propria']), 'sem proporção, a comparação é a de sempre');
} finally {
    DB::rollBack();
}
echo "\n{$ok} verificações.\n";
