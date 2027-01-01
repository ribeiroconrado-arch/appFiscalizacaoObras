<?php
// Diagnóstico local, numa transação DESFEITA no fim. O zoneamento do lote
// (ZoneamentoDosLotes, 24/12/2026): a lei, a herança na unificação, a zona
// informada e quem pode gravar.
//
//   php tests/zoneamento-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\ZoneamentoController;
use App\Models\Lote;
use App\Models\User;
use App\Services\SucessaoDeLotes;
use App\Services\ZoneamentoDosLotes;
use App\Support\InscricaoImobiliaria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }

$curador = User::where('ativo', true)->get()->first(fn (User $u) => $u->podeCurarCadastro() && $u->canEdit());
$outro = User::where('ativo', true)->get()->first(fn (User $u) => ! $u->podeCurarCadastro());
if (! $curador || ! $outro) { throw new RuntimeException('Sem curador e outro usuário para o teste local.'); }

echo "Listas da lei\n";
$e = fn ($t) => implode(',', ZoneamentoDosLotes::expandir($t));
confere($e('1, 8 a 11 e 20') === '1,8,9,10,11,20', 'vírgula, "a" e "e"');
confere($e('1 a 3A') === '1,2,3,3A' && $e('01B, 96 A') === '1B,96A', 'letras e zeros');
confere(implode(',', ZoneamentoDosLotes::expandir('A, 46/1, 39A', true)) === 'A,46/1,39A' && $e('A') === '', 'quadra com letra ou divisão');
confere($e('FRENTE') === '' && $e('9 a 2') === '', 'o que não se entende não vira lote');

DB::beginTransaction();
try {
    $svc = app(ZoneamentoDosLotes::class);
    $lotes = Lote::ativos()->whereNull('terreno_id')
        ->whereNotExists(fn ($q) => $q->selectRaw(1)->from('lote_ato_lotes as x')->whereColumn('x.lote_id', 'lotes.id'))
        ->orderBy('id')->take(4)->get();
    // Põe o lote num endereço da lei pela inscrição informada, que é de onde sai o bairro.
    $poe = function (Lote $l, int $bairro, string $q, string $n) {
        DB::table('lotes')->where('id', $l->id)->update(['bairro' => 'TESTE ZONA ' . $bairro, 'quadra' => $q, 'numero_lote' => $n,
            'inscricao_imobiliaria' => InscricaoImobiliaria::formatar(sprintf('01%03d%03d%04d000', $bairro, (int) $q, (int) $n))]);
        return Lote::find($l->id);
    };
    [$a, $b, $c, $u] = $lotes->all();

    echo "Pela lei\n";
    $a = $poe($a, 1, '3', '1'); $b = $poe($b, 1, '3', '2');
    confere($svc->siglas($a) === ['ZCA'] && $svc->siglas($b) === ['ZC2'], 'Q 3: lote 1 é ZCA, lote 2 é ZC2');
    confere($svc->siglas($poe($c, 1, '14', '7')) === ['ZCA'], 'quadra inteira (TODOS)');
    confere($svc->siglas($poe($c, 1, '3', '2B')) === ['ZC2'], 'desmembrado "2B" segue o lote 2');
    confere($svc->siglas($poe($c, 1, '3', '1/2')) === ['ZCA', 'ZC2'], 'desenhado como "1/2" guarda as duas');
    confere($svc->siglas($poe($c, 1, '3', '1718')) === ['ZC2', 'ZCA'], 'o "1718" do cadastro é o 17 com o 18');
    confere($svc->siglas($poe($c, 12, '1', '119')) === [], 'mas o 119 do Parque Industrial não é o 1 com o 19');
    confere($svc->siglas($poe($c, 6, '461', '2')) === ['ZC2'] && $svc->siglas($poe($c, 38, '171', '1')) !== [], 'quadra 461 é a 46/1; 171 é a 17A');
    confere($svc->siglas($poe($c, 65, '491', '1')) === ['OUC'] && $svc->siglas($poe($c, 65, '483', '1')) === [], 'o Lago Municipal é a 491 do Parque das Águas; a praça do lago segue sem zona');
    $r34 = $svc->siglas($poe($c, 5, '34A', '1'));
    confere($r34 === ['ZR2'] && $svc->siglas($poe($c, 5, '34/A', '1')) === $r34 && $svc->siglas($poe($c, 6, '46A', '2')) === ['ZC2'], 'a letra do desenho: 34/A é a 34A; 46A é a 46/1');
    confere($svc->siglas($poe($c, 1, '109-A', '1')) === [] && $svc->siglas($poe($c, 1, '121/A', '1')) === ['ZS1'], 'mas a 109-A não é a 109');
    confere($svc->siglas($poe($c, 71, '9', '3')) === ['ZR2'], 'bairro inteiro (TODAS)');
    confere($svc->siglas($poe($c, 2, '99A', '3')) === ['ZS1'] && $svc->siglas($poe($c, 2, '99A', '4')) === ['ZC2'], 'ímpares e pares');

    echo "Pela avenida\n";
    confere($svc->siglas($poe($c, 6, '41', '2324')) === ['ZC2'] && $svc->siglas($poe($c, 6, '46A', '12')) === ['ZC2'] && $svc->siglas($poe($c, 5, '96', '13')) === ['ZC2']
        && $svc->siglas($poe($c, 2, '58', '18')) === ['ZC2'] && $svc->siglas($poe($c, 2, '101', '1E')) === ['ZS1'], 'Lei 1.443/2014: só os lotes do trecho');
    confere($svc->siglas($poe($c, 1, '114', '14')) === ['ZC1'] && $svc->siglas($poe($c, 54, '9', '1')) === ['ZC1'] && $svc->siglas($poe($c, 58, '5', '1')) === ['ZC1'], 'Lei 1.399/2013: Minas Gerais e Dom Sebastião');
    confere($svc->siglas($poe($c, 6, '41', '2')) === ['ZS1'] && $svc->siglas($poe($c, 6, '41', '22')) === [] && $svc->siglas($poe($c, 2, '101', '1D')) === [], 'o Anexo I continua valendo e o vizinho de outra rua segue sem zona');

    echo "Pelos decretos de aprovação\n";
    confere($svc->siglas($poe($c, 105, '3', '1')) === ['ZC1'] && $svc->siglas($poe($c, 99, '5', '1')) === ['ZR2'], 'Europa IV e Belas Artes, fora do Anexo I');
    $z = $svc->zonasDe($poe($c, 115, '2', '1'));
    confere(count($z) === 1 && $z[0]['zona'] === 'ZC2' && str_contains($z[0]['fonte'], '2.681/2026'), 'Ipês II: vale o decreto que alterou (ZR2 → ZC2)');
    confere($svc->siglas($poe($c, 108, '1', '1')) === ['ZEIS2'] && $svc->siglas($poe($c, 121, '1', '1')) === ['ZEIS2'], 'Ipês I e IV passaram de ZEIS para ZEIS2');
    confere($svc->siglas($poe($c, 125, '14', '7')) === ['ZR2'] && $svc->siglas($poe($c, 125, '14', '8')) === [] && $svc->siglas($poe($c, 125, '0', '1')) === [], 'Ipês III: ZR2 só nos lotes do decreto; a quadra 0 fica sem zona');
    confere($svc->siglas($poe($c, 122, '8', '3')) === ['ZS1'] && $svc->siglas($poe($c, 122, '8', '4')) === ['ZECS'] && $svc->siglas($poe($c, 122, '10', '7')) === ['ZECS']
        && $svc->siglas($poe($c, 122, '11', '5')) === ['ZS1'] && $svc->siglas($poe($c, 122, '6', '19')) === ['ZS1'], 'Portal Business: ZECS e ZS1, lote a lote');
    confere($svc->siglas($poe($c, 90, '501', '23')) === ['ZR2'] && $svc->siglas($poe($c, 90, '510', '9')) === ['ZR2']
        && $svc->siglas($poe($c, 90, '51', '1')) === [] && $svc->siglas($poe($c, 2, '501', '1')) === [], 'Buritis V: a quadra 501 do cadastro é a A da lei e a 510 é a J; onde a lei não tem a letra, segue sem zona');
    confere($svc->siglas($poe($c, 124, '66', '9')) === ['ZR2'] && $svc->siglas($poe($c, 61, '17', '2')) === ['ZR3'], 'quadra inteira no decreto; e o Anexo I continua valendo no Poncho Verde III');
    $d = $svc->doLote($poe($c, 5, '10', '5'));
    confere($d['divergente'] && $d['zonas'][0]['condicao'] !== null, 'zona por frente: as duas, com a condição');
    confere($svc->siglas($poe($c, 89, '1', '1')) === [], 'bairro fora da lei fica sem zona');

    echo "Lei mais nova\n";
    $lei = DB::table('zoneamento_leis')->insertGetId(['nome' => 'Lei de teste', 'data' => '2026-01-01']);
    DB::table('zoneamento_regras')->insert(['lei_id' => $lei, 'codigo_bairro' => 1, 'quadra' => '3', 'lote' => '5', 'zona' => 'ZS2']);
    confere($svc->siglas($poe($c, 1, '3', '5')) === ['ZS2'], 'vence no lote que ela cita');
    confere($svc->siglas($b) === ['ZC2'], 'e não mexe nos outros');

    echo "Unificação\n";
    Auth::login($curador);
    $u = $poe($u, 1, '3', '900');
    app(SucessaoDeLotes::class)->registrar('unificacao', [$a->id, $b->id], [$u->id]);
    $d = $svc->doLote($u);
    confere(array_column($d['zonas'], 'zona') === ['ZCA', 'ZC2'] && $d['divergente'], 'guarda as duas zonas');
    confere($d['zonas'][0]['lotes'] === ['1'] && $d['zonas'][1]['lotes'] === ['2'], 'e diz de qual lote veio cada uma');
    confere($d['unificacao']['data'] === null && $d['unificacao']['lancada'] !== null, 'sem data informada, não inventa');

    echo "Fundir os lotes\n";
    $q = fn ($x, $y, $l, $h) => [[[-54.3 + $x * 1e-5, -15.5 + $y * 1e-5], [-54.3 + ($x + $l) * 1e-5, -15.5 + $y * 1e-5], [-54.3 + ($x + $l) * 1e-5, -15.5 + ($y + $h) * 1e-5], [-54.3 + $x * 1e-5, -15.5 + ($y + $h) * 1e-5], [-54.3 + $x * 1e-5, -15.5 + $y * 1e-5]]];
    $f = fn (array $p) => App\Support\FundirLotes::contorno($p);
    confere(count($f([$q(0, 0, 10, 30), $q(10, 0, 10, 30)])) === 1 && count($f([$q(0, 0, 10, 30), $q(10, 0, 10, 30)])[0]) === 5, 'dois vizinhos viram um retângulo');
    confere(count($f([$q(0, 0, 20, 30), $q(20, 0, 10, 15), $q(20, 15, 10, 15)])[0]) === 5, 'canto do vizinho no meio do lado não atrapalha');
    confere(count($f([$q(0, 0, 10, 10), $q(50, 0, 10, 10)])) === 2, 'separados continuam dois');
    $volta = []; foreach ([0, 10, 20] as $x) { foreach ([0, 10, 20] as $y) { if ($x !== 10 || $y !== 10) { $volta[] = $q($x, $y, 10, 10); } } }
    confere(count($f($volta)) === 2, 'o lote do meio, de outra zona, fica de fora');
    $giro = function (array $a) { $s = 0; for ($i = 1; $i < count($a); $i++) { $s += $a[$i - 1][0] * $a[$i][1] - $a[$i][0] * $a[$i - 1][1]; } return $s > 0; };
    $sobre = $f([$q(0, 0, 10, 10), $q(5, 5, 10, 10)]); $furo = $f($volta);
    confere(count($sobre) === 2 && $giro($sobre[0]) && $giro($sobre[1]) && $giro($furo[0]) !== $giro($furo[1]), 'sobrepostos giram igual (pintam), o furo gira ao contrário (não pinta)');

    echo "Camada do mapa\n";
    // A camada lê tudo de uma vez; tem de dizer o mesmo que a ficha, lote a lote.
    $cidade = json_decode($svc->daCidade(true), true);
    $porLote = [];
    foreach (Lote::ativos()->whereNull('terreno_id')->whereNotNull('geom')->get() as $l) {
        $s = $svc->siglas($l); sort($s, SORT_NATURAL); $porLote[implode('+', $s)] = ($porLote[implode('+', $s)] ?? 0) + 1;
    }
    $daCamada = [];
    foreach ($cidade['features'] as $f) { $k = implode('+', $f['properties']['zonas']); $daCamada[$k] = ($daCamada[$k] ?? 0) + $f['properties']['n']; }
    ksort($porLote); ksort($daCamada);
    confere($porLote === $daCamada, 'a mesma contagem por zona que a ficha dá: ' . json_encode($daCamada));
    confere(isset($daCamada['ZC2+ZCA']), 'o unificado sai com as duas zonas');
    DB::table('lotes')->where('id', $c->id)->update(['em_revisao' => true]);
    $n = fn (array $x) => array_sum(array_map(fn ($f) => $f['properties']['n'], $x['features']));
    confere($n(json_decode($svc->daCidade(false), true)) === Lote::ativos()->whereNull('terreno_id')->whereNotNull('geom')->where('em_revisao', false)->count()
        && $n(json_decode($svc->daCidade(true), true)) > $n(json_decode($svc->daCidade(false), true)), 'lote em revisão só para o curador');

    $antes = $svc->daCidade(true);
    confere($antes === $svc->daCidade(true), 'guardada, sai igual');
    confere($antes === $svc->guardada(true), 'a guardada sai sem conferir, igual à conferida');
    $pede = function (string $q, array $h = []) use ($curador) {
        $r = Request::create('/x?' . $q, 'GET', [], [], [], $h); $r->setUserResolver(fn () => $curador);
        return app(\App\Http\Controllers\ZoneamentoController::class)->mapa($r);
    };
    $r = $pede('guardado=1');
    confere($r->getContent() === $antes && $r->headers->get('X-Versao') === sha1($antes)
        && $pede('guardado=1', ['HTTP_IF_NONE_MATCH' => $r->headers->get('ETag')])->getStatusCode() === 304, 'guardada com versão, e 304 para quem já tem');
    $linhas = function (string $q) use ($pede) {
        $x = ''; ob_start(); ob_start(function ($b) use (&$x) { $x .= $b; return ''; }); $pede($q)->sendContent(); ob_end_flush(); ob_end_clean();
        return $x;
    };
    confere(str_ends_with($linhas('andamento=1&tenho=' . sha1($antes)), "{\"igual\":true}\n") && str_ends_with($linhas('andamento=1&tenho=x'), $antes), 'conferir só manda o desenho se mudou');
    Illuminate\Support\Facades\Cache::store('file')->forget('zoneamento-mapa:1:inteira');
    confere($svc->guardada(true) === null && $svc->daCidade(true) === $antes && $svc->guardada(true) === $antes, 'pela metade não sai como guardada');
    $avisos = [];
    confere($antes === $svc->daCidade(true, function (...$a) use (&$avisos) { $avisos[] = $a; }), 'contando o andamento, sai igual');
    $feitos = array_column($avisos, 1);
    confere(count($avisos) > 3 && $feitos === array_values(array_unique($feitos)) && $feitos[0] === 0 && end($feitos) === end($avisos)[2]
        && array_unique(array_column($avisos, 0)) === ['conferir'], 'o andamento vai de zero ao total, sem refazer o que não mudou');
    DB::table('lote_zoneamentos')->insert(['lote_id' => $a->id, 'zona' => 'ZI2', 'fundamento' => 'teste', 'created_at' => now(), 'updated_at' => now()]);
    confere(str_contains($svc->daCidade(true), 'ZI2') && ! str_contains($antes, '"ZI2","ZC2"'), 'mudou a zona de um lote, o mapa muda na hora');
    DB::table('lote_zoneamentos')->where('lote_id', $a->id)->delete();
    confere($svc->daCidade(true) === $antes, 'e volta ao que era');

    echo "Gravar\n";
    $ctl = app(ZoneamentoController::class);
    $pede = function (User $quem, array $corpo) use ($ctl, $u) {
        $r = Request::create('/x', 'POST', $corpo); $r->setUserResolver(fn () => $quem); Auth::login($quem);
        return $ctl->salvar($r, $u);
    };
    confere($pede($outro, ['zonas' => ['ZC1'], 'fundamento' => 'x'])->status() === 403, 'só o curador grava');
    $trilha = fn () => DB::table('auditoria')->where('registro_id', $u->id)->where('acao', 'alterou zoneamento')->count();
    $r = $pede($curador, ['zonas' => [], 'data_unificacao' => '2015-03-10'])->getData(true);
    confere($r['unificacao']['data'] === '2015-03-10' && ! $r['manual'] && $trilha() === 0, 'só a data: as zonas da lei ficam');
    $r = $pede($curador, ['zonas' => ['zc2'], 'fundamento' => 'Parecer 1', 'data_unificacao' => '2015-03-10'])->getData(true);
    confere($r['manual'] && array_column($r['zonas'], 'zona') === ['ZC2'] && $r['da_lei'] === ['ZCA', 'ZC2'], 'a informada vale e a da lei continua à vista');
    confere($trilha() === 1, 'fica na trilha');
    $recusou = false;
    try { $pede($curador, ['zonas' => ['ZC1']]); } catch (Illuminate\Validation\ValidationException) { $recusou = true; }
    confere($recusou, 'sem lei ou motivo, não grava');
    $r = $pede($curador, ['zonas' => []])->getData(true);
    confere(! $r['manual'] && count($r['zonas']) === 2 && $r['unificacao']['data'] === '2015-03-10', 'em branco volta ao da lei e mantém a data');

    echo "Em vários lotes\n";
    $v = function (User $quem, string $metodo, array $corpo) use ($ctl) {
        $r = Request::create('/x', 'POST', $corpo + ['so_sem_zona' => true, 'fundamento' => 'Decreto de teste']); $r->setUserResolver(fn () => $quem); Auth::login($quem);
        try { return $ctl->$metodo($r); } catch (Illuminate\Validation\ValidationException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    };
    // Quadras que a lei não cita: 777 com três lotes, 778 com um.
    [$l1, $l2, $l3, $l4] = Lote::ativos()->whereNull('terreno_id')->where('bairro', 'not like', 'TESTE ZONA%')
        ->whereNotExists(fn ($q) => $q->selectRaw(1)->from('lote_ato_lotes as x')->whereColumn('x.lote_id', 'lotes.id'))->orderBy('id')->take(4)->get()->all();
    foreach ([[$l1, '777', '1'], [$l2, '777', '2'], [$l3, '777', '3'], [$l4, '778', '1']] as [$l, $q, $n]) { $poe($l, 9, $q, $n); }
    $svc->informar(Lote::find($l3->id), ['ZR3'], 'à mão', $curador->id);
    $corpo = ['ids' => [$l1->id, $l2->id, $l3->id], 'zonas' => ['zr2']];
    confere($v($outro, 'previaVarios', $corpo)->status() === 403 && $v($outro, 'salvarVarios', $corpo)->status() === 403, 'só o curador confere e grava');
    $p = $v($curador, 'previaVarios', $corpo)->getData(true);
    confere($p['recebem'] === 2 && $p['ficam'] === 1 && $p['ja_tinham'] === 0 && $p['desconhecidas'] === [], 'dos marcados, só quem está sem zona');
    confere($v($curador, 'previaVarios', ['so_sem_zona' => false, 'zonas' => ['ZR99']] + $corpo)->getData(true) == ['desconhecidas' => ['ZR99'], 'ja_tinham' => 1, 'recebem' => 3, 'ficam' => 0], 'avisa quem já tinha zona e a sigla que nenhuma lei traz');
    confere($v($curador, 'salvarVarios', ['esperados' => 9] + $corpo)->status() === 409 && $svc->siglas(Lote::find($l1->id)) === [], 'total diferente da conferência: não grava');
    confere($v($curador, 'salvarVarios', ['fundamento' => null, 'esperados' => 2] + $corpo)->status() === 422, 'sem lei ou motivo, não grava');
    $z = fn () => array_map(fn ($l) => implode('+', $svc->siglas(Lote::find($l->id))), [$l1, $l2, $l3, $l4]);
    confere($v($curador, 'salvarVarios', ['esperados' => 2] + $corpo)->status() === 200 && $z() === ['ZR2', 'ZR2', 'ZR3', ''], 'grava só em quem recebe');
    $t = DB::table('auditoria')->whereIn('registro_id', [$l1->id, $l2->id])->where('acao', 'alterou zoneamento')->pluck('dados_novos');
    confere($t->count() === 2 && json_decode($t[0], true)['zoneamento'] === 'ZR2' && json_decode($t[0], true)['em_conjunto'] === 2, 'cada lote com a sua trilha');

    // Os lotes do bairro, para marcar no mapa.
    $g = function (User $quem, string $metodo, array $q) use ($ctl) {
        $r = Request::create('/x', 'GET', $q); $r->setUserResolver(fn () => $quem);
        try { return $ctl->$metodo($r); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return response()->json([], $e->getStatusCode()); }
    };
    $b = ['bairro' => 'TESTE ZONA 9'];
    confere($g($outro, 'bairro', $b)->status() === 403 && $g($outro, 'area', $b)->status() === 403 && $g($outro, 'bairros', [])->status() === 403, 'a lista, os lotes e a área são só do curador');
    $ls = collect($g($curador, 'bairro', $b)->getData(true)['lotes'])->keyBy('id');
    confere($ls->count() === 4 && $ls[$l3->id]['zonas'] === ['ZR3'] && $ls[$l3->id]['lei'] === [] && $ls[$l4->id]['zonas'] === [] && ! isset($ls[$l4->id]['lei']), 'cada lote com a zona de hoje e, se é à mão, a da lei');
    confere($ls[$l4->id]['quadra'] === '778' && count($ls[$l4->id]['aneis'][0]) > 3, 'com quadra e contorno');
    [$x, $y] = $ls[$l4->id]['aneis'][0][0];
    confere(in_array('TESTE ZONA 9', $g($curador, 'area', ['oeste' => $x, 'leste' => $x, 'sul' => $y, 'norte' => $y])->getData(true)['bairros'], true), 'o ponto tocado diz o bairro');
    confere($g($curador, 'area', ['oeste' => 0, 'leste' => 1, 'sul' => 0, 'norte' => 1])->getData(true)['bairros'] === [], 'longe da cidade, nenhum');
    confere(collect($g($curador, 'bairros', [])->getData(true)['bairros'])->firstWhere('bairro', 'TESTE ZONA 9')['lotes'] === 4, 'o bairro aparece na lista com os lotes');
    confere($v($curador, 'previaVarios', ['ids' => []] + $corpo)->status() === 422, 'sem lote marcado, não confere');
    confere($v($curador, 'previaVarios', ['ids' => range(1, 10001)] + $corpo)->status() === 422
        && $v($curador, 'previaVarios', ['ids' => array_merge([$l4->id, $l4->id, 'x', [1]], range(900000001, 900000400))] + $corpo)->getData(true)['recebem'] === 1, 'passa de 300 lotes, até 10 mil; repetido e lixo não contam');

    confere($v($curador, 'salvarVarios', ['zonas' => [], 'esperados' => 3] + $corpo)->status() === 200 && $z() === ['', '', '', ''], 'em branco devolve à lei quem tinha zona à mão');
} finally {
    DB::rollBack();
}
echo "\n{$ok} conferências.\n";
