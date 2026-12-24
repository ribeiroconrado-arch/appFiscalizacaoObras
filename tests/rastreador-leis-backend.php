<?php
// Diagnóstico local, numa transação DESFEITA no fim e sem acessar a internet
// (a Câmara e o Dioprima são simulados). O rastreador de leis de zoneamento (24/12/2026).
//
//   php tests/rastreador-leis-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Models\Legislacao;
use App\Services\LeisAcompanhadas;
use App\Services\RastreadorDeLeis;
use App\Services\RastreadorDoDioprima;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }

config(['cache.default' => 'array']);   // não mexe na data da última consulta de verdade
Http::preventStrayRequests();
$normas = $projetos = []; $status = 200; $pedidos = [];
// O Dioprima: código da edição => texto do PDF (null = o arquivo não é PDF). Duas por página, da mais nova para a mais velha.
$edicoes = array_fill_keys(range(8540, 8553), ''); $statusDiario = 200; $lidas = [];
$programas = ['services.pdftotext' => PHP_BINARY, 'services.pdftoppm' => PHP_BINARY, 'services.tesseract' => PHP_BINARY];
config($programas);   // só precisam existir: quem responde é o Process::fake
// As páginas em imagem: edição => página => o que o tesseract lê (null = falha). $reconhecidas: as que foram pedidas.
$imagens = $reconhecidas = []; $idiomas = "List of available languages (2):\nosd\npor\n"; $naTela = null;
Process::preventStrayProcesses();
Process::fake(function ($p) use (&$edicoes, &$imagens, &$reconhecidas, &$idiomas, &$naTela) {
    $c = $p->command;
    if (in_array('--list-langs', $c, true)) { return Process::result($idiomas); }
    if (in_array('-singlefile', $c, true)) {
        $naTela = [(int) substr(file_get_contents($c[count($c) - 2]), 5), (int) $c[array_search('-f', $c, true) + 1]];
        return Process::result('');
    }
    if (in_array('--psm', $c, true)) {
        $reconhecidas[] = implode('/', $naTela);
        $t = $imagens[$naTela[0]][$naTela[1]] ?? null;
        return $t === null ? Process::result('', 'erro', 1) : Process::result($t);
    }
    return Process::result($edicoes[(int) substr(file_get_contents($c[4]), 5)]);
});
Http::fake(function ($r) use (&$normas, &$projetos, &$status, &$pedidos, &$edicoes, &$statusDiario, &$lidas) {
    if (str_contains($r->url(), 'www.primaveradoleste')) {
        if (preg_match('#fotos_downloads/(\d+)\.pdf$#', $r->url(), $m)) {
            $lidas[] = (int) $m[1];
            return Http::response($edicoes[(int) $m[1]] === null ? 'PK' : '%PDF-' . $m[1], $statusDiario);
        }
        krsort($edicoes);
        $pg = (int) basename($r->url());
        return Http::response(implode('', array_map(fn ($c) => "<section><b>Titulo:</b> Edição {$c} </section><a class=\"x\" data-codigo=\"{$c}\" title=\"v\"\n href=\"fotos_downloads/{$c}.pdf\">",
            array_slice(array_keys($edicoes), 2 * ($pg - 1), 2))), $statusDiario);
    }
    $pedidos[] = $r->url();
    $todas = str_contains($r->url(), '/norma/') ? $normas : $projetos;
    $pg = (int) $r['page'];
    return Http::response(['pagination' => ['next_page' => count($todas) > $pg ? $pg + 1 : null], 'results' => array_slice($todas, $pg - 1, 1)], $status);
});
$lei = fn (int $id, string $data, string $ementa) => ['id' => $id, '__str__' => "Lei {$id}", 'data' => $data, 'ementa' => $ementa, 'texto_integral' => "x/{$id}.pdf"];
$pl = fn (int $id, bool $anda, string $ementa) => ['id' => $id, '__str__' => "Projeto {$id}", 'data_apresentacao' => '2026-11-01', 'ementa' => $ementa, 'em_tramitacao' => $anda, 'texto_original' => ''];

echo "O que interessa\n";
$m = fn ($t) => RastreadorDeLeis::motivo($t);
confere(str_starts_with($m('Altera o Anexo I da Lei nº 497 de 1998'), 'Trata') && str_starts_with($m('Uso e OCUPAÇÃO DO SOLO'), 'Trata'), 'Lei 497 e uso do solo');
confere(str_starts_with($m('Aprova o loteamento X'), 'Pode') && str_starts_with($m('Unificação de lotes'), 'Pode'), 'loteamento e unificação');
confere($m('Altera a Lei nº 1.497') === null && $m('Parcelamento de débitos') === null, 'outra lei e dívida, não');

echo "O decreto dentro da edição\n";
$cab = "DIOPRIMA - Diário Oficial • Edição 1\n"; $enche = str_repeat("Portaria de férias do servidor. ", 20) . "\n";
$aprova = fn (string $z, string $extra = '') => "DECRETO Nº 2.900 DE 05 DE JANEIRO DE 2027\n“Aprova o Projeto de Loteamento que especifica.”\nArtigo 1º - Fica aprovado, denominado: LOTEAMENTO “JARDIM TES-\nTE”, com área\nQUADRAS LOTES ZONA\n1 01, 02 e 03 {$z}\n{$cab}\n2 TODOS ZC2\n{$extra}";
$d = RastreadorDoDioprima::decretos($enche . $aprova('ZR2') . "PORTARIA Nº 9/2027\nNomeia fulano.\n");
confere(count($d) === 1 && $d[0]['numero'] === 2900 && $d[0]['data'] === '2027-01-05' && $d[0]['motivo'] === 'Traz a zona por quadra e lote (ZC2, ZR2)', 'acha o decreto, a data e as zonas, por cima da quebra de página');
confere(str_ends_with($d[0]['ementa'], 'LOTEAMENTO JARDIM TESTE.'), 'diz qual é o loteamento');
$d = RastreadorDoDioprima::decretos("DECRETO Nº 2.901 DE 06 DE MARÇO DE 2027\n“ALTERA O DECRETO Nº 2.900 E DÁ OUTRAS PROVIDÊNCIAS”\nintegram o Projeto de Loteamento\nA L V A R Á D E L I C E N Ç A\n7 1 a 9 ZEIS 2\n");
confere($d[0]['motivo'] === 'Traz a zona por quadra e lote (ZEIS2)' && $d[0]['data'] === '2027-03-06', 'tabela que saiu longe do decreto que altera');
confere(RastreadorDoDioprima::decretos("DECRETO Nº 2.902 DE 07 DE ABRIL DE 2027\n“Abre crédito suplementar.”\n") === []
    && RastreadorDoDioprima::decretos("LEI Nº 2.700 DE 07 DE ABRIL DE 2027\n“Altera o zoneamento.”\n1 2 ZR1\n") === [], 'crédito não interessa; lei vem pela Câmara');

DB::beginTransaction();
try {
    DB::table('leis_rastreadas')->delete();
    DB::table('dioprima_edicoes')->delete();
    $svc = app(RastreadorDeLeis::class);
    $sit = fn (int $id) => DB::table('leis_rastreadas')->where('sapl_id', $id)->value('situacao');

    echo "Primeira consulta\n";
    $normas = [$lei(1, '2026-10-26', 'Altera a Lei nº 497'), $lei(2, '2026-11-20', 'Altera o zoneamento'), $lei(3, '2026-11-21', 'Denomina praça')];
    $projetos = [$pl(8, true, 'Altera o zoneamento'), $pl(9, false, 'Altera o zoneamento')];
    confere($svc->rastrear() === 2, 'avisa a lei nova e o projeto em andamento');
    confere($sit(1) === 'historico' && $sit(9) === 'historico' && $sit(3) === null, 'o que já está no texto e o projeto encerrado ficam sem aviso');
    confere(count($pedidos) === 5, 'lê todas as páginas');
    confere(count($svc->avisos()) === 2 && $svc->avisos()[0]['url'] === 'https://sapl.primaveradoleste.mt.leg.br/norma/2', 'o aviso leva à página da lei');

    echo "Consultas seguintes\n";
    $lido = $svc->avisos()[0]['leitura_id'];
    confere($svc->rastrear() === 0, 'nada mudou, nenhum aviso repetido');
    $normas[1]['ementa'] = 'Altera o zoneamento (retificada)';
    $normas[] = $lei(4, '2019-07-10', 'Substitui o anexo I da Lei nº 497');
    confere($svc->rastrear() === 2 && $sit(2) === 'corrigida' && $sit(4) === 'corrigida', 'lei corrigida avisa, também a antiga');
    confere($svc->avisos()[0]['leitura_id'] !== $lido, 'e volta como não lida');

    echo "Falha\n";
    $status = 503; $antes = DB::table('leis_rastreadas')->count();
    $caiu = false; try { $svc->rastrear(); } catch (RuntimeException) { $caiu = true; }
    confere($caiu && DB::table('leis_rastreadas')->count() === $antes, 'site fora do ar: nada muda');
    Cache::forever('rastreador-leis:ultima', now()->subDays(8)->toIso8601String());
    Cache::forever('rastreador-leis:ultima-dioprima', now()->toIso8601String());
    $svc->seVencido();
    confere($svc->avisos()[0]['titulo'] === 'O rastreador de leis está parado', 'oito dias sem resposta: diz que está parado');
    $n = count($pedidos); $svc->seVencido();
    confere(count($pedidos) === $n, 'e não insiste na mesma hora');

    echo "Dioprima\n";
    Cache::forever('rastreador-leis:ultima', now()->toIso8601String());
    DB::table('leis_rastreadas')->delete(); $lidas = [];
    $edicoes += [8555 => $enche . $aprova('ZR2'), 8556 => $enche, 8558 => null, 8559 => "só carimbo\f"];
    $r = $svc->rastrearDiario(3);
    confere($r === ['avisos' => 1, 'faltam' => 1] && $lidas === [8555, 8556, 8558], 'lê as novas em ordem, até o limite da vez');
    $r = $svc->rastrearDiario(3);
    confere($r === ['avisos' => 0, 'faltam' => 0] && $lidas === [8555, 8556, 8558, 8559, 8559], 'na seguinte, só o que faltou');
    $a = $svc->avisos();
    confere($a[0]['titulo'] === 'Decreto novo: Decreto 2.900/2027' && str_ends_with($a[0]['url'], '/fotos_downloads/8555.pdf') && str_contains($a[0]['texto'], '(Edição 8555)'), 'o aviso leva à edição');
    confere(count($a) === 3 && str_contains($a[1]['texto'], 'a página 1 em imagem não deu leitura') && str_contains($a[2]['texto'], 'não é um PDF'), 'edição que não deu para ler também avisa');
    $edicoes[8560] = $enche . $aprova('ZR2'); $edicoes[8561] = $enche . $aprova('ZC1');
    confere($svc->rastrearDiario(1)['avisos'] === 0, 'decreto republicado igual não repete o aviso');
    confere($svc->rastrearDiario(1)['avisos'] === 1 && str_starts_with($svc->avisos()[0]['titulo'], 'Decreto publicado de novo'), 'republicado com outra zona, avisa');
    $edicoes[8557] = $enche . "DECRETO Nº 2.903 DE 08 DE MAIO DE 2027\n“Altera o zoneamento.”\n";
    confere($svc->rastrearDiario(3)['avisos'] === 1, 'edição enviada com atraso, no meio das já lidas, não escapa');
    $edicoes[8562] = $enche; $statusDiario = 503;
    $caiu = false; try { $svc->rastrearDiario(3); } catch (RuntimeException) { $caiu = true; }
    confere($caiu && ! DB::table('dioprima_edicoes')->where('codigo', 8562)->exists(), 'site fora do ar: a edição fica para depois');
    config(['services.pdftotext' => 'programa-que-nao-existe']); $statusDiario = 200;
    $caiu = false; try { $svc->rastrearDiario(3); } catch (RuntimeException $e) { $caiu = str_contains($e->getMessage(), 'poppler-utils'); }
    Cache::forever('rastreador-leis:ultima-dioprima', now()->subDays(8)->toIso8601String());
    confere($caiu && $svc->avisos()[0]['titulo'] === 'O rastreador do Dioprima está parado', 'sem o pdftotext, para e diz que está parado');

    echo "Páginas em imagem\n";
    // Fundo cinza (200), uma linha deitada, uma em pé e uma letra (5 x 8) escuras.
    $folha = array_fill(0, 100, str_repeat(chr(200), 100));
    $folha[10] = str_repeat(chr(20), 100);
    foreach (range(20, 99) as $y) { $folha[$y][50] = chr(20); }
    foreach (range(40, 47) as $y) { $folha[$y] = substr_replace($folha[$y], str_repeat(chr(90), 5), 5, 5); }
    $limpa = RastreadorDoDioprima::semGrade("P5\n100 100\n255\n" . implode('', $folha));
    confere(strlen($limpa) === 15 + 10000 && substr_count($limpa, "\0", 15) === 40 && substr_count($limpa, "\xFF", 15) === 9960, 'apaga a grade da tabela e o fundo cinza, e deixa a letra');
    confere(RastreadorDoDioprima::semGrade('outra coisa') === 'outra coisa', 'imagem de outro tipo passa como veio');
    config($programas); DB::table('leis_rastreadas')->delete(); DB::table('dioprima_edicoes')->delete(); DB::table('dioprima_paginas')->delete();
    $edicoes = array_fill_keys(range(8540, 8553), ''); $reconhecidas = [];
    $carimbo = "DIOPRIMA - Diário Oficial\n"; $faltam = fn () => DB::table('dioprima_paginas')->count();
    $edicoes[8601] = "{$enche}\f{$carimbo}\f{$carimbo}\f{$enche}\f";
    [$frente, $tabela] = explode('QUADRAS LOTES ZONA', $aprova('ZR2'));
    $imagens[8601] = [2 => $carimbo . $frente, 3 => $carimbo . 'QUADRAS LOTES ZONA' . $tabela];
    $r = $svc->rastrearDiario(5, 0);
    confere($r === ['avisos' => 0, 'faltam' => 1] && $faltam() === 2 && $reconhecidas === [], 'sem tempo, a página fica na fila e a edição não conta como lida');
    $r = $svc->rastrearDiario(5);
    $a = $svc->avisos();
    confere($r === ['avisos' => 1, 'faltam' => 0] && $reconhecidas === ['8601/2', '8601/3'] && $faltam() === 0, 'lê só as páginas em imagem');
    confere(str_contains($a[0]['texto'], '(ZC2, ZR2)') && str_contains($a[0]['texto'], 'JARDIM TESTE') && str_contains(DB::table('leis_rastreadas')->value('ementa'), 'lido de página em imagem'),
        'o decreto numa página e as zonas na outra dão um aviso só, que diz de onde foi lido');
    confere($svc->rastrearDiario(5) === ['avisos' => 0, 'faltam' => 0] && count($reconhecidas) === 2, 'e não lê de novo');

    $edicoes[8602] = str_replace('2.900', '2.910', "{$enche}{$frente}") . "\f{$carimbo}\f"; $imagens[8602] = [2 => 'QUADRAS LOTES ZONA' . $tabela];
    confere($svc->rastrearDiario(5, 0)['avisos'] === 1 && str_contains($svc->avisos()[0]['texto'], 'Pode afetar'), 'decreto em texto avisa na hora, sem esperar as imagens');
    confere($svc->rastrearDiario(5)['avisos'] === 1 && str_starts_with($svc->avisos()[0]['titulo'], 'Decreto novo: Decreto 2.910') && str_contains($svc->avisos()[0]['texto'], '(ZC2, ZR2)')
        && ! str_contains(DB::table('leis_rastreadas')->where('sapl_id', 202702910)->value('ementa'), 'lido de página'), 'a tabela em imagem completa o aviso, e ele não vira "publicado de novo"');

    $edicoes[8603] = str_repeat("{$carimbo}\f", 3); $edicoes[8604] = "{$carimbo}\f"; $reconhecidas = [];
    $imagens[8603] = [1 => 'a', 2 => null, 3 => 'c']; $imagens[8604] = [1 => 'x'];
    $svc->rastrearDiario(5);
    confere($reconhecidas === ['8604/1', '8603/1', '8603/2', '8603/2', '8603/3'], 'a edição com menos imagens vai primeiro; página que falha tem duas chances');
    confere(DB::table('dioprima_edicoes')->where('codigo', 8603)->value('erro') === 'a página 2 em imagem não deu leitura' && ! DB::table('dioprima_edicoes')->where('codigo', 8604)->value('erro'), 'e a que não deu para ler aparece no sino');

    $edicoes[8605] = "{$carimbo}\f"; $imagens[8605] = [1 => $aprova('ZR1')]; $falta = null;
    $tenta = function () use ($svc, &$falta) { try { $svc->rastrearDiario(5); $falta = null; } catch (RuntimeException $e) { $falta = $e->getMessage(); } return $falta; };
    config(['services.tesseract' => 'programa-que-nao-existe']);
    confere(str_contains($tenta(), 'pacote tesseract-ocr)') && $faltam() === 1, 'sem o tesseract, diz o que falta e guarda a página');
    config($programas); $idiomas = "eng\n";
    confere(str_contains($tenta(), 'tesseract-ocr-por') && $faltam() === 1, 'e também sem o português dele');
    $idiomas = "eng\r\npor\r\n";
    confere($tenta() === null && $faltam() === 0 && DB::table('leis_rastreadas')->where('motivo', 'like', '%ZR1%')->exists(), 'instalado, lê o que ficou esperando');

    echo "Leis da aba Legislação\n";
    $num = fn (string $n, string $nome, ?int $ano = null) => implode(', ', array_column(LeisAcompanhadas::numeros($n, $nome, $ano), 'rotulo'));
    confere($num('1.420', 'Lei 1.420/14 e Dec. 1.450/14 - RESID. SÓLIDOS', 2014) === 'Lei 1.420/2014, Decreto 1.450/2014'
        && $num('LC 001/2023', 'Código de Obras') === 'Lei Complementar 1/2023' && $num('723', 'Sossego', 2002) === 'Lei 723/2002'
        && $num('Lei 500/1998', 'Lei 500/98 - CÓD. POSTURAS', 1998) === 'Lei 500/1998', 'lê o número do jeito que foi cadastrado');
    DB::table('legislacoes')->update(['ativa' => false, 'numero' => DB::raw("concat('x', id)")]);
    $nova = fn (string $modulo, string $numero, string $nome) => Legislacao::withoutEvents(fn () => Legislacao::create(['modulo' => $modulo, 'numero' => $numero, 'nome' => $nome, 'ativa' => true]));
    $sossego = $nova('posturas', 'Lei 723/2002', 'Sossego'); $codigo = $nova('obras', 'LC 001/2023', 'Código de Obras');
    $la = app(LeisAcompanhadas::class);
    $cita = fn (string $t) => array_map(fn ($c) => $c['rotulo'] . ($c['altera'] ? ' altera' : ''), $la->citadas($t));
    confere($cita('Altera o art. 98 da Lei Complementar nº 001/2023') === ['Lei Complementar 1/2023 altera'] && $cita('Altera a Lei Complementar nº 01, de 15 de dezembro de 2023') !== [], 'lei complementar pelo número e ano');
    confere($cita('Altera a Lei nº 1.285, de 01 de fevereiro de 2023') === [] && $cita('Altera a Lei Complementar nº 1, de 3 de maio de 2019') === [], 'dia do mês e complementar de outro ano, não');
    confere($cita('Regulariza o que está em desacordo com a Lei Municipal n° 723, de 16 de abril de 2002') === ['Lei 723/2002'], 'citar não é alterar');
    confere($cita('Altera os artigos 722 e 723 da Lei nº 900/2010') === [] && $cita('Nos termos da Lei Federal nº 723/2002') === [] && $cita('Altera a Lei nº 1.723/2002') === [], 'número de artigo, lei federal e outra lei, não');
    confere(array_keys($la->interesse('Atualiza o valor da Unidade Padrão Fiscal')) === ['obras', 'posturas'] && array_keys($la->interesse('Dispõe sobre caçambas de entulho')) === ['posturas']
        && array_keys($la->interesse('Disciplina a construção de calçadas')) === ['obras'] && $la->interesse('Denomina praça') === [], 'assunto de cada módulo, e a UPF nos dois');

    DB::table('leis_rastreadas')->delete(); DB::table('dioprima_edicoes')->delete(); $status = 200;
    $dia = fn (int $n) => now()->subDays($n)->toDateString();
    $normas = [$lei(20, '2019-12-04', 'Altera a Lei nº 723, de 16 de abril de 2002'), $lei(21, $dia(20), 'Revoga a Lei nº 723/2002'), $lei(22, $dia(10), 'Altera a Lei nº 1.820, de 2019'), $lei(23, $dia(5), 'Denomina praça')];
    $projetos = [$pl(24, true, 'Altera a Lei Complementar nº 1/2023')];
    $ler = function () use (&$svc) { $svc = app(RastreadorDeLeis::class); return $svc->rastrear(); };
    confere($ler() === 2 && $sit(20) === 'historico' && $sit(21) === 'nova' && $sit(22) === null, 'cadastrou a lei: o recente avisa, o antigo só fica registrado');
    confere(count($svc->avisos('posturas', false, false)) === 1 && str_starts_with($svc->avisos('posturas', false, false)[0]['texto'], 'Altera ou revoga a Lei 723/2002, cadastrada na Legislação')
        && array_column($svc->avisos('obras', false, false), 'titulo') === ['Projeto na Câmara: Projeto 24'], 'cada módulo recebe o seu');
    $m = $svc->mudancasPorLei();
    confere(count($m[$sossego->id]) === 2 && $m[$sossego->id][0]['altera'] && $m[$codigo->id][0]['projeto'], 'a aba da lei mostra tudo o que mexeu nela');
    confere($ler() === 0, 'nada mudou, nenhum aviso repetido');
    $ambulantes = $nova('posturas', 'Lei 1.820/19', 'Ambulantes');
    app(RastreadorDeLeis::class)->seVencido();
    confere($sit(22) === null, 'na mesma hora ainda não consulta de novo');
    Cache::forget('rastreador-leis:ultima:vez'); app(RastreadorDeLeis::class)->seVencido();
    confere($sit(22) === 'nova' && isset(app(RastreadorDeLeis::class)->mudancasPorLei()[$ambulantes->id]), 'lei cadastrada depois: olha para trás sem esperar o dia seguinte');
    $ambulantes->updateQuietly(['ativa' => false]);
    confere(! isset(app(RastreadorDeLeis::class)->mudancasPorLei()[$ambulantes->id]) && count(app(RastreadorDeLeis::class)->avisos('posturas', false, false)) === 1, 'lei desativada deixa de avisar');
    DB::table('leis_rastreadas')->insert(['fonte' => 'norma', 'sapl_id' => 30, 'titulo' => 'Lei 30', 'data' => $dia(1), 'ementa' => 'Aprova o plano diretor', 'motivo' => 'Pode afetar o zoneamento', 'assinatura' => 'z', 'situacao' => 'nova', 'avisada_em' => now()]);
    confere(count($svc->avisos('obras', true, false)) === 2 && count($svc->avisos('obras', false, false)) === 1, 'o que é só de zoneamento continua só com o curador');
    config($programas); $statusDiario = 200;
    $edicoes = array_fill_keys(range(8540, 8553), '') + [8570 => $enche . "DECRETO Nº 2.950 DE 14 DE JANEIRO DE 2027\n“Atualiza o valor da Unidade Padrão Fiscal do Muni-\ncípio”.\n"];
    confere($svc->rastrearDiario(5)['avisos'] === 1 && str_contains(json_encode($svc->avisos('posturas', false, false), JSON_UNESCAPED_UNICODE), 'Trata da UPF'), 'o decreto da UPF, no Dioprima');

    echo "Palavras do administrador\n";
    foreach (App\Support\Modulo::todos() as $q) { LeisAcompanhadas::gravarPalavras($q, []); }
    $adm = User::where('ativo', true)->get()->first(fn (User $u) => $u->isAdmin());
    $gravar = function (User $u, array $palavras) use ($app) {
        Illuminate\Support\Facades\Auth::login($u);
        $r = Illuminate\Http\Request::create('/api/legislacao/rastreador', 'POST', ['palavras' => $palavras]); $r->setUserResolver(fn () => $u);
        try { return app(App\Http\Controllers\LegislacaoController::class)->salvarPalavras($r)->status(); }
        catch (Illuminate\Validation\ValidationException $e) { return $e->getMessage(); }
    };
    $modAdm = App\Support\Modulo::ativo($adm); $outroMod = $modAdm === 'obras' ? 'posturas' : 'obras';
    confere($gravar($adm, ['Piscina', ' food  truck ', 'PISCINA']) === 200 && LeisAcompanhadas::palavras($modAdm) === ['Piscina', 'food truck']
        && LeisAcompanhadas::palavras($outroMod) === [], 'grava no módulo aberto, sem repetir');
    confere(str_contains((string) $gravar($adm, ['Lei municipal']), 'quase toda lei') && str_contains((string) $gravar($adm, ['m2']), 'curta demais')
        && LeisAcompanhadas::palavras($modAdm) === ['Piscina', 'food truck'], 'palavra que avisaria de tudo é recusada');
    $comum = (new User)->forceFill(['id' => 0, 'ativo' => true, 'perfil' => 'comum', 'tipo_usuario' => 'agente']);
    confere($gravar($comum, ['muro']) === 403, 'só o administrador muda');
    LeisAcompanhadas::gravarPalavras($modAdm, ['Piscina', 'food truck', 'construção', 'animal', 'bar']);
    $la = app(LeisAcompanhadas::class); $traz = fn (string $t) => str_contains($la->interesse($t)[$modAdm] ?? '', 'palavras do rastreador');
    confere($traz('Regula PISCINAS coletivas') && $traz('Dos food trucks') && $traz('Novas construções') && $traz('Cuidado de animais'), 'acento, maiúscula e plural não importam');
    confere(! $traz('Incentiva o barco') && ! $traz('Piscinão da cidade') && ! isset($la->interesse('Regula piscinas')[$outroMod]), 'só a palavra inteira, e só no módulo dela');
    $normas = [$lei(40, $dia(30), 'Regula piscinas'), $lei(41, '2019-05-05', 'Regula piscinas de clubes')]; $projetos = [];
    LeisAcompanhadas::gravarPalavras($modAdm, ['Piscina']);
    app(RastreadorDeLeis::class)->consultarJa();
    confere($sit(40) === 'nova' && $sit(41) === 'historico', 'palavra nova: relê a Câmara na hora e avisa só do recente');
    $avisa = fn () => in_array('Lei nova: Lei 40', array_column(app(RastreadorDeLeis::class)->avisos($modAdm, false, false), 'titulo'), true);
    $antes = $avisa(); LeisAcompanhadas::gravarPalavras($modAdm, []);
    confere($antes && ! $avisa(), 'tirou a palavra, o aviso some');

    echo "Quem recebe\n";
    $tem = function (User $u) use ($app) {
        Illuminate\Support\Facades\Auth::login($u);
        $r = Illuminate\Http\Request::create('/api/notificacoes'); $r->setUserResolver(fn () => $u);
        $d = $app->call([app(App\Http\Controllers\PainelController::class), 'notificacoes'], ['request' => $r])->getData(true);
        return array_column(array_filter($d['notificacoes'], fn ($a) => ($a['tipo'] ?? '') === 'lei'), 'titulo');
    };
    $todos = User::where('ativo', true)->get();
    $curador = $todos->first(fn (User $u) => $u->podeCurarCadastro() && $u->canEdit() && App\Support\Modulo::ativo($u) === 'obras');
    confere($curador && in_array('Lei nova: Lei 30', $tem($curador), true), 'o curador, com o zoneamento');
    $outro = $todos->first(fn (User $u) => ! $u->podeCurarCadastro());
    $outro->forceFill(['perfil' => 'comum', 'tipo_usuario' => 'agente']);
    confere($outro->canEdit() && in_array('Projeto na Câmara: Projeto 24', $tem($outro), true) && ! in_array('Lei nova: Lei 30', $tem($outro), true), 'o agente, só as leis do módulo dele');
    $outro->forceFill(['perfil' => 'viewer']);
    confere($tem($outro) === [], 'quem só consulta, nada');
} finally {
    DB::rollBack();
}
echo "\n{$ok} conferências.\n";
