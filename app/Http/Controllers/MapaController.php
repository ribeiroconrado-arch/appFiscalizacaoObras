<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\InscricoesGravadas;
use App\Repositories\LoteRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * API do mapa e da identificação por GPS.
 *
 * Substitui, no protótipo da Etapa 3, os dois únicos pontos que falavam com
 * dados: o GeoJSON estático e a busca espacial que rodava no navegador.
 */
class MapaController extends Controller
{
    public function __construct(private LoteRepository $lotes) {}

    /**
     * GET /api/mapa/google-sessao
     *
     * Token de sessão da Map Tiles API do Google.
     *
     * O Google não serve tile por URL fixa como Esri e Mapbox: é preciso
     * abrir uma sessão e repetir o token em cada requisição. O token dura
     * cerca de duas semanas, então é criado no SERVIDOR e guardado em cache —
     * se cada aparelho abrisse a própria sessão, seriam dezenas de chamadas
     * por dia à API só para começar a desenhar o mapa.
     *
     * A chave ainda vai para o navegador, porque a URL do tile a exige; o que
     * a protege é a restrição por referrer no console do Google.
     */
    public function googleSessao(): JsonResponse
    {
        $chave = config('gis.google_key');
        if (! $chave) {
            return response()->json(['message' => 'Google Maps não configurado.'], 404);
        }

        $dados = Cache::remember('mapa:google-sessao', now()->addDays(10), function () use ($chave) {
            $r = Http::timeout(15)
                ->post('https://tile.googleapis.com/v1/createSession?key=' . $chave, [
                    'mapType'  => 'satellite',
                    'language' => 'pt-BR',
                    'region'   => 'BR',
                    // Explícito, e não deixado para a escolha automática do Google:
                    // esta camada é satélite opaco, sem sobreposição nenhuma, então
                    // não há motivo para PNG (que a própria documentação recomenda só
                    // para bloco com transparência) — e PNG sem perda tende a exigir
                    // mais trabalho de descompressão que JPEG para foto contínua, que
                    // é onde um aparelho fraco (relatado: Tab A9+) sente o carregamento
                    // do tile depois de o zoom já ter assentado.
                    'imageFormat' => 'jpeg',
                ]);

            // Sem sessão não há tile. Devolver null mantém o mapa funcionando
            // com o satélite da Esri em vez de derrubar a tela.
            if (! $r->successful()) {
                return ['erro' => $r->json('error.message') ?? 'falha ao abrir sessão'];
            }

            return [
                'session'   => $r->json('session'),
                'expiry'    => $r->json('expiry'),
                'creditos'  => $this->creditosDaImagem($r->json('session'), $chave),
            ];
        });

        if (isset($dados['erro'])) {
            // Não fica em cache um erro que o administrador pode já ter
            // corrigido no console do Google.
            Cache::forget('mapa:google-sessao');
            return response()->json(['message' => $dados['erro']], 502);
        }

        return response()->json([
            'session'  => $dados['session'],
            // A chave que vai para o NAVEGADOR é outra: a do servidor fica
            // trancada por IP e não pode sair daqui. Ver config/gis.php.
            'key'      => config('gis.google_key_navegador'),
            'creditos' => $dados['creditos'] ?? null,
        ]);
    }

    /**
     * GET /api/mapa/google-sessao-ruas — a sessão do MAPA DE RUAS do Google, sem
     * comércio nem pontos de interesse. É o fundo da prancheta de edição de
     * lotes (desenho, desmembramento, unificação).
     *
     * A prancheta precisa do traçado — ruas, quadras, o nome das ruas —, e
     * não de restaurante, loja, ponto de ônibus e ícone: por cima de um
     * desenho técnico isso é ruído. O estilo abaixo desliga tudo o que é
     * "ponto de interesse" e transporte, e os ícones das vias; o resto fica.
     *
     * Sessão própria, separada da do satélite (googleSessao): o tipo de mapa e
     * o estilo são definidos na criação da sessão, não em cada pedido de tile.
     */
    public function googleSessaoRuas(): JsonResponse
    {
        $chave = config('gis.google_key');
        if (! $chave) {
            return response()->json(['message' => 'Google Maps não configurado.'], 404);
        }

        $dados = Cache::remember('mapa:google-sessao-ruas', now()->addDays(10), function () use ($chave) {
            $fora = fn (string $o, ?string $elemento = null) => array_filter([
                'featureType' => $o, 'elementType' => $elemento,
                'stylers'     => [['visibility' => 'off']],
            ]);
            $r = Http::timeout(15)
                ->post('https://tile.googleapis.com/v1/createSession?key=' . $chave, [
                    'mapType'  => 'roadmap',
                    'language' => 'pt-BR',
                    'region'   => 'BR',
                    // Blocos de 512px: o traço fino das ruas continua nítido
                    // quando a prancheta amplia o fundo.
                    'scale'    => 'scaleFactor2x',
                    'highDpi'  => true,
                    'styles'   => [
                        $fora('poi'),                    // comércio, serviços, igrejas, escolas, parques…
                        $fora('transit'),                // pontos e linhas de ônibus
                        $fora('road', 'labels.icon'),    // escudos e setas das vias
                        $fora('administrative.land_parcel'),
                    ],
                ]);

            if (! $r->successful()) {
                return ['erro' => $r->json('error.message') ?? 'falha ao abrir sessão'];
            }

            return ['session' => $r->json('session'), 'expiry' => $r->json('expiry')];
        });

        if (isset($dados['erro'])) {
            Cache::forget('mapa:google-sessao-ruas');
            return response()->json(['message' => $dados['erro']], 502);
        }

        return response()->json([
            'session' => $dados['session'],
            'key'     => config('gis.google_key_navegador'),
        ]);
    }

    /**
     * Crédito da imagem aérea: quem a produziu e de que ano ela é.
     *
     * ── Sobre a DATA ──
     *
     * A Map Tiles API não devolve a data de captura de cada imagem. Foi
     * conferido contra a API, não suposto: o endpoint `viewport` responde só
     * `copyright` e `maxZoomRects` — nada de `imageryDate`. O ano do copyright
     * é a informação de tempo que existe, e é ela que vai para a tela. Dizer
     * "imagem de 2026" quando o Google só afirma o ano do direito autoral já é
     * o limite do que o dado sustenta; inventar dia e mês seria pior do que
     * não mostrar nada, porque numa fiscalização a data da imagem é prova.
     *
     * ── Sobre a obrigação ──
     *
     * Exibir este crédito não é enfeite: os termos da API exigem a atribuição
     * que o `viewport` devolve, e ela muda conforme o fornecedor da imagem
     * naquela área (aqui, Airbus e Maxar). O "© Google" fixo que estava no
     * código não cumpria isso.
     *
     * Uma chamada por sessão, guardada junto dela: a área do município inteiro
     * tem o mesmo crédito, e refazer a consulta a cada movimento do mapa seria
     * uma requisição paga por arrasto de dedo.
     */
    private function creditosDaImagem(?string $sessao, string $chave): ?string
    {
        $ext = $this->lotes->extensao();
        if (! $sessao || ! $ext) {
            return null;
        }

        $r = Http::timeout(10)->get('https://tile.googleapis.com/tile/v1/viewport', [
            'session' => $sessao,
            'key'     => $chave,
            'zoom'    => 18,
            'north'   => $ext['norte'], 'south' => $ext['sul'],
            'east'    => $ext['leste'], 'west'  => $ext['oeste'],
        ]);

        // Sem crédito o mapa continua funcionando — mostra o "© Google" de
        // sempre. Falhar aqui derrubaria a camada inteira por causa de um
        // rodapé.
        return $r->successful() ? $r->json('copyright') : null;
    }

    /**
     * GET /api/mapa/lotes?bbox=oeste,sul,leste,norte
     *
     * Devolve só o que está na tela. Sem o recorte por bbox, o município
     * inteiro (23.662 polígonos) viria numa resposta só e travaria o aparelho
     * do fiscal — que é justamente o dispositivo alvo.
     */
    public function lotes(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'bbox' => ['required', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/'],
        ], [
            'bbox.required' => 'Informe bbox=oeste,sul,leste,norte.',
            'bbox.regex'    => 'bbox deve ter 4 números: oeste,sul,leste,norte.',
        ]);

        [$oeste, $sul, $leste, $norte] = array_map('floatval', explode(',', $dados['bbox']));

        if ($oeste >= $leste || $sul >= $norte) {
            return response()->json(['message' => 'bbox invertido: oeste<leste e sul<norte.'], 422);
        }

        $max = (float) config('gis.bbox_max_graus');
        if ($leste - $oeste > $max || $norte - $sul > $max) {
            return response()->json(['message' => 'Área grande demais: aproxime o mapa.'], 422);
        }

        $limite = (int) config('gis.max_lotes');
        // O bairro importado e ainda em revisão só é pintado para o curador,
        // e só quando ele pede — o pedido vem do filtro "mostrar lotes em
        // revisão" do painel de alteração cadastral.
        $revisao = $request->boolean('revisao') && $request->user()->podeCurarCadastro();
        // Rascunho de importação é de quem o carregou: outro curador não o vê.
        $u = $request->user();
        $linhas = $this->lotes->porBbox($oeste, $sul, $leste, $norte, $limite, $revisao,
            $u->isAdmin() ? null : $u->id);

        // A tradução bairro-do-desenho → código-do-cadastro é lida UMA VEZ:
        // são milhares de feições por requisição, e uma consulta por lote
        // poria o mapa de joelhos.
        $bairros = new BairrosDoDesenho();
        // A área do terreno que a tela mostra: a do cadastro oficial, quando o
        // lote tem imóvel lá (App\Cadastro\AreaOficial). Lida por bairro.
        $areas = new \App\Cadastro\AreaOficial($bairros);

        // FRAÇÃO IDEAL: quantas unidades cada terreno em condomínio tem — o
        // rótulo do mapa diz "20 · 2 un." e o balão lista as unidades.
        $condominios = array_map(fn ($l) => (int) $l->id, array_filter($linhas, fn ($l) => $l->condominio !== null));
        $unidadesPorTerreno = $condominios
            ? DB::table('lotes')->whereIn('terreno_id', $condominios)->where('situacao', 'ativo')
                ->groupBy('terreno_id')->selectRaw('terreno_id, COUNT(*) n')->pluck('n', 'terreno_id')->all()
            : [];

        // ALERTAS DO CADASTRO: a última conferência de cada bairro presente na
        // resposta, lida uma vez (ConferenciaComCadastro::alertasDoBairro).
        $alertas = [];
        foreach (array_unique(array_map(fn ($l) => $l->bairro, $linhas)) as $nome) {
            $alertas += \App\Services\ConferenciaComCadastro::alertasDoBairro((string) $nome);
        }

        // O ENDEREÇO gravado no lote (do cadastro municipal, pela inscrição).
        // Lote cuja inscrição mudou por um caminho que não passa pela carga
        // (desenho, curadoria) é conferido agora — na imensa maioria das
        // requisições, nenhum.
        $enderecos = new \App\Cadastro\EnderecosGravados($bairros);
        if ($velhos = $enderecos->desatualizados($linhas)) {
            $enderecos->gravar($velhos);
            $novos = DB::table('lotes')->whereIn('id', $velhos)
                ->get(['id', 'endereco_logradouro', 'endereco_numero', 'endereco_bairro', 'endereco_inscricao'])->keyBy('id');
            foreach ($linhas as $l) {
                foreach ((array) ($novos[$l->id] ?? []) as $campo => $valor) { $l->{$campo} = $valor; }
            }
        }

        $feicoes = array_map(fn ($l) => [
            'type'       => 'Feature',
            'geometry'   => json_decode($l->geojson),
            'properties' => [
                'id'          => $l->id,
                // OS DOIS NOMES viajam juntos, e cada tela usa o seu: o
                // desenho rotula o mapa com `bairro` (é o que está escrito na
                // planta que o fiscal tem à frente), e tudo o mais — ficha,
                // vistoria, peça — usa `bairro_oficial`, que é como o registro
                // do município chama o lugar.
                'bairro'      => $l->bairro,
                'bairro_oficial' => $bairros->oficial($l->bairro),
                // E o APELIDO (ou null): rótulo do mapa e linhas curtas, como o
                // resumo da vistoria e do protocolo (Parâmetros › Bairros).
                'apelido'     => $bairros->apelido($l->bairro),
                'quadra'      => $l->quadra,
                'numero_lote' => $l->numero_lote,
                'tag_origem' => \App\Models\Lote::tagOrigem($l->origem ?? null),
                'chave'       => $l->chave,
                // Código oficial do imóvel: é ele que o balão mostra quando
                // existe, no lugar da chave interna de integração.
                //
                // DERIVADA das partes do lote, e não lida da coluna — que está
                // vazia nos 2.239. Era isso que fazia a ficha aberta pelo mapa
                // cair no montador do navegador, que escrevia 000 no lugar do
                // bairro que ele não tinha como conhecer.
                'inscricao'   => $bairros->inscricaoDe($l),
                // logradouro, numero_predial e endereco_bairro.
                ...$enderecos->doLote($l),
                // A área do DESENHO: serve à geometria (desmembrar, unificar).
                'area_gis_m2' => (float) $l->area_gis_m2,
                // A área do TERRENO que se mostra: a do cadastro oficial, ou a
                // do desenho quando o lote não tem imóvel no cadastro.
                // Na UNIDADE de fração ideal a área "do terreno" é a fração dela.
                'area_m2'       => $l->terreno_id ? (float) $l->fracao_ideal_m2 : $areas->doLote($l),
                'area_oficial'  => $l->terreno_id ? false : $areas->doCadastro($l) !== null,
                // Fração ideal: a unidade aponta o terreno; o terreno diz que é
                // condomínio e de quantas unidades.
                'terreno_id'      => $l->terreno_id,
                'unidade'         => $l->terreno_id ? str_pad((string) $l->desmembramento, 3, '0', STR_PAD_LEFT) : null,
                'fracao_ideal_m2' => $l->fracao_ideal_m2 !== null ? (float) $l->fracao_ideal_m2 : null,
                'condominio'      => $l->condominio,
                'unidades'        => $l->condominio ? (int) ($unidadesPorTerreno[$l->id] ?? 0) : null,
                // Medidas da matrícula, para o balão. Nulas na maioria dos lotes
                // vindos do DWG — o balão só mostra a linha quando há as duas.
                'frente_m'    => $l->frente_m !== null ? (float) $l->frente_m : null,
                'fundos_m'    => $l->fundos_m !== null ? (float) $l->fundos_m : null,
                'em_revisao'    => (bool) $l->em_revisao,
                'importacao_id' => $l->importacao_id,
                // Só no lote publicado: o em revisão tem a conferência própria.
                'alerta'        => ! $l->em_revisao ? ($alertas[$l->id] ?? null) : null,
            ],
        ], $linhas);

        // A inscrição que acabou de ser montada fica GRAVADA no lote: se a
        // amarração do bairro cair depois, ela não some da ficha, e fica
        // comparável com o cadastro da prefeitura. Só grava o que mudou — na
        // imensa maioria das requisições, nada.
        $gravadas = new InscricoesGravadas($bairros);
        $gravadas->persistir($gravadas->mudancas($linhas));

        return response()->json([
            'type'     => 'FeatureCollection',
            'features' => $feicoes,
            // O cliente precisa saber que a resposta bateu no teto, para avisar
            // o fiscal em vez de mostrar um mapa incompleto em silêncio.
            'truncado' => count($feicoes) >= $limite,
        ]);
    }

    /** GET /api/mapa/extensao — retângulo de toda a base, para o mapa abrir enquadrado. */
    public function extensao(): JsonResponse
    {
        return response()->json(['extensao' => $this->lotes->extensao(), 'total' => $this->lotes->total()]);
    }

    /**
     * POST /api/localizacao/identificar {lat, lon, accuracy}
     *
     * Implementa o fluxo do §9 do projeto:
     *   acerto direto → devolve o lote;
     *   sem acerto    → devolve candidatos ordenados, para o fiscal confirmar;
     *   nada perto    → diz isso, em vez de forçar um resultado qualquer.
     */
    public function identificar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'lat'      => ['required', 'numeric', 'between:-90,90'],
            'lon'      => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);

        $lat = (float) $d['lat'];
        $lon = (float) $d['lon'];

        // A tolerância acompanha a imprecisão que o próprio aparelho informou:
        // um GPS que se declara preciso a ±40 m não pode ser tratado como um
        // que se declara preciso a ±5 m.
        $tolerancia = min(
            max((float) ($d['accuracy'] ?? 0), (float) config('gis.tolerancia_min')),
            (float) config('gis.tolerancia_max')
        );

        $comEndereco = function (object $l): object {
            static $enderecos = new \App\Cadastro\EnderecosGravados();
            foreach ($enderecos->doLote($l) as $campo => $valor) { $l->{$campo} = $valor; }
            unset($l->endereco_logradouro, $l->endereco_numero, $l->endereco_inscricao);

            return $l;
        };

        if ($lote = $this->lotes->contendo($lat, $lon)) {
            $comEndereco($lote);

            return response()->json([
                'resultado'  => 'exato',
                'lote'       => $lote,
                'tolerancia' => $tolerancia,
            ]);
        }

        $candidatos = array_map($comEndereco, $this->lotes->proximos($lat, $lon, $tolerancia));

        return response()->json([
            'resultado'  => $candidatos ? 'candidatos' : 'nenhum',
            'candidatos' => $candidatos,
            'tolerancia' => $tolerancia,
        ]);
    }
}
