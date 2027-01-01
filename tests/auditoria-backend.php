<?php
// Diagnóstico local explícito: tudo roda numa transação DESFEITA no fim.
//
//   php tests/auditoria-backend.php
//
// A aba Auditoria: quem NÃO entra (o principal), a senha, o prazo, os filtros,
// o agrupamento, a planilha, o registro de acessos e downloads e a guarda de 1 ano.

require __DIR__.'/../vendor/autoload.php';
putenv('CACHE_LIMITER=array');   // limites de tentativa em memória: no padrão ficam em arquivo, fora da transação
$_ENV['CACHE_LIMITER'] = $_SERVER['CACHE_LIMITER'] = 'array';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array']);

use App\Models\User;
use App\Services\Auditoria;
use App\Services\RegistroDeAcesso;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $cond, string $o_que): void {
    global $ok;
    if (! $cond) { throw new RuntimeException('FALHOU: ' . $o_que); }
    $ok++;
    echo "  ok  {$o_que}\n";
}
const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/149.0 Safari/537.36';
/** Um pedido pela aplicação inteira. $nova: começa outra sessão. */
function pedir(?User $u, string $metodo, string $url, array $corpo = [], bool $nova = false, string $ip = '10.9.8.7'): Symfony\Component\HttpFoundation\Response {
    global $kernel, $app;
    $s = $app['session']->driver();
    if ($nova) { $s->flush(); }
    $s->put('_token', 'teste');
    Auth::forgetGuards();
    if ($u) { Auth::guard('web')->setUser($u->fresh()); }
    $req = Illuminate\Http\Request::create($url, $metodo, $corpo, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'teste',
        'HTTP_USER_AGENT' => CHROME, 'REMOTE_ADDR' => $ip]);
    $app->instance('request', $req);

    return $kernel->handle($req);
}
/** Zera os limites de tentativa (memória) e o cache (banco: a transação devolve). */
function limpar(): void { DB::table('cache')->delete(); Illuminate\Support\Facades\Cache::store('array')->flush(); }
$json = fn ($r) => json_decode($r->getContent(), true);

DB::beginTransaction();
try {
    $novo = fn (string $nome, string $mat, string $perfil, array $mais = []) => User::create(['name' => $nome, 'email' => $mat . '@exemplo.test', 'matricula' => $mat,
        'password' => 'x-teste-x-12345', 'perfil' => $perfil, 'tipo_usuario' => 'agente', 'ativo' => true] + $mais);
    $dono = $novo('Dona Teste', 'AUD01', 'admin');
    $admin = $novo('Outro Admin', 'AUD02', 'admin');
    $curador = $novo('Curador Teste', 'AUD03', 'comum', ['curador_cadastral' => true]);
    $rotas = [['GET', '/api/auditoria'], ['GET', '/api/auditoria/opcoes'], ['GET', '/api/auditoria/detalhe?inicio=1&fim=2'], ['GET', '/auditoria/planilha'], ['POST', '/api/auditoria/abrir']];

    echo "Quem não entra\n";
    foreach ($rotas as [$m, $u]) {
        confere(pedir(null, $m, $u, [], true)->getStatusCode() === 401, "sem login: {$u} recusa");
        confere(pedir($curador, $m, $u, ['senha' => 'x-teste-x-12345'], true)->getStatusCode() === 403, "curador: {$u} recusa");
        confere(pedir($admin, $m, $u, ['senha' => 'x-teste-x-12345'], true)->getStatusCode() === 403, "administrador não liberado: {$u} recusa");
    }
    confere(DB::table('auditoria')->where('user_id', $admin->id)->where('acao', 'tentou abrir')->count() === 1, 'a tentativa fica registrada, uma vez por minuto');
    $html = pedir($admin, 'GET', '/', [], true)->getContent();
    confere(str_contains($html, 'm-parametros') && ! str_contains($html, 'auditoria.js') && ! str_contains($html, 'par-auditoria'), 'a aba nem existe na página do administrador não liberado');
    confere(pedir($dono, 'GET', '/api/trilha')->getStatusCode() === 404, 'a consulta antiga da trilha não existe mais');

    echo "Liberação só no servidor\n";
    $externo = User::create(['name' => 'Topógrafo Teste', 'matricula' => 'AUD05', 'email' => 'aud05@exemplo.test', 'password' => 'x-teste-x-12345', 'perfil' => 'viewer', 'tipo_usuario' => 'topografo', 'ativo' => true]);
    confere(Artisan::call('auditoria:liberar', ['matricula' => 'AUD05']) === 1 && ! $externo->fresh()->ve_auditoria, 'externo não pode ser liberado');
    confere(Artisan::call('auditoria:liberar', ['matricula' => 'AUD01']) === 0 && $dono->fresh()->podeVerAuditoria(), 'administrador liberado pelo comando');
    confere(DB::table('auditoria')->where('tabela', 'users')->where('registro_id', $dono->id)->where('dados_novos', 'like', '%ve_auditoria%')->where('acao', 'alterou')->exists(), 'a liberação fica na trilha');
    $base = ['id' => $admin->id, 'name' => 'Outro Admin', 'matricula' => 'AUD02', 'perfil' => 'admin', 'tipo_usuario' => 'agente', 've_auditoria' => true];
    $rotaUsuario = collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with($r->getActionName(), 'ParametroController@salvarUsuario'));
    $r = pedir($admin, 'POST', '/' . $rotaUsuario->uri(), ['id' => $dono->id, 'name' => 'Dona Teste', 'matricula' => 'AUD01', 'senha' => 'trocada12345', 'senha_confirmation' => 'trocada12345'] + $base, true);
    confere($r->getStatusCode() === 422 && Illuminate\Support\Facades\Hash::check('x-teste-x-12345', $dono->fresh()->password), 'outro administrador não troca a senha de quem foi liberado');
    $r = pedir($admin, 'POST', '/' . $rotaUsuario->uri(), $base, true);
    confere($r->getStatusCode() === 200 && ! $admin->fresh()->ve_auditoria, 've_auditoria enviado junto é ignorado');
    confere(! str_contains(pedir($admin, 'GET', '/api/parametros', [], true)->getContent(), 've_auditoria'), 'quem não tem acesso não fica sabendo quem tem');
    confere(! str_contains(pedir($admin, 'GET', '/', [], true)->getContent(), 'us-auditoria'), 'nem vê a caixa no cadastro');

    echo "Liberação no cadastro, por quem já tem acesso\n";
    $salva = fn (User $quem, User $alvo, array $x) => pedir($quem, 'POST', '/' . $rotaUsuario->uri(), $x + ['id' => $alvo->id, 'name' => $alvo->name, 'matricula' => $alvo->matricula, 'perfil' => $alvo->perfil, 'tipo_usuario' => $alvo->tipo_usuario], true);
    $certa = ['minha_senha' => 'x-teste-x-12345'];
    confere($salva($dono, $curador, ['ve_auditoria' => true])->getStatusCode() === 422 && ! $curador->fresh()->ve_auditoria, 'sem a senha de quem libera, não libera');
    confere($salva($dono, $curador, ['ve_auditoria' => true, 'minha_senha' => 'errada'])->getStatusCode() === 422 && ! $curador->fresh()->ve_auditoria, 'com a senha errada também não');
    confere($salva($dono, $curador, ['ve_auditoria' => true] + $certa)->getStatusCode() === 200 && $curador->fresh()->ve_auditoria, 'com a senha certa, libera');
    confere(DB::table('auditoria')->where('user_id', $dono->id)->where('tabela', 'users')->where('registro_id', $curador->id)->where('dados_novos', 'like', '%ve_auditoria%')->exists(), 'e fica registrado quem liberou');
    confere(pedir($curador, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345'], true)->getStatusCode() === 200 && pedir($curador, 'GET', '/api/auditoria')->getStatusCode() === 200, 'liberado sem ser administrador: abre');
    $html = pedir($curador, 'GET', '/', [], true)->getContent();
    confere(str_contains($html, 'id="m-auditoria"') && str_contains($html, 'js/auditoria.js') && substr_count($html, 'id="par-auditoria"') === 1 && ! str_contains($html, 'id="m-parametros"'), 'e tem a janela própria, sem os Parâmetros');
    confere($salva($dono, $curador, [])->getStatusCode() === 200 && $curador->fresh()->ve_auditoria, 'salvar outro dado não mexe no acesso nem pede a senha');
    confere($salva($admin, $curador, ['ve_auditoria' => false] + $certa)->getStatusCode() === 200 && $curador->fresh()->ve_auditoria, 'administrador sem acesso não retira o de ninguém');
    confere($salva($dono, $externo, ['ve_auditoria' => true] + $certa)->getStatusCode() === 200 && ! $externo->fresh()->ve_auditoria, 'externo não recebe nem pelo cadastro');
    confere($salva($dono, $dono, ['ve_auditoria' => false] + $certa)->getStatusCode() === 422 && $dono->fresh()->ve_auditoria, 'ninguém retira o próprio acesso');
    confere($salva($dono, $curador, ['ve_auditoria' => false] + $certa)->getStatusCode() === 200 && pedir($curador, 'GET', '/api/auditoria', [], true)->getStatusCode() === 403, 'retirado, perde na hora');

    echo "Senha e prazo\n";
    confere(pedir($dono, 'GET', '/api/auditoria', [], true)->getStatusCode() === 423, 'liberado, mas sem a senha: trancada');
    confere(pedir($dono, 'GET', '/auditoria/planilha')->getStatusCode() === 423, 'a planilha também');
    confere(pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'errada'])->getStatusCode() === 422, 'senha errada não abre');
    confere(pedir($dono, 'GET', '/api/auditoria')->getStatusCode() === 423, 'e continua trancada');
    confere(pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345'])->getStatusCode() === 200, 'a senha certa abre');
    $r = pedir($dono, 'GET', '/api/auditoria?de=' . now('America/Cuiaba')->format('Y-m-d'));
    confere($r->getStatusCode() === 200 && $json($r)['opcoes']['total'] > 0, 'aberta: a lista vem');
    Illuminate\Support\Carbon::setTestNow(now()->addMinutes(16));
    confere(pedir($dono, 'GET', '/api/auditoria')->getStatusCode() === 423, '16 minutos sem uso: trancada');
    Illuminate\Support\Carbon::setTestNow();
    pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345']);
    pedir($dono, 'POST', '/api/auditoria/trancar');
    confere(pedir($dono, 'GET', '/api/auditoria')->getStatusCode() === 423, 'trancar encerra');
    for ($i = 0; $i < 5; $i++) { pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'errada']); }
    confere(pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345'])->getStatusCode() === 429, 'cinco erros: nem a senha certa abre por 15 minutos');
    limpar();
    pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345']);
    $admin->fresh()->forceFill(['ve_auditoria' => true])->saveQuietly();
    User::whereKey($dono->id)->update(['tipo_usuario' => 'topografo']);
    confere(pedir($dono, 'GET', '/api/auditoria')->getStatusCode() === 403, 'virou externo: perde o acesso na hora');
    User::whereKey($dono->id)->update(['tipo_usuario' => 'agente']);

    echo "Filtros e agrupamento\n";
    $svc = new Auditoria();
    $t0 = Illuminate\Support\Carbon::parse('2031-05-10 03:30:00', 'UTC');   // 23h30 do dia 9 em Cuiabá
    $lote = DB::table('lotes')->whereNotNull('inscricao_montada')->where('inscricao_montada', '<>', '')->first(['id', 'inscricao_montada']);
    $grava = fn (array $x) => DB::table('auditoria')->insertGetId($x + ['user_id' => $dono->id, 'usuario_nome' => 'Dona Teste', 'acao' => 'alterou', 'tabela' => 'lotes',
        'registro_id' => $lote->id, 'descricao' => 'Bairro X|5|12', 'ip' => '10.0.0.1', 'dispositivo' => CHROME, 'created_at' => $t0]);
    $a = $grava(['dados_anteriores' => '{"quadra":"5","cpf":"11122233344","updated_at":"x"}', 'dados_novos' => '{"quadra":"6","cpf":"99988877766","updated_at":"y"}']);
    $grava(['created_at' => $t0->copy()->addMinutes(3)]);
    $grava(['created_at' => $t0->copy()->addMinutes(5), 'dispositivo' => 'Symfony', 'ip' => '127.0.0.1']);
    $grava(['created_at' => $t0->copy()->addMinutes(40)]);
    $f = ['de' => '2031-05-09', 'ate_dia' => '2031-05-09'];
    confere($svc->consulta($f)->count() === 3, 'o dia é o de Mato Grosso, não o de Londres');
    $f['ate_dia'] = '2031-05-10';
    $l = $svc->acoes($f, null, true)['linhas'];
    confere(count($l) === 3 && $l[2]['n'] === 2 && $l[2]['hora'] === '23:33', 'junta o que foi feito de uma vez; programa e outro dia separam');
    confere($l[1]['quem'] === 'Dona Teste, por programa', 'o que foi feito por programa aparece à parte');
    confere(count($svc->acoes($f, null, false)['linhas']) === 4, 'sem juntar, uma linha por registro');
    confere($svc->consulta($f + ['quem' => 'u:' . $dono->id])->count() === 3 && $svc->consulta($f + ['quem' => 'p:' . $dono->id])->count() === 1, 'filtro Quem separa a pessoa do programa');
    $o = $svc->opcoes($f + ['quem' => 'p:' . $dono->id]);
    confere($o['total'] === 1 && array_sum(array_column($o['quem'], 'n')) === 4, 'cada campo conta com o resto do filtro, menos ele mesmo');
    $fmt = App\Support\InscricaoImobiliaria::formatar($lote->inscricao_montada);
    confere($svc->consulta($f + ['inscricao' => $fmt])->count() === 4 && $svc->consulta($f + ['busca' => $fmt])->count() === 4, 'acha pela inscrição com pontos');
    $d = $svc->detalhe($f, $l[2]['de'], $l[2]['ate']);
    $txt = json_encode($d, JSON_UNESCAPED_UNICODE);
    confere($d['total'] === 2 && str_contains($txt, '"campo":"Quadra","de":"5","para":"6"') && $d['aparelho'] === 'Chrome no Windows', 'o detalhe mostra o antes e o depois');
    confere(str_contains($txt, 'cpf') && ! str_contains($txt, '99988877766') && ! str_contains($txt, '11122233344'), 'dado pessoal: só o nome do campo, sem o valor');
    $pl = $svc->planilha($f, 100);
    confere(count($pl) === 4 && $pl[3][0] === '09/05/2031' && $pl[3][6] === $fmt && ! str_contains(json_encode($pl), '99988877766'), 'planilha com a data local, a inscrição e sem dado pessoal');
    $ex = $novo('Saiu da Prefeitura', 'AUD04', 'comum');
    $grava(['user_id' => $ex->id, 'usuario_nome' => $ex->name, 'matricula' => 'AUD04', 'created_at' => $t0->copy()->addDays(5)]);
    $ex->delete();
    $fx = ['de' => '2031-05-14', 'quem' => 'excluido'];
    confere($svc->acoes($fx, null, true)['linhas'][0]['quem'] === 'Saiu da Prefeitura (usuário excluído)' && $svc->opcoes($fx)['quem'][0]['v'] === 'excluido', 'usuário excluído continua com o nome no que fez, e não vira "Sistema"');
    $todas = 0; $antes = null; $vistas = [];
    do { $p = $svc->acoes([], $antes, true); foreach ($p['linhas'] as $x) { $todas += $x['n']; } $antes = $p['antes']; } while ($antes);
    confere($todas === DB::table('auditoria')->count(), 'página por página, nenhum registro se perde nem se repete');

    echo "Acessos e downloads\n";
    $conta = fn (string $acao) => DB::table('auditoria')->where('tabela', 'acesso')->where('acao', $acao)->where('ip', '10.9.8.7')->count();
    $antesE = $conta('errou a senha');
    pedir(null, 'POST', '/entrar', ['identificador' => 'MinhaSenhaSecreta9', 'password' => 'outra-secreta'], true);
    pedir(null, 'POST', '/entrar', ['identificador' => 'AUD02', 'password' => 'outra-secreta'], true);
    confere($conta('errou a senha') === $antesE + 2, 'senha errada fica registrada');
    confere(! DB::table('auditoria')->where(fn ($q) => $q->whereRaw("CONCAT_WS(' ', descricao, usuario_nome, matricula, dados_novos) LIKE '%ecreta%'"))->exists(), 'nunca o que foi digitado');
    limpar();
    for ($i = 0; $i < 13; $i++) { pedir(null, 'POST', '/entrar', ['identificador' => 'AUD02', 'password' => 'n'], true, '10.9.9.' . $i); }
    $q = fn (string $acao) => DB::table('auditoria')->where('acao', $acao)->where('ip', 'like', '10.9.9.%')->count();
    confere($q('errou a senha') === 9 && $q('foi bloqueado') === 1, 'nove erros e um bloqueio: depois de bloqueada, a conta não enche a lista');
    limpar();
    pedir(null, 'POST', '/entrar', ['identificador' => 'AUD02', 'password' => 'x-teste-x-12345'], true);
    confere($conta('entrou') === 1, 'a entrada fica registrada');
    pedir($admin, 'POST', '/sair');
    confere($conta('saiu') === 1, 'a saída também');
    limpar();
    pedir($dono, 'POST', '/api/auditoria/abrir', ['senha' => 'x-teste-x-12345'], true);
    $r = pedir($dono, 'GET', '/auditoria/planilha?de=2031-05-09');
    confere($r->getStatusCode() === 200 && str_starts_with($r->getContent(), 'PK'), 'a planilha sai');
    confere(str_contains((string) DB::table('auditoria')->where('tabela', 'arquivo')->where('user_id', $dono->id)->value('dados_novos'), '2031-05-09'), 'baixar a planilha também fica registrado, com o filtro');
    pedir($dono, 'GET', '/auditoria/planilha?de=2031-05-09');
    confere(DB::table('auditoria')->where('tabela', 'arquivo')->where('user_id', $dono->id)->count() === 1, 'o mesmo arquivo em seguida conta uma vez');
    $painel = pedir($admin, 'GET', '/api/painel', [], true)->getContent();
    confere(! str_contains($painel, 'Entrou no sistema') && ! str_contains($painel, 'Planilha da Auditoria') && ! str_contains($painel, 'Senha errada'), 'o Painel não mostra acessos nem downloads');

    echo "Guarda de um ano\n";
    $velho = ['created_at' => now()->subDays(370), 'acao' => 'velho'];
    $grava($velho); $grava($velho + ['tabela' => 'acesso']); $grava($velho + ['tabela' => 'arquivo']); $grava(['created_at' => now()->subDays(360), 'acao' => 'velho', 'tabela' => 'acesso']);
    limpar();
    RegistroDeAcesso::gravar('entrou', RegistroDeAcesso::ACESSO, 'Entrou no sistema', $dono);
    confere(DB::table('auditoria')->where('acao', 'velho')->pluck('tabela')->sort()->values()->all() === ['acesso', 'lotes'], 'acesso e download com mais de um ano saem; alteração fica para sempre');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
}
