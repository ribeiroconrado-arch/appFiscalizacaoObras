<?php
// Diagnóstico local explícito: tudo roda numa transação DESFEITA no fim.
//
//   php tests/erros-cadastro-backend.php
//
// Cobre a aba "Erros do cadastro" da conferência: as regras (sem banco), o
// andamento de cada caso, a baixa sozinha quando o cadastro muda, o que sai da
// fila do mapa, a permissão e a planilha.

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Cadastro\ErrosDoCadastro as E;
use App\Cadastro\LeitorXlsx;
use App\Models\User;
use App\Services\PendenciasDoCadastro;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $cond, string $o_que): void {
    global $ok;
    if (! $cond) { throw new RuntimeException('FALHOU: ' . $o_que); }
    $ok++;
    echo "  ok  {$o_que}\n";
}
$im = fn (string $i, $a, $t, $f, $d, $e, $s = 'Normal', $r = 'RUA A') => ['inscricao' => $i, 'isencao' => $s, 'area' => $a,
    'testada' => $t, 'fundo' => $f, 'direito' => $d, 'esquerdo' => $e, 'logradouro' => $r];

// ── regras ──
$r = E::doBairro([
    $im('019990010001000', 1200, 80, 80, 150, 150), $im('019990010002000', 600, 15, 15, 30, 30),
    $im('019990010003000', 300, 10, 10, 30, 30), $im('019990010004000', 300, 10, 10, 0, 30),
    $im('019990010005000', 0, 10, 10, 30, 30), $im('019990010006000', 9000, 10, 10, 30, 30, 'Inativo'),
    $im('019990010007000', 600, 15, 15, 40, 40), $im('019990010007001', 300, 7.5, 7.5, 40, 40), $im('019990010007002', 300, 10, 10, 30, 30),
    $im('019990010008000', 150, 10, 10, 30, 30), $im('019990010008001', 150, 10, 10, 30, 30),
]);
confere(($r['019990010001000']['tipo'] ?? '') === 'digito' && $r['019990010001000']['prioridade'] === 1, 'zero que falta na área: dígito, prioridade alta');
confere(($r['019990010002000']['tipo'] ?? '') === 'nao_cabe', 'área maior que o retângulo das medidas');
confere(! isset($r['019990010003000']), 'imóvel que fecha não entra');
confere($r['019990010004000']['tipo'] === 'sem_medidas' && $r['019990010005000']['tipo'] === 'sem_area', 'medida e área que faltam');
confere(! isset($r['019990010006000']), 'inativo não entra');
confere(($r['019990010007000']['tipo'] ?? '') === 'mae_sem_baixa', 'original sem baixa depois do desmembramento');
confere(! isset($r['019990010008000']) && ! isset($r['019990010008001']), 'duas frações do mesmo terreno não são erro de área');

$lote = [$im('019990010001000', 450, 10, 10, 30, 30), $im('019990010002000', 300, 10, 10, 30, 30), $im('019990010003000', 300, 15, 10, 30, 30)];
$lote[0]['area'] = 270;
$m = E::doBairro($lote, ['019990010001000' => ['desenho' => 300.0, 'cadastro' => 270.0], '019990010002000' => ['desenho' => 330.0, 'cadastro' => 300.0],
    '019990010003000' => ['desenho' => 340.0, 'cadastro' => 300.0]], [], true);
confere($m['019990010001000']['tipo'] === 'area_errada' && $m['019990010001000']['prioridade'] === 1, 'mapa e medidas batem: a área é a errada');
confere($m['019990010002000']['tipo'] === 'mapa_diferente' && $m['019990010002000']['prioridade'] === 3, 'medidas e área batem: pode ser o mapa, prioridade baixa');
confere($m['019990010003000']['tipo'] === 'nada_bate', 'nenhum par bate');
$comum = [];
for ($i = 1; $i <= 4; $i++) { $comum[] = $im('01999001000900' . $i, 75, 10, 10, 30, 30); }
$f = E::doBairro($comum, [], ['019990010009001' => true, '019990010009002' => true], true);
confere(count($f) === 1 && $f['019990010009000']['tipo'] === 'fracao', 'terreno de frações vira um caso só');
$cond = [];
for ($i = 1; $i <= 30; $i++) { $cond[] = $im(sprintf('01999002%04d000', $i), $i <= 12 ? 900 : 300, 10, 10, 30, 30); }
confere(E::doBairro($cond)['019990020001000']['prioridade'] === 3, 'bairro em que "não cabe" é o padrão não enche a prioridade alta');

// ── banco e telas ──
$curador = User::query()->where('ativo', 1)->where('curador_cadastral', 1)->get()->first(fn ($u) => $u->podeCurarCadastro());
$outro = User::query()->where('ativo', 1)->where('curador_cadastral', 0)->first();
$ligado = DB::table('cadastro_bairros as b')->join('conferencias_bairro as c', 'c.codigo_bairro', '=', 'b.codigo')->first(['b.codigo'])
    ?? DB::table('cadastro_bairros')->whereNotNull('nome_gis')->first(['codigo', 'nome_gis']);
$bairroMapa = DB::table('lotes')->where('situacao', 'ativo')->distinct()->pluck('bairro')
    ->first(fn ($b) => isset((new App\Cadastro\BairrosDoDesenho())->codigos()[App\Cadastro\BairrosDoDesenho::chave((string) $b)]));
if (! $curador || ! $outro || ! $bairroMapa) { throw new RuntimeException('Faltam usuários ou bairro ligado ao cadastro no banco local.'); }
$codigo = (new App\Cadastro\BairrosDoDesenho())->codigos()[App\Cadastro\BairrosDoDesenho::chave($bairroMapa)];
$pre = PendenciasDoCadastro::prefixo((string) $codigo);

$http = function (User $u, string $metodo, string $url, array $dados = []) use ($app) {
    auth()->guard('web')->setUser($u);
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $req = Request::create($url, $metodo, $metodo === 'GET' ? $dados : [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
        $metodo === 'GET' ? null : json_encode($dados));
    $req->setUserResolver(fn () => $u);
    // Só a rota e o controlador: sessão e CSRF são do navegador.
    $rota = app('router')->getRoutes()->match($req);
    $app->instance('request', $req);
    try {
        return app('router')->prepareResponse($req, $rota->bind($req)->run());
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
    } catch (Illuminate\Validation\ValidationException $e) {
        return response()->json(['errors' => $e->errors()], 422);
    }
};
$json = fn ($r) => json_decode($r->getContent(), true);

DB::beginTransaction();
try {
    DB::table('cadastro_pendencias')->delete();
    DB::table('cadastro_externo_imoveis')->where('insc_digitos', 'like', $pre . '%')->update(['ausente_desde_carga_id' => DB::table('cadastro_cargas')->insertGetId(
        ['arquivo_nome' => 'teste', 'arquivo_sha256' => str_repeat('0', 64), 'status' => 'concluida', 'created_at' => now(), 'updated_at' => now()])]);
    $grava = function (string $i, array $c) use ($codigo) {
        DB::table('cadastro_externo_imoveis')->updateOrInsert(['inscricao' => App\Support\InscricaoImobiliaria::formatar($i)], $c + [
            'codigo_bairro' => $codigo, 'nome_bairro' => 'BAIRRO DO TESTE', 'isencao' => 'Normal', 'ausente_desde_carga_id' => null,
            'testada_m' => 80, 'medida_fundo' => 80, 'medida_lado_direito' => 150, 'medida_lado_esquerdo' => 150,
            'logradouro' => '=RUA DO TESTE', 'importado_em' => now(), 'updated_at' => now(), 'created_at' => now()]);
    };
    $a = $pre . '9980001000'; $b = $pre . '9980002000'; $c = $pre . '9980003000';
    $grava($a, ['area_terreno_m2' => 1200]); $grava($b, ['area_terreno_m2' => 120000]); $grava($c, ['area_terreno_m2' => 12000]);
    DB::table('conferencias_bairro')->where('codigo_bairro', $codigo)->orWhere('bairro', $bairroMapa)->delete();
    $svc = app(PendenciasDoCadastro::class);
    $caso = fn (string $i) => DB::table('cadastro_pendencias')->where('inscricao', $i)->first();

    confere($svc->atualizar((string) $codigo) === 2 && $caso($a)->tipo === 'digito' && ! $caso($c), 'verificação do bairro grava os dois casos');
    $svc->atualizar((string) $codigo);
    confere(DB::table('cadastro_pendencias')->count() === 2, 'verificar de novo não repete');

    confere($http($outro, 'GET', '/api/conferencias/cadastro')->getStatusCode() === 403
        && $http($outro, 'GET', '/conferencias/cadastro/planilha')->getStatusCode() === 403
        && $http($outro, 'POST', '/api/conferencias/cadastro/marcar', ['ids' => [1], 'situacao' => 'enviada'])->getStatusCode() === 403
        && $http($outro, 'POST', '/api/conferencias/cadastro/apontar', ['bairro' => $bairroMapa, 'inscricao' => $c])->getStatusCode() === 403,
        'quem não é curador não vê nem muda');
    $l = $json($http($curador, 'GET', '/api/conferencias/cadastro', ['bairro' => $bairroMapa]));
    confere($l['total'] === 2 && $l['contagens']['1'] === 2 && $l['linhas'][0]['tipo'] === E::TIPOS['digito'], 'a lista do bairro e as contagens');
    confere($json($http($curador, 'GET', '/api/conferencias/cadastro', ['busca' => App\Support\InscricaoImobiliaria::formatar($b)]))['total'] === 1, 'pesquisa pela inscrição com pontos');
    confere($http($curador, 'GET', '/api/conferencias/cadastro', ['bairro' => 'BAIRRO QUE NÃO EXISTE'])->getStatusCode() === 422, 'bairro sem ligação não vira "todos"');

    $id = (int) $caso($a)->id;
    confere($http($curador, 'POST', '/api/conferencias/cadastro/marcar', ['ids' => [$id], 'situacao' => 'certa'])->getStatusCode() === 422, '"está certo assim" exige o motivo');
    $http($curador, 'POST', '/api/conferencias/cadastro/marcar', ['ids' => [$id], 'situacao' => 'certa', 'motivo' => 'Conferido na planta do loteamento']);
    $svc->atualizar((string) $codigo);
    confere($caso($a)->situacao === 'certa', 'o que está certo não volta com o cadastro igual');
    $grava($a, ['area_terreno_m2' => 1201]);
    $svc->atualizar((string) $codigo);
    confere($caso($a)->situacao === 'aberta' && count(json_decode($caso($a)->historico, true)) === 2, 'volta quando o cadastro muda, com o histórico');

    $x = $http($curador, 'GET', '/conferencias/cadastro/planilha', ['bairro' => $bairroMapa]);
    $arq = tempnam(sys_get_temp_dir(), 'ec'); file_put_contents($arq, $x->getContent());
    $linhas = iterator_to_array((new LeitorXlsx($arq))->linhas(), false); unlink($arq);
    confere(count($linhas) === 3 && in_array('=RUA DO TESTE', $linhas[1], true), 'a planilha abre, com os dois casos, e texto com "=" continua texto');
    confere(! preg_match('/propriet|cpf|nome do/i', implode(' ', $linhas[0])), 'sem coluna de proprietário');
    $ate = (int) $x->headers->get('X-Ultimo-Caso');
    $http($curador, 'POST', '/api/conferencias/cadastro/marcar', ['todos' => true, 'bairro' => $bairroMapa, 'ate' => $ate, 'situacao' => 'enviada']);
    confere($caso($a)->situacao === 'enviada' && $caso($b)->situacao === 'enviada', 'marcar a planilha como enviada');
    confere($http($curador, 'POST', '/api/conferencias/cadastro/marcar', ['todos' => true, 'situacao' => 'certa', 'motivo' => 'tudo certo mesmo'])->getStatusCode() === 422, 'em conjunto só se marca como enviado');

    // ── filtros e PDF (31/12/2026) ──
    $svc->marcar([$id, (int) $caso($b)->id], 'aberta', null);
    // 23h30 de 10/12 em Mato Grosso já é dia 11 em UTC, que é o que o banco guarda.
    DB::table('cadastro_pendencias')->where('id', $id)->update(['origem' => 'curador', 'tipo' => 'curador', 'created_at' => '2026-12-11 03:30:00', 'motivo' => 'Testada a conferir na matrícula']);
    DB::table('cadastro_pendencias')->where('inscricao', $b)->update(['created_at' => '2026-12-20 15:00:00']);
    $tipoB = $caso($b)->tipo;
    $lista = fn (array $f) => $json($http($curador, 'GET', '/api/conferencias/cadastro', $f + ['bairro' => $bairroMapa]));
    confere($lista(['origem' => 'curador'])['total'] === 1 && $lista(['origem' => 'curador'])['linhas'][0]['encontrado_em'] === '10/12/2026', 'filtro de quem encontrou, com o dia de Mato Grosso');
    confere($lista(['de' => '2026-12-10', 'ate_dia' => '2026-12-10'])['total'] === 1 && $lista(['de' => '2026-12-11'])['total'] === 1 && $lista(['ate_dia' => '2026-12-09'])['total'] === 0, 'de e até contam o dia inteiro');
    $o = $lista(['origem' => 'curador'])['opcoes'];
    confere($o['total'] === 1 && $o['origem'] === ['curador' => 1, 'regra' => 1] && array_column($o['tipo'], 'n', 'tipo') === ['curador' => 1], 'cada escolha conta com o resto do filtro valendo');
    confere($json($http($curador, 'GET', '/api/conferencias/cadastro/opcoes', ['bairro' => $bairroMapa, 'tipo' => $tipoB]))['total'] === 1, 'as quantidades sem buscar a lista');
    confere(array_sum($lista(['origem' => 'curador'])['contagens']) === 1, 'os cartões seguem o filtro');
    confere($http($curador, 'GET', '/api/conferencias/cadastro', ['de' => '10/12/2026'])->getStatusCode() === 422, 'data fora do formato é recusada');
    foreach (['resumido', 'resposta'] as $modelo) {
        $p = $http($curador, 'GET', '/conferencias/cadastro/pdf', ['bairro' => $bairroMapa, 'modelo' => $modelo]);
        confere($p->getStatusCode() === 200 && str_starts_with((string) $p->getContent(), '%PDF'), "PDF {$modelo}");
    }
    confere($http($outro, 'GET', '/conferencias/cadastro/pdf', ['modelo' => 'resumido'])->getStatusCode() === 403
        && $http($outro, 'GET', '/api/conferencias/cadastro/opcoes')->getStatusCode() === 403, 'PDF e quantidades só para o curador');
    $caso3 = fn (int $n, string $motivo) => (object) ['id' => $n, 'inscricao' => $pre . '997' . str_pad((string) $n, 4, '0', STR_PAD_LEFT) . '000', 'nome_bairro' => null, 'tipo' => 'curador',
        'origem' => 'curador', 'motivo' => $motivo, 'conferir' => 'x', 'dados' => json_encode(['logradouro' => 'RUA A', 'numero' => $n === 2 ? null : (string) $n])];
    $tres = collect([$caso3(1, 'Mesmo problema'), $caso3(2, 'Mesmo problema'), $caso3(3, 'Outro')]);
    $res = App\Services\ErrosDoCadastroPdf::bairros($tres, 'resumido')[0];
    confere(count($res['linhas']) === 2 && $res['total'] === 3 && $res['linhas'][0]['endereco'] === 'RUA A, 1, s/n', 'o resumido junta o mesmo problema da mesma rua');
    confere(count(App\Services\ErrosDoCadastroPdf::bairros($tres, 'resposta')[0]['linhas']) === 3, 'o de resposta tem um imóvel por linha');
    confere(! str_starts_with($res['nome'], 'Bairro '), 'o nome do bairro sai do código da inscrição');
    $http($curador, 'POST', '/api/conferencias/cadastro/marcar', ['todos' => true, 'bairro' => $bairroMapa, 'origem' => 'curador', 'situacao' => 'enviada']);
    confere($caso($a)->situacao === 'enviada' && $caso($b)->situacao === 'aberta', 'marcar todos respeita os filtros');
    DB::table('cadastro_pendencias')->where('id', $id)->update(['origem' => 'regra', 'tipo' => 'digito']);
    $svc->marcar([(int) $caso($b)->id], 'enviada', null);

    $grava($a, ['area_terreno_m2' => 12000]);
    $svc->atualizar();
    confere($caso($a)->situacao === 'corrigida' && $caso($a)->situacao_motivo === 'O cadastro foi alterado' && $caso($b)->situacao === 'enviada', 'a carga corrigida fecha o caso sozinha, e só ele');
    $svc->marcar([$id], 'aberta', null);
    confere($caso($a)->situacao === 'corrigida', 'corrigido não se reabre à mão');

    // ── da fila do mapa para cá ──
    $f = App\Support\InscricaoImobiliaria::formatar($c);
    DB::table('conferencias_bairro')->insert(['bairro' => $bairroMapa, 'codigo_bairro' => $codigo, 'conferido_em' => now(), 'created_at' => now(), 'updated_at' => now(),
        'resultado' => json_encode(['bairro' => $bairroMapa, 'codigo_bairro' => $codigo, 'total_divergencias' => 1, 'casaram' => 0,
            'area_diferente' => [['lote_id' => 1, 'inscricao' => $f, 'quadra' => '998', 'lote' => '3', 'area_desenho' => 11998.5, 'area_cadastro' => 12000, 'diferenca' => -1.5]]])]);
    $pend = fn () => collect($json($http($curador, 'GET', '/api/conferencias'))['bairros'])->firstWhere('bairro', $bairroMapa)['divergencias'];
    confere($pend() === 1, 'antes: uma pendência na fila do mapa');
    $d = $json($http($curador, 'POST', '/api/conferencias/cadastro/apontar', ['bairro' => $bairroMapa, 'inscricao' => $f]));
    confere($d['erros_cadastro'] === [$c] && $pend() === 0 && $caso($c)->origem === 'curador', '"é erro do cadastro" sai da fila do mapa e entra na aba');
    $svc->atualizar((string) $codigo);
    confere($caso($c)->situacao === 'aberta' && $caso($c)->origem === 'curador', 'o apontado fica até o cadastro mudar');
    // A ficha da importação recebe as apontadas para tirá-las da conta das pendências.
    $imp = App\Models\ImportacaoLote::query()->first();
    if ($imp) {
        $ficha = function () use ($imp, $curador, $app, $json) {
            $req = Request::create('/api/importacoes/' . $imp->id);
            $req->setUserResolver(fn () => $curador);

            return $json($app->make(App\Http\Controllers\ImportacaoController::class)->mostrar($req, $imp->fresh()));
        };
        $imp->update(['bairro' => $bairroMapa, 'conferencia_cadastro' => ['codigo_bairro' => (string) $codigo, 'total_divergencias' => 1]]);
        confere($ficha()['erros_cadastro'] === [$c], 'a ficha da importação sabe o que já foi apontado');
        confere(($ficha()['erros_motivos'][$c] ?? '') === $caso($c)->motivo, 'e traz a observação de cada uma');
        $imp->update(['conferencia_cadastro' => null]);
        confere($ficha()['erros_cadastro'] === [], 'importação sem conferência: nada apontado');
    } else {
        echo "  --  sem importação no banco local: ficha não testada\n";
    }
    confere($http($curador, 'POST', '/api/conferencias/cadastro/apontar', ['bairro' => $bairroMapa, 'inscricao' => $pre . '9980009000'])->getStatusCode() === 422, 'só se aponta o que a conferência apontou');
    confere(($json($http($curador, 'GET', '/api/conferencias/bairro', ['bairro' => $bairroMapa]))['erros_motivos'][$c] ?? '') === $caso($c)->motivo, 'a conferência do bairro também traz a observação');
    $html = '';
    Illuminate\Support\Facades\View::composer('impressao.conferencia', function ($v) use (&$html) { $html = json_encode($v->getData()['grupos'], JSON_UNESCAPED_UNICODE); });
    $pdf = $http($curador, 'GET', '/conferencias/bairro/pdf', ['bairro' => $bairroMapa]);
    $g = json_decode($html, true)[0] ?? [];
    confere(str_starts_with((string) $pdf->getContent(), '%PDF') && ($g['tributario'] ?? 0) === 1 && ($g['pendentes'] ?? 1) === 0
        && $g['linhas'][0]['tributario'] === $caso($c)->motivo, 'o PDF separa o que está com o tributário e mostra a observação');
    $http($curador, 'POST', '/api/conferencias/cadastro/apontar', ['bairro' => $bairroMapa, 'inscricao' => $f, 'desfazer' => true]);
    confere($pend() === 1 && $caso($c)->origem === 'regra', 'devolver põe de volta na fila do mapa');
    $http($curador, 'POST', '/api/conferencias/cadastro/apontar', ['bairro' => $bairroMapa, 'inscricao' => $f]);
    $grava($c, ['area_terreno_m2' => 11998.5, 'testada_m' => 79.99, 'medida_fundo' => 79.99]);
    $svc->atualizar((string) $codigo);
    confere($pend() === 1 && $caso($c)->origem !== 'curador' || $caso($c)->situacao === 'corrigida', 'cadastro alterado: o apontamento acaba');
    // ── número do lote trocado no cadastro (24/12/2026) ──
    $e = $pre . '9980005000';
    $grava($e, ['area_terreno_m2' => 12000, 'lote' => '0008']);
    $svc->apontar($e, 'O campo lote do cadastro diz 8, e a inscrição é do lote 5');
    $svc->atualizar((string) $codigo);
    confere($caso($e)->situacao === 'aberta' && $caso($e)->origem === 'curador', 'número do lote ainda errado: o apontado continua');
    DB::table('cadastro_pendencias')->where('inscricao', $e)->update(['dados' => DB::raw("JSON_REMOVE(dados, '$.lote')")]);
    $svc->atualizar((string) $codigo);
    confere((json_decode($caso($e)->dados, true)['lote'] ?? '') === '0008' && $caso($e)->situacao === 'aberta', 'apontado antigo passa a guardar o número do lote');
    $grava($e, ['area_terreno_m2' => 12000, 'lote' => '0009']);
    $svc->atualizar((string) $codigo);
    confere($caso($e)->situacao === 'aberta', 'trocado por outro número errado: continua aberto');
    $grava($e, ['area_terreno_m2' => 12000, 'lote' => '0005']);
    $svc->atualizar((string) $codigo);
    confere($caso($e)->situacao === 'corrigida' && $caso($e)->situacao_motivo === 'O cadastro foi alterado', 'número do lote corrigido: fecha sozinho');
    confere(DB::table('auditoria')->where('tabela', 'cadastro_pendencias')->count() >= 5, 'as decisões ficam na trilha');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
}
