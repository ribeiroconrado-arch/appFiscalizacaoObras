<?php
// Diagnóstico local, numa transação DESFEITA no fim. Importar uma ETAPA de um
// bairro que já existe (EtapaDoBairro, 21/11/2026): o arquivo traz lotes que
// já existem (ficam de fora), um com o mesmo número e outro desenho, um
// sobreposto a outro lote e dois novos.
//
//   php tests/etapa-importacao-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Cadastro\EtapaDoBairro;
use App\Models\BairroAto;
use App\Models\CadastroBairro;
use App\Models\ImportacaoLote;
use App\Models\User;
use App\Services\ImportacaoDeBairro;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }

$curador = User::where('ativo', true)->get()->first(fn (User $u) => $u->podeCurarCadastro());
$arquivo = tempnam(sys_get_temp_dir(), 'etapa') . '.geojson';

DB::beginTransaction();
try {
    // Um bairro com lotes publicados e sem importação aberta.
    $abertos = ImportacaoLote::whereIn('status', ['rascunho', 'revisao'])->pluck('bairro')->all();
    $bairro = DB::table('lotes')->where('situacao', 'ativo')->where('em_revisao', 0)->whereNotNull('quadra')
        ->whereNotIn('bairro', $abertos ?: ['-'])->selectRaw('bairro, COUNT(*) n')->groupBy('bairro')
        ->havingRaw('COUNT(*) >= 10')->orderByDesc('n')->value('bairro');
    $lotes = DB::table('lotes')->where('bairro', $bairro)->where('situacao', 'ativo')->whereNotNull('quadra')->whereNotNull('numero_lote')
        ->orderBy('id')->limit(5)->get(['id', 'quadra', 'numero_lote', DB::raw('ST_AsGeoJSON(geom, 8) g')]);
    $anel = fn ($l) => json_decode($l->g, true)['coordinates'][0];
    $mover = fn (array $a, float $dx, float $dy) => array_map(fn ($c) => [$c[0] + $dx, $c[1] + $dy], $a);
    $larg = fn (array $a) => max(array_column($a, 0)) - min(array_column($a, 0));
    $f = fn (string $q, string $n, array $a) => ['type' => 'Feature',
        'properties' => ['bairro' => $bairro . ' II', 'quadra' => $q, 'numero_lote' => $n],
        'geometry' => ['type' => 'Polygon', 'coordinates' => [$a]]];
    $feicoes = [];
    foreach ($lotes->take(3) as $l) {                   // já existem, mesmo desenho
        $feicoes[] = $f($l->quadra, $l->numero_lote, $anel($l));
    }
    $l4 = $lotes[3];                                     // mesmo número, desenho deslocado meio lote
    $feicoes[] = $f($l4->quadra, $l4->numero_lote, $mover($anel($l4), $larg($anel($l4)) * 0.6, 0));
    $feicoes[] = $f('9991', '1', $anel($lotes[4]));      // número livre, em cima de outro lote
    $longe = $mover($anel($lotes[0]), 0.05, 0.05);      // ~7 km dali: novos
    $feicoes[] = $f('9990', '1', $longe);
    $feicoes[] = $f('9990', '2', $mover($longe, $larg($longe) * 1.2, 0));
    file_put_contents($arquivo, json_encode(['type' => 'FeatureCollection', 'features' => $feicoes]));

    $cb = CadastroBairro::where('nome_gis', $bairro)->first()
        ?? CadastroBairro::create(['codigo' => '983', 'nome_cadastro' => 'TESTE ETAPA', 'nome_gis' => $bairro]);
    $temAprov = BairroAto::where('cadastro_bairro_id', $cb->id)->where('tipo', 'aprovacao')->exists();
    if (! $temAprov) { BairroAto::create(['cadastro_bairro_id' => $cb->id, 'tipo' => 'aprovacao', 'ato' => 'Decreto 1/1980']); }
    $amp = BairroAto::create(['cadastro_bairro_id' => $cb->id, 'tipo' => 'ampliacao', 'ato' => 'Decreto 9999/2026']);
    $svc = app(ImportacaoDeBairro::class);

    echo "A conferência da etapa\n";
    $etapa = ['de' => $bairro, 'so_novos' => true, 'ato_id' => $amp->id];
    $c = $svc->conferirArquivo($arquivo, 'etapa.geojson', $etapa);
    $e = $c['etapa'];
    confere($c['bairro'] === $bairro && $e['nome_no_arquivo'] === [$bairro . ' II'], 'o arquivo "' . $bairro . ' II" entra como ' . $bairro);
    confere($e['contagem'] === ['existe' => 3, 'novo' => 2, 'numero' => 1, 'sobre' => 1], 'separa: 3 já existem, 2 novos, 1 mesmo número, 1 sobreposto');
    confere($e['sobre'][0]['cobre_id'] === $lotes[4]->id && $e['sobre'][0]['porcento'] >= 90, 'o sobreposto aponta o lote que cobre');
    confere($e['ato']['id'] === $amp->id, 'com o decreto da etapa');
    confere($e['quadras_novas'] === array_values(array_unique([(string) $l4->quadra, '9990', '9991'])) || in_array('9990', $e['quadras_novas'], true), 'as quadras que entram');
    confere($c['pode_gravar'], 'com "só os novos", o que já existe não barra');
    $sem = $svc->conferirArquivo($arquivo, 'etapa.geojson', ['so_novos' => false] + $etapa);
    confere(! $sem['pode_gravar'], 'sem a opção, vale a regra de hoje: o lote que já existe barra');
    $outro = $svc->conferirArquivo($arquivo, 'etapa.geojson', ['ato_id' => 999999999] + $etapa);
    confere(! $outro['pode_gravar'], 'decreto de outro bairro é recusado');

    echo "O rascunho\n";
    Auth::setUser($curador);
    $imp = $svc->gravar($arquivo, 'etapa.geojson', $curador, null, $etapa);
    $novos = DB::table('lotes')->where('importacao_id', $imp->id)->get(['id', 'bairro', 'quadra', 'numero_lote']);
    confere($novos->count() === 4 && $imp->total_lotes === 4, 'entram 4 lotes: os 3 que já existiam ficam de fora');
    confere($novos->every(fn ($l) => $l->bairro === $bairro), 'todos com o nome do bairro');
    confere($novos->whereNull('numero_lote')->count() === 2, 'os 2 conflitos entram sem número');
    $p = $svc->pendenciasDoDesenho($imp->fresh());
    confere(count($p['etapa']) === 2 && collect($p['etapa'])->pluck('tipo')->sort()->values()->all() === ['numero', 'sobre'], 'e aparecem nas pendências da etapa');
    confere(($imp->conferencia['etapa']['ato_id'] ?? null) === $amp->id, 'a importação guarda o decreto');

    echo "Outro arquivo do mesmo bairro soma na importação aberta\n";
    $arq2 = $arquivo . '.2.geojson';
    $f2 = [$f('9989', '1', $mover($longe, 0.01, 0)), $f('9989', '2', $mover($longe, 0.01 + $larg($longe) * 1.2, 0)),
        $f('9990', '1', $longe)];                        // os dois primeiros novos; o último já está no rascunho
    file_put_contents($arq2, json_encode(['type' => 'FeatureCollection', 'features' => $f2]));
    $c2 = $svc->conferirArquivo($arq2, 'leste.geojson', $etapa);
    confere($c2['pode_gravar'] && $c2['soma_em']['id'] === $imp->id && $c2['soma_em']['lotes'] === 4, 'com o rascunho aberto, a etapa é aceita e diz onde vai somar');
    confere($c2['etapa']['contagem']['existe'] === 1 && $c2['etapa']['contagem']['novo'] === 2, 'o que já está no rascunho não entra de novo');
    confere($svc->conferirArquivo($arq2, 'leste.geojson')['etapa_sugerida'] === null, 'arquivo de nome desconhecido não sugere etapa');
    $mesmo = json_decode(file_get_contents($arq2), true);
    foreach ($mesmo['features'] as &$ft) { $ft['properties']['bairro'] = $bairro; }
    unset($ft);
    file_put_contents($arq2 . '.m', json_encode($mesmo));
    confere($svc->conferirArquivo($arq2 . '.m', 'mesmo.geojson')['etapa_sugerida'] === $bairro, 'arquivo com o nome de um bairro do mapa é sugerido como etapa dele');
    @unlink($arq2 . '.m');
    $dec = $svc->conferirArquivo($arq2, 'leste.geojson', ['ato_id' => null] + $etapa);
    confere(! $dec['pode_gravar'] && $dec['soma_em'] === null, 'com decreto diferente do da importação aberta, não soma');
    $imp->update(['conferido_em' => now()->addMinute(), 'conferencia_cadastro' => ['lotes_conferidos' => 4,
        'codigo_bairro' => (new App\Cadastro\BairrosDoDesenho())->codigos()[App\Cadastro\BairrosDoDesenho::chave($bairro)] ?? null]]);
    confere(! $svc->mudouDepoisDaConferencia($imp->fresh()), 'a conferência do rascunho está em dia');
    $s2 = $svc->gravar($arq2, 'leste.geojson', $curador, null, $etapa)->fresh();
    confere($s2->id === $imp->id && $s2->status === 'rascunho' && $s2->total_lotes === 6, 'a mesma importação passa de 4 para 6 lotes, ainda rascunho');
    confere(ImportacaoLote::where('bairro', $bairro)->whereIn('status', ['rascunho', 'revisao'])->count() === 1, 'continua uma só aberta no bairro');
    confere($svc->mudouDepoisDaConferencia($s2), 'e a conferência com o cadastro fica vencida');
    confere(count($svc->pendenciasDoDesenho($s2)['etapa']) === 2 && $s2->conferencia['etapa']['ato_id'] === $amp->id, 'as pendências e o decreto do primeiro arquivo continuam');
    confere($s2->conferencia['arquivos_somados'][0]['lotes'] === 2 && str_contains($s2->arquivo_nome, 'leste.geojson'), 'o arquivo somado fica registrado');
    confere(! $svc->conferirArquivo($arq2, 'leste.geojson', $etapa)['pode_gravar'], 'o mesmo arquivo não soma duas vezes');
    $s2->update(['status' => 'revisao']);
    file_put_contents($arq2, json_encode(['type' => 'FeatureCollection', 'features' => [$f('9988', '1', $mover($longe, 0.02, 0))]]));
    $s3 = $svc->gravar($arq2, 'norte.geojson', $curador, null, $etapa)->fresh();
    confere($s3->id === $imp->id && $s3->status === 'revisao' && $s3->total_lotes === 7, 'também soma na importação salva, que continua salva');
    confere(DB::table('auditoria')->where('tabela', 'importacoes_lotes')->where('registro_id', $imp->id)->where('acao', 'somou etapa')->exists(), 'com registro na trilha');
    $torto = $mover($longe, 0.03, 0); [$torto[1], $torto[2]] = [$torto[2], $torto[1]];
    file_put_contents($arq2, json_encode(['type' => 'FeatureCollection', 'features' => [$f('9987', '1', $torto)]]));
    $recusou = '';
    try { $svc->gravar($arq2, 'torto.geojson', $curador, null, $etapa); } catch (RuntimeException $x) { $recusou = $x->getMessage(); }
    confere(str_contains($recusou, 'Q 9987 · L 1') && DB::table('lotes')->where('importacao_id', $imp->id)->count() === 7, 'contorno inválido não entra na que já foi salva, a mensagem diz qual é, e nada é gravado');
    // 27/12/2026: um lote ANTIGO da importação com contorno inválido não pode recusar um arquivo bom.
    $antigo = DB::table('lotes')->where('importacao_id', $imp->id)->where('quadra', '9988')->first(['id', DB::raw('ST_AsGeoJSON(geom, 9) g')]);
    $rep = json_decode($antigo->g, true)['coordinates'][0]; [$rep[1], $rep[2]] = [$rep[2], $rep[1]];
    DB::update('UPDATE lotes SET geom = ST_GeomFromGeoJSON(?, 1, 4326) WHERE id = ?', [json_encode(['type' => 'Polygon', 'coordinates' => [$rep]]), $antigo->id]);
    confere((int) DB::scalar('SELECT ST_IsValid(geom) FROM lotes WHERE id = ?', [$antigo->id]) === 0, 'um lote antigo da importação com contorno inválido');
    DB::beginTransaction();
    file_put_contents($arq2, json_encode(['type' => 'FeatureCollection', 'features' => [$f('9984', '1', $mover($longe, 0.035, 0))]]));
    confere($svc->gravar($arq2, 'bom.geojson', $curador, null, $etapa)->fresh()->total_lotes === 8, 'não recusa o arquivo bom que soma nela');
    DB::rollBack();
    $s3->update(['status' => 'rascunho']);
    @unlink($arq2);

    echo "Ao publicar\n";
    // Um conflito resolvido: o sobreposto é excluído; o de mesmo número, ignorado aqui.
    $q = app(EtapaDoBairro::class)->marcarQuadras($imp->fresh(), $amp->id);
    confere(in_array('9990', $q['marcadas'], true) && in_array('9991', $q['marcadas'], true), 'as quadras só da etapa ficam com o decreto');
    confere(in_array((string) \App\Support\NumeroDoLote::normalizar($l4->quadra), $q['mistas'], true), 'a quadra que já tinha lotes fica para a curadoria');
    confere(DB::table('bairro_ato_quadras')->where('bairro_ato_id', $amp->id)->where('quadra', '9990')->where('papel', 'criou')->exists(), 'gravadas em Quadras por decreto');

    $ant = ['area_diferente' => [['lote_id' => $lotes[1]->id, 'inscricao' => 'x'], ['lote_id' => $novos->first()->id, 'inscricao' => 'y']],
        'total_divergencias' => 2, 'lotes_conferidos' => 400];
    $nova = ['area_diferente' => [], 'nao_encontrados' => [], 'inativos' => [], 'sem_inscricao' => [], 'sem_lote' => [],
        'total_divergencias' => 0, 'lotes_conferidos' => 4];
    $s = ImportacaoDeBairro::somarConferencia($nova, $ant, $imp->id);
    confere(array_column($s['area_diferente'], 'lote_id') === [$lotes[1]->id], 'a conferência soma: o alerta do lote antigo continua, o desta importação vem da nova');
    confere($s['total_divergencias'] === 1 && $s['lotes_conferidos'] === 404, 'com os totais somados');

    echo "Pela rota\n";
    $req = Illuminate\Http\Request::create('/api/importacoes/bairros-com-lotes', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $req->setUserResolver(fn () => $curador);
    Auth::guard('web')->setUser($curador);
    $app->instance('request', $req);
    $r = $kernel->handle($req);
    $lista = collect(json_decode($r->getContent(), true));
    $este = $lista->firstWhere('nome', $bairro);
    confere($r->getStatusCode() === 200 && $este && collect($este['atos'])->contains('id', $amp->id), 'a lista de bairros traz o bairro e a ampliação');

    // 27/12/2026: contra lote com reentrância, arquivo com reentrância saía
    // sempre como novo — a conta da área comum dava zero.
    echo "Desenhos com reentrância\n";
    [$x0, $y0] = $mover($longe, 0.04, 0)[0];
    $ele = fn (float $d) => array_map(fn ($c) => [$x0 + ($c[0] + $d) * 0.0002, $y0 + ($c[1] + $d) * 0.0002],
        [[0, 0], [2, 0], [2, 1], [1, 1], [1, 2], [0, 2], [0, 0]]);
    file_put_contents($arquivo, json_encode(['type' => 'FeatureCollection', 'features' => [$f('9986', '1', $ele(0))]]));
    $svc->gravar($arquivo, 'ele.geojson', $curador, null, $etapa);
    $idEle = DB::table('lotes')->where('importacao_id', $imp->id)->where('quadra', '9986')->value('id');
    file_put_contents($arquivo, json_encode(['type' => 'FeatureCollection', 'features' => [$f('9985', '1', $ele(0.5)), $f('9985', '2', $ele(1.0))]]));
    $r = app(EtapaDoBairro::class)->classificar($svc->lerArquivo($arquivo, 'eles.geojson')['linhas'], $bairro);
    confere($r['tipos'][0] === 'sobre' && $r['sobre'][0]['cobre_id'] === $idEle && $r['sobre'][0]['porcento'] === 42, 'o que avança sobre o vizinho é apontado, com a porcentagem certa');
    confere($r['tipos'][1] === 'novo', 'o que se encaixa na reentrância do vizinho é novo');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
    @unlink($arquivo);
}
