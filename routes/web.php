<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BairroContornoController;
use App\Http\Controllers\BuscaController;
use App\Http\Controllers\PesquisaMapaController;
use App\Http\Controllers\CadastroImobiliarioController;
use App\Http\Controllers\CadastroLoteController;
use App\Http\Controllers\DemandaController;
use App\Http\Controllers\DeployWebhookController;
use App\Http\Controllers\EdificacaoController;
use App\Http\Controllers\ImportacaoController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\LegislacaoController;
use App\Http\Controllers\MapaController;
use App\Http\Controllers\PainelController;
use App\Http\Controllers\ParametroController;
use App\Http\Controllers\TrilhaController;
use App\Http\Controllers\PerfilController;
use App\Http\Controllers\OrdemServicoController;
use App\Http\Controllers\ProtocoloController;
use App\Http\Controllers\VistoriaController;
use App\Http\Controllers\QuarteiraoController;
use App\Repositories\LoteRepository;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas
|--------------------------------------------------------------------------
| As rotas de API vivem AQUI, e não em routes/api.php, de propósito: o grupo
| `api` do Laravel é stateless, e o cliente deste sistema é a própria tela do
| mapa, autenticada por sessão. Registrando-as no grupo `web` elas herdam
| sessão, autenticação e proteção CSRF — em vez de exigir um segundo mecanismo
| de credencial (token) só para o front-end falar com o próprio back-end.
|
| Se um dia existir consumidor externo (app nativo, integração da prefeitura),
| aí sim entra Sanctum e um routes/api.php de verdade.
*/

// ── Público ──────────────────────────────────────────────────
Route::middleware('guest')->group(function () {
    Route::get('/entrar', [AuthController::class, 'mostrarLogin'])->name('login');
    Route::post('/entrar', [AuthController::class, 'entrar'])
        ->middleware('throttle:login')   // ver AppServiceProvider: conta por identificador E por IP
        ->name('login.entrar');
});

Route::post('/sair', [AuthController::class, 'sair'])->name('logout');

// Webhook do GitHub: dispara o deploy automático (ver DeployWebhookController
// e docs/deploy.md). Sem sessão e sem CSRF de propósito — quem chama é o
// GitHub, não um navegador com cookie desta aplicação; a autenticação é a
// assinatura HMAC do próprio GitHub, conferida dentro do controller. A
// isenção de CSRF está em bootstrap/app.php.
Route::post('/webhooks/deploy', [DeployWebhookController::class, 'receber'])
    ->middleware('throttle:20,1');

// ── Autenticado ──────────────────────────────────────────────
// `auth.session` guarda o hash da senha na sessão: trocar a senha (no Perfil
// ou em Parâmetros) derruba as OUTRAS sessões e o "lembrar-me" daquele
// usuário — inclusive a de quem a descobriu.
Route::middleware(['auth', 'auth.session'])->group(function () {

    Route::get('/', function (LoteRepository $lotes) {
        return view('mapa', ['total' => $lotes->total()]);
    })->name('mapa');

    // A Consulta de imóveis em PDF: os mesmos filtros da busca, aberta também a
    // externos como ela. Fora do /api: é arquivo, aberto com window.open.
    Route::get('/imoveis/busca.pdf', [BuscaController::class, 'pdf'])
        ->middleware('throttle:pesado')->name('busca.pdf')
        ->middleware('baixado:PDF da Consulta de imóveis');

    // ── ABERTO TAMBÉM A EXTERNOS ─────────────────────────────────
    // Topógrafo, arquiteto e contribuinte (User::EXTERNOS) usam o mapa, a busca
    // e a ficha do lote; o curador entre eles usa também a correção do desenho.
    // TUDO o que não está neste grupo cai no grupo `interno`, logo abaixo —
    // rota nova que ninguém classificar nasce fechada para quem é de fora. Ver
    // App\Http\Middleware\SoInterno.
    //
    // As permissões de escrita continuam decididas em cada controller
    // (podeCurarCadastro, isAdmin...): estar aqui só quer dizer que o externo
    // não é barrado ANTES de o controller decidir.
    Route::prefix('api')->middleware('throttle:api')->group(function () {
        // Busca de imóveis sem abrir o mapa — a camada de satélite é paga por
        // requisição, e consulta de balcão não precisa de imagem aérea.
        // DOIS ENDPOINTS DE BAIRRO, de propósito.
        //
        // `/imoveis/bairros` é FILTRO DE BUSCA: devolve os bairros que têm
        // lote no desenho, porque oferecer no filtro um bairro que não vai
        // trazer nenhum resultado é oferecer trabalho perdido.
        //
        // `/bairros` é CADASTRO: devolve os bairros do município, todos os
        // que a prefeitura reconhece, porque é ali que se escolhe o bairro de
        // um lote NOVO — e lote novo pode ser o primeiro do bairro dele.
        Route::get('/imoveis/bairros', [BuscaController::class, 'bairros']);
        Route::get('/bairros', [BuscaController::class, 'bairrosDoMunicipio']);
        // As ruas que a busca pode achar — só as dos bairros cujo cadastro já
        // foi carregado e amarrado. Ver BuscaController::logradouros.
        Route::get('/imoveis/logradouros', [BuscaController::class, 'logradouros']);
        Route::get('/imoveis/busca', [BuscaController::class, 'buscar']);
        // A pesquisa do MAPA: filtros combinados (onde, endereço, pendências).
        Route::get('/mapa/pesquisa/opcoes', [PesquisaMapaController::class, 'opcoes']);
        Route::get('/mapa/pesquisa', [PesquisaMapaController::class, 'pesquisar']);
        // Depois das rotas fixas: registrada antes, a curinga engoliria
        // "bairros" e "busca" como se fossem id de lote.
        Route::get('/imoveis/{lote}', [BuscaController::class, 'ficha']);
        // Cadastro imobiliário: só quando a aba é aberta, nunca junto do mapa.
        // O contorno de um imóvel, sob demanda — ver BuscaController::geometria.
        Route::get('/imoveis/{lote}/geometria', [BuscaController::class, 'geometria']);
        Route::get('/imoveis/{lote}/bci', [CadastroImobiliarioController::class, 'mostrar']);
        // O proprietário do balão do mapa: só o nome (CadastroImobiliarioController::resumo).
        Route::get('/imoveis/{lote}/resumo', [CadastroImobiliarioController::class, 'resumo']);
        // Zoneamento: todos leem; gravar é do curador interno (ZoneamentoController).
        Route::get('/imoveis/{lote}/zoneamento', [\App\Http\Controllers\ZoneamentoController::class, 'mostrar']);
        Route::post('/imoveis/{lote}/zoneamento', [\App\Http\Controllers\ZoneamentoController::class, 'salvar']);
        Route::get('/zoneamento/bairros', [\App\Http\Controllers\ZoneamentoController::class, 'bairros']);
        Route::get('/zoneamento/bairro', [\App\Http\Controllers\ZoneamentoController::class, 'bairro'])->middleware('comprimir');
        Route::get('/zoneamento/area', [\App\Http\Controllers\ZoneamentoController::class, 'area']);
        Route::post('/zoneamento/lotes/previa', [\App\Http\Controllers\ZoneamentoController::class, 'previaVarios']);
        Route::post('/zoneamento/lotes', [\App\Http\Controllers\ZoneamentoController::class, 'salvarVarios']);
        // As unidades de fração ideal do terreno (ou o terreno e as irmãs, vista da unidade).
        Route::get('/imoveis/{lote}/unidades', [\App\Http\Controllers\UnidadesDoTerrenoController::class, 'mostrar']);
        // Edificações desenhadas dentro do lote — o croqui e a área construída.
        Route::get('/imoveis/{lote}/edificacoes', [EdificacaoController::class, 'listar']);
        Route::post('/imoveis/{lote}/edificacoes', [EdificacaoController::class, 'criar']);
        Route::delete('/edificacoes/{edificacao}', [EdificacaoController::class, 'excluir']);

        Route::get('/mapa/lotes', [MapaController::class, 'lotes'])->middleware('comprimir');
        Route::post('/pranchetas/carregar', [\App\Http\Controllers\PranchetaController::class, 'carregar']);
        Route::post('/pranchetas/salvar', [\App\Http\Controllers\PranchetaController::class, 'salvar']);
        Route::get('/lotes/{lote}/pranchas', [\App\Http\Controllers\PranchetaController::class, 'historico']);
        Route::get('/mapa/extensao', [MapaController::class, 'extensao']);
        // Perímetro urbano vigente (camada do mapa). Atualização: Importações.
        Route::get('/mapa/perimetro', [\App\Http\Controllers\PerimetroUrbanoController::class, 'vigente'])->middleware('comprimir');
        // A área sem máscara: município do IBGE + perímetro vigente.
        Route::get('/mapa/area-visivel', [\App\Http\Controllers\PerimetroUrbanoController::class, 'areaVisivel'])->middleware('comprimir');
        // O fundo do mapa completado com o OpenStreetMap nos vazios (FundoDaCidade).
        Route::get('/mapa/fundo-cidade', [\App\Http\Controllers\FundoDaCidadeController::class, 'mapa'])->middleware('comprimir');
        // Contorno de cada bairro: o mapa de todos lê; o curador gera e grava.
        Route::get('/mapa/bairros', [BairroContornoController::class, 'index'])->middleware('comprimir');
        Route::get('/mapa/quadras', [BairroContornoController::class, 'quadras'])->middleware('comprimir');
        Route::get('/mapa/quadras-silhueta', [BairroContornoController::class, 'silhuetaDasQuadras'])->middleware('comprimir');
        // Camada "Etapas dos loteamentos": as quadras pelo decreto que as criou (DecretosDasQuadras).
        Route::get('/mapa/etapas', [\App\Http\Controllers\DecretosDasQuadrasController::class, 'etapas'])->middleware('comprimir');
        Route::get('/mapa/zoneamento', [\App\Http\Controllers\ZoneamentoController::class, 'mapa'])->middleware('comprimir');
        Route::get('/bairros/lotes', [BairroContornoController::class, 'lotes'])->middleware('comprimir');
        Route::post('/bairros/contorno', [BairroContornoController::class, 'gravar']);
        // Quadras por decreto: o balão do lote lê; a curadoria marca (DecretosDasQuadras).
        Route::get('/bairros/decretos-das-quadras', [\App\Http\Controllers\DecretosDasQuadrasController::class, 'index']);
        Route::put('/bairros/decretos-das-quadras', [\App\Http\Controllers\DecretosDasQuadrasController::class, 'gravar']);
        // Edição do contorno à mão, vértice a vértice (EdicaoDeContorno).
        Route::post('/bairros/contorno/conferir-edicao', [BairroContornoController::class, 'conferirEdicao']);
        Route::put('/bairros/contorno/edicao', [BairroContornoController::class, 'gravarEdicao']);
        Route::post('/bairros/contorno/desfazer-edicao', [BairroContornoController::class, 'desfazerEdicao']);
        // Nomes de rua informados pelo curador (Correção cadastral → Nomes de rua).
        Route::get('/ruas/logradouros', [\App\Http\Controllers\RuaManualController::class, 'logradouros']);
        Route::post('/ruas/manuais', [\App\Http\Controllers\RuaManualController::class, 'criar']);
        Route::post('/ruas/manuais/lote', [\App\Http\Controllers\RuaManualController::class, 'lote']);
        Route::post('/ruas/osm', [\App\Http\Controllers\RuaManualController::class, 'osm']);
        Route::put('/ruas/manuais/{rua}', [\App\Http\Controllers\RuaManualController::class, 'alterar']);
        Route::delete('/ruas/manuais/{rua}', [\App\Http\Controllers\RuaManualController::class, 'excluir']);
        Route::get('/mapa/google-sessao', [MapaController::class, 'googleSessao']);
        Route::get('/mapa/google-sessao-ruas', [MapaController::class, 'googleSessaoRuas']);
        Route::post('/localizacao/identificar', [MapaController::class, 'identificar']);

        // Quadra vazia e uma pendencia de importacao, nao um defeito eterno:
        // o extrator prefere deixar em branco a chutar. Estas duas rotas sao
        // como se corrige — de uma vez, o quarteirao inteiro.
        Route::get('/lotes/{lote}/quarteirao', [QuarteiraoController::class, 'mostrar']);
        Route::post('/lotes/{lote}/quadra', [QuarteiraoController::class, 'aplicar']);

        // Correcao de quadra ERRADA, a partir de selecao feita a dedo no mapa.
        // O par acima so preenche quadra vazia; este sobrescreve, e por isso
        // tem provas proprias — ver App\Services\QuadraDeLotesSelecionados.
        //
        // A previa e POST apesar de nao alterar nada: leva a lista de ids, que
        // nao cabe confortavelmente numa query string.
        Route::post('/lotes/quadra-em-massa/previa', [CadastroLoteController::class, 'previaQuadra']);
        Route::post('/lotes/quadra-em-massa', [CadastroLoteController::class, 'aplicarQuadra']);

        // ATOS DIRETOS — o cadastro em dia com o que o DWG não acompanhou.
        // Sem protocolo, porque não há nada a decidir: só o curador do cadastro
        // executa, e cada ato guarda a justificativa e quem assinou.
        Route::post('/lotes/unificacao-direta/previa', [CadastroLoteController::class, 'previaUnificacaoDireta']);
        Route::post('/lotes/unificacao-direta', [CadastroLoteController::class, 'unificarDireto']);
        Route::post('/lotes/desmembramento-direto/previa', [CadastroLoteController::class, 'previaDesmembramentoDireto']);
        Route::post('/lotes/desmembramento-direto', [CadastroLoteController::class, 'desmembrarDireto']);
        // Fração ideal: o terreno fica, as unidades nascem dentro dele.
        Route::post('/lotes/fracao-ideal-direta/previa', [CadastroLoteController::class, 'previaFracaoDireta']);
        Route::post('/lotes/fracao-ideal-direta', [CadastroLoteController::class, 'fracionarDireto']);
        Route::post('/lotes/{lote}/desfazer-fracoes', [CadastroLoteController::class, 'desfazerFracoes']);
        Route::get('/lotes/{lote}/desmembramento-rascunho', [CadastroLoteController::class, 'mostrarRascunhoDesmembramento']);
        Route::put('/lotes/{lote}/desmembramento-rascunho', [CadastroLoteController::class, 'salvarRascunhoDesmembramento']);
        Route::delete('/lotes/{lote}/desmembramento-rascunho', [CadastroLoteController::class, 'excluirRascunhoDesmembramento']);

        // Apagar resíduo do desenho — um ou VÁRIOS de uma vez, marcados no
        // mapa. Pede a senha no corpo, e por isso não é DELETE /lotes/{id}:
        // corpo em DELETE é aceito mas mal suportado por proxies e clientes.
        Route::post('/lotes/excluir', [CadastroLoteController::class, 'excluir']);

        // Desenhar lote que a importacao nao trouxe. O extrator suprime lote em
        // silencio quando o desenho do DWG nao coopera — foi assim que a Quadra
        // 05 do Jardim Europa, um lote unico de 12.008 m2, simplesmente nao veio.
        Route::post('/lotes/previa', [CadastroLoteController::class, 'previaDesenho']);
        Route::post('/lotes', [CadastroLoteController::class, 'criarDesenho']);

        // Editar lote — qualquer lote ativo, publicado ou não; só curador
        // (CadastroLoteController::recusarSemCuradoria).
        Route::post('/lotes/{lote}/edicao/previa', [CadastroLoteController::class, 'previaEdicao']);
        Route::post('/lotes/{lote}/edicao', [CadastroLoteController::class, 'editar']);
        // Mover lotes: vários contornos gravados de uma vez (MoverLotes).
        Route::post('/lotes/mover/previa', [CadastroLoteController::class, 'previaMover']);
        Route::post('/lotes/mover', [CadastroLoteController::class, 'mover']);

        // Identidade das partes de um desmembramento (inscrição e número trocados
        // entre os lotes do ato, sem mexer no desenho). Só curadoria; o ato sai do
        // lote, não de um id mandado pela tela — ver IdentidadesController.
        Route::get('/lotes/{lote}/identidades', [\App\Http\Controllers\IdentidadesController::class, 'mostrar']);
        Route::post('/lotes/{lote}/identidades/previa', [\App\Http\Controllers\IdentidadesController::class, 'previa']);
        Route::post('/lotes/{lote}/identidades', [\App\Http\Controllers\IdentidadesController::class, 'aplicar']);
        // A tela do ato e a tela "Histórico" (AtosDoCadastro): leitura.
        Route::get('/lotes/{lote}/ato', [\App\Http\Controllers\AtosDoCadastroController::class, 'doLote']);
        Route::get('/atos', [\App\Http\Controllers\AtosDoCadastroController::class, 'index']);
        Route::get('/atos/{ato}', [\App\Http\Controllers\AtosDoCadastroController::class, 'mostrar'])->whereNumber('ato');

        // O histórico do lote: para o externo sai só O QUE houve e QUANDO, sem
        // o conteúdo — a redação é feita em VistoriaController::historico.
        Route::get('/lotes/{lote}/historico', [VistoriaController::class, 'historico']);

        // Sinalização (aviso rápido) e lembrete de revistoria. Aberta a
        // externos: é o canal deles; cada um vê só as próprias — ver
        // Sinalizacao::scopeVisiveisPara.
        Route::get('/sinalizacoes', [\App\Http\Controllers\SinalizacaoController::class, 'index']);
        Route::get('/sinalizacoes/hoje', [\App\Http\Controllers\SinalizacaoController::class, 'hoje']);
        // Marcada num ponto do mapa: dentro de um lote é do imóvel; na via, só o ponto.
        Route::post('/sinalizacoes', [\App\Http\Controllers\SinalizacaoController::class, 'storePonto']);
        Route::get('/lotes/{lote}/sinalizacoes', [\App\Http\Controllers\SinalizacaoController::class, 'doLote']);
        Route::post('/lotes/{lote}/sinalizacoes', [\App\Http\Controllers\SinalizacaoController::class, 'store']);
        Route::post('/sinalizacoes/{sinalizacao}/resolver', [\App\Http\Controllers\SinalizacaoController::class, 'resolver']);

        // Importação de bairro com revisão. Quem pode o quê (curador importa e
        // confere; só administrador publica) está em ImportacaoController.
        // Conferência do BAIRRO com o cadastro — a que fica depois da
        // importação, como lista de pendências no mapa (só curador).
        Route::get('/conferencias', [\App\Http\Controllers\ConferenciaBairroController::class, 'index']);
        Route::get('/conferencias/bairro', [\App\Http\Controllers\ConferenciaBairroController::class, 'mostrar']);
        Route::post('/conferencias/bairro', [\App\Http\Controllers\ConferenciaBairroController::class, 'conferir'])->middleware('throttle:pesado');
        Route::post('/conferencias/justificar', [\App\Http\Controllers\ConferenciaBairroController::class, 'justificar']);
        // A segunda aba: o que parece errado no próprio cadastro, para o tributário.
        Route::get('/conferencias/cadastro', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'index']);
        Route::get('/conferencias/cadastro/opcoes', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'opcoes']);
        Route::post('/conferencias/cadastro/atualizar', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'atualizar'])->middleware('throttle:pesado');
        Route::post('/conferencias/cadastro/marcar', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'marcar']);
        Route::post('/conferencias/cadastro/apontar', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'apontar']);

        Route::get('/importacoes', [ImportacaoController::class, 'index']);
        Route::post('/importacoes/conferir', [ImportacaoController::class, 'conferirArquivo'])->middleware('throttle:pesado');
        // Etapa de bairro existente: os bairros que podem receber, com os decretos (EtapaDoBairro).
        Route::get('/importacoes/bairros-com-lotes', [ImportacaoController::class, 'bairrosQueRecebemEtapa']);
        Route::post('/importacoes', [ImportacaoController::class, 'gravar'])->middleware('throttle:pesado');
        Route::get('/importacoes/{importacao}', [ImportacaoController::class, 'mostrar']);
        Route::post('/importacoes/{importacao}/conferir-cadastro', [ImportacaoController::class, 'conferirCadastro'])->middleware('throttle:pesado');
        Route::get('/importacoes/{importacao}/divergencias.csv', [ImportacaoController::class, 'divergenciasCsv'])
        ->middleware('baixado:Lista de divergências da importação');
        Route::post('/importacoes/{importacao}/bairro', [ImportacaoController::class, 'vincularBairro']);
        Route::post('/importacoes/{importacao}/lotes/{lote}/numero', [ImportacaoController::class, 'numerarLote']);
        Route::post('/importacoes/{importacao}/lotes/excluir', [ImportacaoController::class, 'excluirLotes']);
        // Desfazer um ajuste da pré-curadoria (DesfazerAlteracao::motivoNaRevisao).
        Route::post('/importacoes/{importacao}/ajustes/{auditoria}/desfazer', [ImportacaoController::class, 'desfazerAjuste'])->whereNumber('auditoria');
        Route::post('/importacoes/{importacao}/salvar', [ImportacaoController::class, 'salvar']);
        Route::post('/importacoes/{importacao}/descartar', [ImportacaoController::class, 'descartar']);
        Route::post('/importacoes/{importacao}/publicar', [ImportacaoController::class, 'publicar']);
        Route::post('/importacoes/{importacao}/excluir', [ImportacaoController::class, 'excluir']);

        // Perímetro urbano — também pela tela de Importações. Curador carrega;
        // só administrador publica (ver PerimetroUrbanoController).
        Route::controller(\App\Http\Controllers\PerimetroUrbanoController::class)->group(function () {
            Route::get('/perimetros', 'index');
            Route::post('/perimetros/conferir', 'conferir')->middleware('throttle:pesado');
            Route::post('/perimetros', 'carregar')->middleware('throttle:pesado');
            // Pelo memorial descritivo da lei (vértices com coordenadas UTM).
            Route::post('/perimetros/memorial/conferir', 'conferirMemorial')->middleware('throttle:pesado');
            Route::post('/perimetros/memorial', 'carregarMemorial')->middleware('throttle:pesado');
            Route::get('/perimetros/{perimetro}/memorial', 'memorial')->whereNumber('perimetro');
            Route::post('/perimetros/{perimetro}/memorial', 'refazerMemorial')->whereNumber('perimetro')->middleware('throttle:pesado');
            Route::get('/perimetros/{perimetro}', 'mostrar')->whereNumber('perimetro');
            Route::patch('/perimetros/{perimetro}', 'atualizar')->whereNumber('perimetro');
            Route::get('/perimetros/{perimetro}/mapa', 'mapa')->whereNumber('perimetro')->middleware('comprimir');
            Route::post('/perimetros/{perimetro}/publicar', 'publicar')->whereNumber('perimetro');
            Route::post('/perimetros/{perimetro}/descartar', 'descartar')->whereNumber('perimetro');
        });

        // Meu perfil — qualquer usuário autenticado, só sobre si mesmo
        Route::get('/perfil', [PerfilController::class, 'index']);
        Route::post('/perfil/senha', [PerfilController::class, 'trocarSenha']);
        Route::post('/perfil/assinatura', [PerfilController::class, 'salvarAssinatura']);
        Route::delete('/perfil/assinatura', [PerfilController::class, 'excluirAssinatura']);

        // O histórico DO MAPA — recorte do cadastro, para a mesa de curadoria,
        // e o desfazer que mora nele. A permissão é decidida no controller
        // (administrador OU curador do cadastro).
        Route::get('/cadastro/historico', [TrilhaController::class, 'cadastro']);
        Route::post('/trilha/{id}/desfazer', [TrilhaController::class, 'desfazer']);
    });

    // ── SÓ A FISCALIZAÇÃO ────────────────────────────────────────
    Route::prefix('api')->middleware(['interno', 'throttle:api'])->group(function () {
        // O seletor Obras | Posturas do cabeçalho — ver ModuloController.
        Route::post('/modulo', [\App\Http\Controllers\ModuloController::class, 'trocar']);

        // Painel e notificações
        Route::get('/painel', [PainelController::class, 'index']);
        Route::get('/notificacoes', [PainelController::class, 'notificacoes']);


        // Fiscalização
        // O artigo pelo problema que o fiscal viu ("escav" → escavação), em
        // todas as leis — ver VistoriaController::buscarArtigos.
        Route::get('/artigos/busca', [VistoriaController::class, 'buscarArtigos']);

        // Atos cadastrais. O portao NAO e o perfil: e a VISTORIA regular
        // amarrada ao protocolo deferido. O deferimento diz que o pedido
        // procede no papel; a vistoria diz que o papel bate com o chao.
        Route::post('/protocolos/{protocolo}/unificacao/previa', [CadastroLoteController::class, 'previaUnificacao']);
        Route::post('/protocolos/{protocolo}/unificacao', [CadastroLoteController::class, 'unificar']);
        Route::post('/protocolos/{protocolo}/desmembramento/previa', [CadastroLoteController::class, 'previaDesmembramento']);
        Route::post('/protocolos/{protocolo}/desmembramento', [CadastroLoteController::class, 'desmembrar']);
        Route::post('/protocolos/{protocolo}/fracao_ideal/previa', [CadastroLoteController::class, 'previaFracao']);
        Route::post('/protocolos/{protocolo}/fracao_ideal', [CadastroLoteController::class, 'fracionar']);
        Route::get('/lotes/{lote}/protocolos/{protocolo}/desmembramento-rascunho', [CadastroLoteController::class, 'mostrarRascunhoDesmembramento']);
        Route::put('/lotes/{lote}/protocolos/{protocolo}/desmembramento-rascunho', [CadastroLoteController::class, 'salvarRascunhoDesmembramento']);
        Route::delete('/lotes/{lote}/protocolos/{protocolo}/desmembramento-rascunho', [CadastroLoteController::class, 'excluirRascunhoDesmembramento']);

        // Protocolos de desmembramento/unificacao a espera de vistoria. A
        // vistoria e o portao do ato cadastral: o deferimento diz que o pedido
        // procede no papel, a vistoria diz que o papel bate com o chao.
        Route::get('/lotes/{lote}/protocolos-cadastrais', [VistoriaController::class, 'protocolosCadastrais']);
        Route::get('/vistorias/{vistoria}', [VistoriaController::class, 'mostrar']);
        Route::post('/lotes/{lote}/vistorias', [VistoriaController::class, 'store']);
        Route::delete('/evidencias/{evidencia}', [VistoriaController::class, 'excluirEvidencia']);

        // Etapa 6 — legislação e documentos
        Route::get('/documentos', [DocumentoController::class, 'index']);
        Route::get('/documentos/opcoes', [DocumentoController::class, 'opcoes']);
        // A prévia da multa: a tela pede a conta, não a refaz.
        Route::post('/multas/simular', [DocumentoController::class, 'simularMulta']);
        // Os autos de que um auto novo pode ser reincidência (antes da rota curinga).
        Route::get('/documentos/autos-anteriores', [DocumentoController::class, 'autosAnteriores']);
        Route::get('/documentos/origens', [DocumentoController::class, 'origens']);
        // O contribuinte pelo CPF/CNPJ (aba Contribuinte das peças de Posturas).
        Route::get('/contribuintes/{documento}', [DocumentoController::class, 'contribuinte'])->where('documento', '[0-9./-]+');
        Route::get('/documentos/testemunhas', [DocumentoController::class, 'testemunhas']);
        Route::get('/documentos/ordens-de-servico', [DocumentoController::class, 'ordensParaOrigem']);
        // Anexos próprios do documento (aba Anexos do formulário).
        Route::get('/documentos/{documento}/anexos', [\App\Http\Controllers\DocumentoAnexoController::class, 'index']);
        Route::post('/documentos/{documento}/anexos', [\App\Http\Controllers\DocumentoAnexoController::class, 'store']);
        Route::post('/documentos/{documento}/anexos/trazer', [\App\Http\Controllers\DocumentoAnexoController::class, 'trazer']);
        Route::post('/documentos/{documento}/anexos/ordem', [\App\Http\Controllers\DocumentoAnexoController::class, 'ordenar']);
        Route::patch('/documentos/anexos/{anexo}', [\App\Http\Controllers\DocumentoAnexoController::class, 'update']);
        Route::delete('/documentos/anexos/{anexo}', [\App\Http\Controllers\DocumentoAnexoController::class, 'destroy']);
        // A origem da notificação: o único dado que se corrige depois da lavratura.
        Route::patch('/documentos/{documento}/origem', [DocumentoController::class, 'atualizarOrigem']);
        // Consulta de CNPJ para o autuado — feita pelo servidor, com limite próprio.
        Route::get('/cnpj/{cnpj}', [\App\Http\Controllers\CnpjController::class, 'mostrar'])->middleware('throttle:pesado');
        Route::get('/vistorias/{vistoria}/sugestao', [DocumentoController::class, 'sugestao']);
        // A mesma sugestão, lida da vistoria guiada (que substitui a de obra).
        Route::get('/vistorias-guiadas/{vgVistoria}/sugestao', [DocumentoController::class, 'sugestaoGuiada'])->whereNumber('vgVistoria');
        Route::post('/lotes/{lote}/documentos', [DocumentoController::class, 'store']);
        // Sem imóvel: o fiscal abre a peça em campo e amarra o lote depois.
        // A obrigatoriedade não sumiu — mudou para a lavratura.
        Route::post('/documentos', [DocumentoController::class, 'storeSemLote']);
        // A via A4 do que está na tela, sem gravar (o resumo do formulário).
        Route::post('/documentos/previa', [DocumentoController::class, 'previa']);
        Route::post('/documentos/{documento}/lavrar', [DocumentoController::class, 'lavrar']);
        // Depois de /documentos/opcoes: registrada antes, a rota curinga
        // engoliria "opcoes" como se fosse o id de um documento.
        Route::get('/documentos/{documento}', [DocumentoController::class, 'ficha']);
        Route::post('/documentos/{documento}/gravar', [DocumentoController::class, 'gravar']);
        Route::post('/documentos/{documento}/cancelar', [DocumentoController::class, 'cancelar']);
        // A defesa do auto: protocolo (autor ou administrador) e julgamento (administrador).
        Route::post('/documentos/{documento}/defesa', [\App\Http\Controllers\DocumentoDefesaController::class, 'protocolar']);
        Route::post('/documentos/{documento}/defesa/julgamento', [\App\Http\Controllers\DocumentoDefesaController::class, 'julgar']);
        Route::patch('/documentos/{documento}', [DocumentoController::class, 'update']);
        Route::delete('/documentos/{documento}', [DocumentoController::class, 'destroy']);

        // Parâmetros > Legislação (escrita só para administrador)
        Route::get('/legislacao', [LegislacaoController::class, 'index']);
        Route::post('/legislacao', [LegislacaoController::class, 'salvarLei']);
        Route::post('/legislacao/rastreador', [LegislacaoController::class, 'salvarPalavras']);
        Route::post('/legislacao/artigos', [LegislacaoController::class, 'salvarArtigo']);
        Route::delete('/legislacao/artigos/{artigo}', [LegislacaoController::class, 'excluirArtigo']);
        // Depois da rota de artigos: registrada antes, a curinga engoliria
        // "artigos" como se fosse o id de uma lei.
        Route::delete('/legislacao/{legislacao}', [LegislacaoController::class, 'excluirLei']);

        // Protocolos — vistorias solicitadas pelo contribuinte
        // Ordens de servico: a coordenacao determina, o fiscal cumpre. As
        // rotas fixas vem antes da curinga {ordem}, senao "fiscais" seria lido
        // como id de uma ordem.
        Route::get('/os/fiscais', [OrdemServicoController::class, 'fiscais']);
        Route::get('/os', [OrdemServicoController::class, 'index']);
        Route::post('/os', [OrdemServicoController::class, 'store']);
        Route::get('/os/{ordem}', [OrdemServicoController::class, 'show']);
        Route::post('/os/{ordem}/situacao', [OrdemServicoController::class, 'situacao']);
        Route::post('/os/{ordem}/ciencia', [OrdemServicoController::class, 'ciencia']);

        // A FILA NUMA LISTA SÓ: protocolo e ordem de serviço respondem à mesma
        // pergunta ("o que há para fazer?") e viviam em duas abas. As tabelas
        // continuam separadas — ver DemandaController para o porquê.
        Route::get('/demandas', [DemandaController::class, 'index']);
        Route::get('/protocolos', [ProtocoloController::class, 'index']);
        Route::post('/protocolos', [ProtocoloController::class, 'store']);
        Route::get('/protocolos/{protocolo}', [ProtocoloController::class, 'mostrar']);
        Route::patch('/protocolos/{protocolo}', [ProtocoloController::class, 'update']);

        // Parâmetros do sistema (só administrador — trava no controller)
        // A aba Auditoria de Parâmetros: quem fez o quê, e quando. Só
        // quem foi liberado no servidor, com a senha de novo (trava no controller).
        Route::controller(\App\Http\Controllers\AuditoriaController::class)->group(function () {
            Route::get('/auditoria', 'index');
            Route::post('/auditoria/abrir', 'abrir');
            Route::post('/auditoria/trancar', 'trancar');
            Route::get('/auditoria/opcoes', 'opcoes');
            Route::get('/auditoria/detalhe', 'detalhe');
        });

        // Cadastro municipal: a planilha mensal da prefeitura (só admin) e o
        // histórico do imóvel (servidores). Ver CadastroCargaController.
        Route::get('/cadastro/cargas', [\App\Http\Controllers\CadastroCargaController::class, 'index']);
        Route::get('/cadastro/referencia', [\App\Http\Controllers\CadastroCargaController::class, 'referencia'])->middleware(['throttle:pesado', 'comprimir']);
        Route::post('/cadastro/cargas', [\App\Http\Controllers\CadastroCargaController::class, 'store'])->middleware('throttle:pesado');
        Route::get('/cadastro/cargas/{carga}', [\App\Http\Controllers\CadastroCargaController::class, 'show']);
        Route::post('/cadastro/cargas/{carga}/confirmar', [\App\Http\Controllers\CadastroCargaController::class, 'confirmar']);
        Route::post('/cadastro/cargas/{carga}/reprocessar', [\App\Http\Controllers\CadastroCargaController::class, 'reprocessar']);
        Route::get('/cadastro/cargas/{carga}/alteracoes', [\App\Http\Controllers\CadastroCargaController::class, 'alteracoes']);
        Route::get('/imoveis/{lote}/cadastro/historico', [\App\Http\Controllers\CadastroCargaController::class, 'historico']);

        Route::get('/parametros', [ParametroController::class, 'index']);
        Route::post('/parametros/usuarios', [ParametroController::class, 'salvarUsuario']);
        Route::post('/parametros/geral', [ParametroController::class, 'salvarGeral']);
        // Brasão do município: é ele que torna o sistema replicável em outra
        // prefeitura sem tocar no código.
        Route::post('/parametros/brasao', [ParametroController::class, 'salvarBrasao']);
        Route::delete('/parametros/brasao', [ParametroController::class, 'excluirBrasao']);
        Route::post('/parametros/upf', [ParametroController::class, 'salvarUpf']);
        Route::delete('/parametros/upf/{upf}', [ParametroController::class, 'excluirUpf']);
        Route::post('/parametros/feriados', [ParametroController::class, 'salvarFeriado']);
        Route::delete('/parametros/feriados/{feriado}', [ParametroController::class, 'excluirFeriado']);
        Route::post('/parametros/bairros', [ParametroController::class, 'salvarBairro']);
        Route::delete('/parametros/bairros/{bairro}', [ParametroController::class, 'excluirBairro']);
        // Posturas: o aparelho de medição e a relação rua↔bairro.
        Route::post('/parametros/decibelimetros', [ParametroController::class, 'salvarDecibelimetro']);
        Route::delete('/parametros/decibelimetros/{decibelimetro}', [ParametroController::class, 'excluirDecibelimetro']);
        Route::get('/parametros/decibelimetros/{decibelimetro}/certificado', [ParametroController::class, 'certificadoDecibelimetro']);
        Route::get('/parametros/ruas/sem-tipo', [ParametroController::class, 'ruasSemTipo']);
        Route::post('/parametros/ruas', [ParametroController::class, 'salvarRua']);
        Route::delete('/parametros/ruas/{logradouro}', [ParametroController::class, 'excluirRua']);
        Route::get('/mapa/fundo-cidade/estado', [\App\Http\Controllers\FundoDaCidadeController::class, 'resumo']);
        Route::post('/mapa/fundo-cidade/atualizar', [\App\Http\Controllers\FundoDaCidadeController::class, 'atualizar'])->middleware('throttle:pesado');

        // O autocomplete de endereço do Posturas: a rua sugere os bairros dela.
        Route::get('/enderecos/logradouros', [\App\Http\Controllers\EnderecoController::class, 'logradouros']);
        Route::get('/enderecos/bairros', [\App\Http\Controllers\EnderecoController::class, 'bairros']);

        // Denúncias de perturbação — só para quem tem o módulo Posturas.
        Route::middleware('modulo:posturas')->controller(\App\Http\Controllers\DenunciaController::class)->group(function () {
            Route::get('/denuncias', 'index');
            Route::get('/denuncias/reincidencia', 'reincidencia');
            Route::get('/denuncias/painel', 'painel');
            Route::get('/denuncias/mapa', 'mapa');
            Route::get('/denuncias/csv', 'csv')->middleware('baixado:Lista de denúncias');
            Route::post('/denuncias', 'store');
            Route::get('/denuncias/{denuncia}', 'show')->whereNumber('denuncia');
            Route::patch('/denuncias/{denuncia}', 'update')->whereNumber('denuncia');
            Route::post('/denuncias/{denuncia}/cancelar', 'cancelar')->whereNumber('denuncia');
        });
    });

    // Vias em papel e arquivos da fiscalização: conteúdo, logo interno.
    Route::middleware('interno')->group(function () {
    // Fora do prefixo /api: é download de arquivo, não JSON.
    Route::get('/evidencias/{evidencia}/arquivo', [VistoriaController::class, 'arquivo'])
        ->name('evidencia.arquivo');
    // A foto da vistoria guiada, para a peça que a traz e para o histórico.
    Route::get('/vistorias-guiadas/fotos/{vgArquivo}', [\App\Http\Controllers\DocumentoAnexoController::class, 'fotoGuiada'])
        ->whereNumber('vgArquivo')->name('vg.foto');

    // O relatório de vistoria em papel, nos dois destinos do documento: a
    // janela de impressão do navegador e o PDF do dompdf.
    Route::get('/vistorias/{vistoria}/impressao', [VistoriaController::class, 'impressao'])
        ->name('vistoria.impressao');
    Route::get('/vistorias/{vistoria}/pdf', [VistoriaController::class, 'pdf'])
        ->middleware('throttle:pesado')
        ->name('vistoria.pdf')
        ->middleware('baixado:PDF da vistoria');
    // O arquivo de um anexo do documento — fora do /api, como o da evidência.
    Route::get('/documentos/anexos/{anexo}/arquivo', [\App\Http\Controllers\DocumentoAnexoController::class, 'arquivo'])
        ->name('documento.anexo.arquivo')
        ->middleware('baixado:Anexo de documento');
    Route::get('/documentos/{documento}/defesa/arquivo/{qual}', [\App\Http\Controllers\DocumentoDefesaController::class, 'arquivo'])
        ->where('qual', 'defesa|julgamento')->name('documento.defesa.arquivo')
        ->middleware('baixado:Arquivo da defesa');
    Route::get('/documentos/{documento}/pdf', [DocumentoController::class, 'pdf'])
        ->middleware('throttle:pesado')
        ->name('documento.pdf')
        ->middleware('baixado:PDF do documento');
    // Página HTML que se imprime sozinha — é o caminho da bobina 80mm, que o
    // dompdf não consegue gerar (página de altura variável).
    Route::get('/documentos/{documento}/impressao', [DocumentoController::class, 'impressao'])
        ->name('documento.impressao');
    // A via em papel da ordem de servico, no mesmo lugar e pelo mesmo motivo:
    // devolve HTML para a impressora, e a tela abre com window.open.
    Route::get('/os/{ordem}/impressao', [OrdemServicoController::class, 'impressao'])
        ->name('os.impressao');
    // A listagem da conferência com o cadastro, em PDF — do bairro e da
    // importação. Fora do /api: é arquivo, aberto com window.open.
    Route::get('/conferencias/bairro/pdf', [\App\Http\Controllers\ConferenciaBairroController::class, 'pdf'])
        ->middleware('throttle:pesado')->name('conferencia.bairro.pdf')
        ->middleware('baixado:PDF da conferência do bairro');
    Route::get('/conferencias/cadastro/planilha', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'planilha'])
        ->middleware('throttle:pesado')->name('conferencia.cadastro.planilha')
        ->middleware('baixado:Planilha de Erros do cadastro');
    Route::get('/conferencias/cadastro/pdf', [\App\Http\Controllers\PendenciasDoCadastroController::class, 'pdf'])
        ->middleware('throttle:pesado')->name('conferencia.cadastro.pdf')
        ->middleware('baixado:PDF de Erros do cadastro');
    Route::get('/auditoria/planilha', [\App\Http\Controllers\AuditoriaController::class, 'planilha'])
        ->middleware(['throttle:pesado', 'baixado:Planilha da Auditoria'])->name('auditoria.planilha');
    Route::get('/importacoes/{importacao}/divergencias.pdf', [ImportacaoController::class, 'divergenciasPdf'])
        ->middleware('throttle:pesado')->name('importacao.divergencias.pdf')
        ->middleware('baixado:PDF das divergências da importação');
    });
});

/*
| VISTORIAS (vistoria por modelo, a "vistoria guiada").
| Nasceu como página de teste em 22/11/2026 e substituiu a vistoria de obra
| em 26/11/2026. A página é a tela da vistoria; o mapa, a Documentos, o
| protocolo e a sinalização a abrem com o vínculo já escolhido (?nova=1&…).
*/
Route::middleware(['auth', 'auth.session', 'interno'])->group(function () {
    Route::get('/vistorias-guiadas', [\App\Http\Controllers\VistoriaGuiadaController::class, 'pagina'])->name('vg.pagina');
    Route::get('/vistorias-guiadas/arquivos/{arquivo}', [\App\Http\Controllers\VistoriaGuiadaController::class, 'arquivo'])
        ->whereNumber('arquivo')->name('vg.arquivo')
        ->middleware('baixado:Arquivo da vistoria');
    Route::get('/vistorias-guiadas/{vistoria}/relatorio', [\App\Http\Controllers\VistoriaGuiadaController::class, 'relatorio'])
        ->whereNumber('vistoria')->name('vg.relatorio');
    Route::get('/vistorias-guiadas/{vistoria}/relatorio.pdf', [\App\Http\Controllers\VistoriaGuiadaController::class, 'relatorioPdf'])
        ->whereNumber('vistoria')->middleware('throttle:pesado')->name('vg.relatorio.pdf')
        ->middleware('baixado:Relatório de vistoria em PDF');

    Route::prefix('api/vistorias-guiadas')->middleware('throttle:api')->controller(\App\Http\Controllers\VistoriaGuiadaController::class)->group(function () {
        Route::get('/modelos', 'modelos');
        Route::post('/modelos', 'criarModelo');
        Route::post('/modelos/exemplos', 'exemplos');
        Route::put('/modelos/{modelo}', 'salvarModelo')->whereNumber('modelo');
        Route::post('/modelos/{modelo}/publicar', 'publicar')->whereNumber('modelo');
        // Textos padrão do parecer: todos leem, o administrador cadastra.
        Route::get('/pareceres', 'pareceres');
        Route::post('/pareceres', 'salvarParecer');
        Route::put('/pareceres/{parecer}', 'salvarParecer')->whereNumber('parecer');
        Route::delete('/pareceres/{parecer}', 'apagarParecer')->whereNumber('parecer');
        Route::get('/', 'vistorias');
        Route::post('/', 'criarVistoria')->middleware('throttle:pesado');
        Route::get('/{vistoria}', 'mostrar')->whereNumber('vistoria');
        Route::put('/{vistoria}/andamento', 'andamento')->whereNumber('vistoria');
        Route::post('/{vistoria}/concluir', 'concluir')->whereNumber('vistoria');
        Route::post('/{vistoria}/fotos', 'foto')->whereNumber('vistoria');
        Route::post('/{vistoria}/anexos', 'anexar')->whereNumber('vistoria')->middleware('throttle:pesado');
        Route::delete('/arquivos/{arquivo}', 'apagarArquivoRota')->whereNumber('arquivo');
        Route::post('/{vistoria}/livres', 'criarLivre')->whereNumber('vistoria');
        Route::delete('/livres/{livre}', 'apagarLivre')->whereNumber('livre');
        Route::get('/vinculos/busca', 'buscarVinculo');
        // O rótulo de um vínculo pelo id: a vistoria aberta do mapa já vem ligada.
        Route::get('/vinculos/rotulo', 'rotuloRota');
        Route::post('/{vistoria}/vinculos', 'ligar')->whereNumber('vistoria');
        Route::delete('/vinculos/{vinculo}', 'desligar')->whereNumber('vinculo');
        Route::get('/agentes', 'agentes');
        Route::post('/{vistoria}/fiscais', 'relacionar')->whereNumber('vistoria');
        Route::delete('/{vistoria}/fiscais/{usuario}', 'desrelacionar')->whereNumber(['vistoria', 'usuario']);
        Route::post('/{vistoria}/assinar', 'assinar')->whereNumber('vistoria');
    });
});

// Páginas de teste que ficam só na máquina de quem desenvolve (o arquivo está
// no .gitignore). Em produção ele não existe e nada é registrado.
if (is_file(__DIR__ . '/teste-local.php')) {
    require __DIR__ . '/teste-local.php';
}
