<?php
// Diagnóstico local, numa transação DESFEITA no fim e sem acessar a internet
// (a Câmara e o Dioprima são simulados). O rastreador de leis de zoneamento (24/12/2026).
//
//   php tests/rastreador-leis-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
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
config(['services.pdftotext' => PHP_BINARY]);   // só precisa existir: quem responde é o Process::fake
Process::preventStrayProcesses();
Process::fake(function ($p) use (&$edicoes) { return Process::result($edicoes[(int) substr(file_get_contents($p->command[4]), 5)]); });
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
    $edicoes += [8555 => $enche . $aprova('ZR2'), 8556 => $enche, 8558 => null, 8559 => 'só carimbo'];
    $r = $svc->rastrearDiario(3);
    confere($r === ['avisos' => 1, 'faltam' => 1] && $lidas === [8555, 8556, 8558], 'lê as novas em ordem, até o limite da vez');
    $r = $svc->rastrearDiario(3);
    confere($r === ['avisos' => 0, 'faltam' => 0] && $lidas === [8555, 8556, 8558, 8559], 'na seguinte, só o que faltou');
    $a = $svc->avisos();
    confere($a[0]['titulo'] === 'Decreto novo: Decreto 2.900/2027' && str_ends_with($a[0]['url'], '/fotos_downloads/8555.pdf') && str_contains($a[0]['texto'], '(Edição 8555)'), 'o aviso leva à edição');
    confere(count($a) === 3 && str_contains($a[1]['texto'], 'só imagem') && str_contains($a[2]['texto'], 'não é um PDF'), 'edição que não deu para ler também avisa');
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

    echo "Quem recebe\n";
    $tem = function (User $u) use ($app) {
        Illuminate\Support\Facades\Auth::login($u);
        $r = Illuminate\Http\Request::create('/api/notificacoes'); $r->setUserResolver(fn () => $u);
        $d = $app->call([app(App\Http\Controllers\PainelController::class), 'notificacoes'], ['request' => $r])->getData(true);
        return (bool) array_filter($d['notificacoes'], fn ($a) => ($a['tipo'] ?? '') === 'lei');
    };
    $todos = User::where('ativo', true)->get();
    $curador = $todos->first(fn (User $u) => $u->podeCurarCadastro() && $u->canEdit() && App\Support\Modulo::ativo($u) === 'obras');
    $outro = $todos->first(fn (User $u) => ! $u->podeCurarCadastro());
    confere($curador && $tem($curador), 'o curador');
    confere($outro && ! $tem($outro), 'e mais ninguém');
} finally {
    DB::rollBack();
}
echo "\n{$ok} conferências.\n";
