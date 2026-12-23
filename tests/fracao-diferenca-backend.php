<?php
// Diagnóstico local explícito: tudo roda dentro de uma transação DESFEITA no fim.
//
//   php tests/fracao-diferenca-backend.php
//
// Frações que não fecham com o terreno (21/12/2026, Riva Q36/3): no registro de
// um processo antigo, em ato direto, o curador pode gravá-las como o cadastro
// diz, para o erro ficar à mostra. A diferença vai para a auditoria e para a
// conferência com o cadastro — nunca vira "área comum" inventada.

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Lote;
use App\Services\FracaoIdealDeLote;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $cond, string $o_que): void {
    global $ok;
    if (! $cond) { throw new RuntimeException('FALHOU: ' . $o_que); }
    $ok++;
    echo "  ok  {$o_que}\n";
}

$fr = app(FracaoIdealDeLote::class);
DB::beginTransaction();
try {
    // Um terreno comum: ativo, com inscrição, sem unidades, com área razoável.
    $terreno = Lote::query()->where('situacao', 'ativo')->whereNull('terreno_id')->whereNull('condominio')
        ->where('area_gis_m2', '>', 200)->where('area_gis_m2', '<', 2000)
        ->whereNotExists(fn ($q) => $q->from('lotes as u')->whereColumn('u.terreno_id', 'lotes.id'))
        ->get()->first(fn ($l) => $l->inscricao() && ! FracaoIdealDeLote::impedimentoDeCurar([$l->id], 'x')
            && ! DB::table('lotes')->where('situacao', 'ativo')->where('id', '<>', $l->id)
                ->whereRaw("REPLACE(inscricao_imobiliaria, '.', '') LIKE ?", [substr($l->inscricao(), 0, 12) . '%'])->exists());
    if (! $terreno) { throw new RuntimeException('Sem terreno para testar na base local.'); }
    $area = (float) $terreno->area_gis_m2;
    $unidades = [
        ['variacao' => 901, 'fracao_ideal_m2' => round($area * 0.40, 2), 'geometry' => null],
        ['variacao' => 902, 'fracao_ideal_m2' => round($area * 0.40, 2), 'geometry' => null],
    ];   // somam 80% do terreno: faltam 20%

    $sem = $fr->impedimento(null, $terreno, $unidades, 'casas', true, antigo: true);
    confere($sem !== null && str_contains($sem, 'faltam'), 'sem o aceite, frações que não fecham são recusadas');
    confere($fr->impedimento(null, $terreno, $unidades, 'casas', false, aceitaDiferenca: true) !== null,
        'o aceite não vale fora do ato direto de processo antigo');
    confere($fr->impedimento(null, $terreno, $unidades, 'casas', true, antigo: true, aceitaDiferenca: true) === null,
        'com o aceite, em processo antigo direto, passa');

    // Uma unidade só além da .000 (22/12/2026): vale quando a original virou fração, em processo antigo.
    $uma = [['variacao' => 901, 'fracao_ideal_m2' => round($area * 0.15, 2), 'geometry' => null]];
    $propria = round($area - $uma[0]['fracao_ideal_m2'], 2);
    confere($fr->impedimento(null, $terreno, $uma, 'casas', true, fracaoDoTerreno: $propria, antigo: true) === null,
        'processo antigo: a .000 como fração e mais uma unidade passam');
    confere(str_contains((string) $fr->impedimento(null, $terreno, $uma, 'casas', true, antigo: true), 'duas unidades'),
        'sem a .000 como fração, uma unidade só é recusada');
    confere(str_contains((string) $fr->impedimento(null, $terreno, $uma, 'casas', true, fracaoDoTerreno: $propria), 'duas unidades'),
        'fora do processo antigo, uma unidade só é recusada');
    confere(str_contains((string) $fr->impedimento(null, $terreno, [], 'casas', true, fracaoDoTerreno: $area, antigo: true), 'além da inscrição original'),
        'só a .000, sem nenhuma unidade, é recusada');
    confere(str_contains((string) $fr->impedimento(null, $terreno, $uma, 'casas', true, fracaoDoTerreno: round($propria * 0.5, 2), antigo: true), 'faltam'),
        'com uma unidade, as frações ainda têm de fechar com o terreno');
    DB::beginTransaction();
    $so = $fr->aplicar(null, $terreno, $uma, 'casas', 'teste', fracaoDoTerreno: $propria, antigo: true);
    $gravada = DB::table('lotes')->where('id', $terreno->id)->first(['situacao', 'fracao_ideal_m2']);
    confere(count($so) === 1 && $gravada->situacao === 'ativo' && abs($gravada->fracao_ideal_m2 - $propria) < 0.01,
        'a unidade é criada, e o terreno segue ativo com a fração da .000');
    confere(FracaoIdealDeLote::diferencaDasFracoes($terreno->id) === null, 'as duas frações fecham com o terreno');
    DB::rollBack();
    $terreno->refresh();

    $criadas = $fr->aplicar(null, $terreno, $unidades, 'casas', 'teste', antigo: true, aceitaDiferenca: true);
    confere(count($criadas) === 2, 'as duas unidades foram criadas');
    $d = FracaoIdealDeLote::diferencaDasFracoes($terreno->id);
    confere($d !== null && abs($d['diferenca'] + round($area * 0.20, 2)) < 0.05, 'a diferença fica medida (faltam 20%)');
    confere(str_contains(FracaoIdealDeLote::textoDaDiferenca($d), 'faltam'), 'o texto diz que faltam');
    $aud = DB::table('auditoria')->where('tabela', 'like', 'lotes%')->where('registro_id', $terreno->id)
        ->where('acao', 'instituiu frações')->orderByDesc('id')->value('dados_novos');
    confere($aud && str_contains($aud, 'fracoes_nao_fecham'), 'a auditoria do terreno registra que as frações não fecham');

    // Terreno com frações que fecham: sem aviso.
    confere(FracaoIdealDeLote::diferencaDasFracoes(0) === null, 'lote sem unidades não tem aviso');
} finally {
    DB::rollBack();
}
echo "\nOK: {$ok} verificações.\n";
