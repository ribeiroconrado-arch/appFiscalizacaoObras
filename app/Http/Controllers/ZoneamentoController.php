<?php

namespace App\Http\Controllers;

use App\Models\Lote;
use App\Services\ZoneamentoDosLotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** O zoneamento na ficha do imóvel, no mapa e em vários lotes. Ver App\Services\ZoneamentoDosLotes. */
class ZoneamentoController extends Controller
{
    /** Lotes por gravação. O maior bairro tem perto de 3 mil. */
    private const MAXIMO = 10000;

    public function __construct(private ZoneamentoDosLotes $svc)
    {
    }

    public function mostrar(Request $request, Lote $lote): JsonResponse
    {
        abort_if($lote->em_revisao && ! $request->user()?->podeCurarCadastro(), 404);

        return response()->json($this->svc->doLote($lote) + ['pode_editar' => $this->pode($request)]);
    }

    /**
     * GET /api/mapa/zoneamento — a camada do mapa. O bairro em revisão só vai para o curador.
     *
     * `?guardado=1` devolve na hora o último desenho (204 se não há), com a versão
     * em X-Versao; `?andamento=1&tenho=<versão>` confere, e só manda o desenho se mudou.
     */
    public function mapa(Request $request): JsonResponse|StreamedResponse|Response
    {
        $comRevisao = (bool) $request->user()?->podeCurarCadastro();
        if ($request->boolean('guardado')) {
            $json = $this->svc->guardada($comRevisao);
            if ($json === null) {
                return response()->noContent();
            }
            $r = JsonResponse::fromJsonString($json)->header('X-Versao', sha1($json))
                ->header('Cache-Control', 'private, no-cache')->setEtag(sha1($json));
            $r->isNotModified($request);   // igual ao que o navegador tem: 304, sem baixar de novo

            return $r;
        }
        if ($request->boolean('andamento')) {
            return $this->mapaComAndamento($comRevisao, (string) $request->query('tenho'), str_contains((string) $request->header('Accept-Encoding'), 'gzip'));
        }
        $json = $this->svc->daCidade($comRevisao);

        // O tamanho antes do gzip: é o que a barra de progresso do mapa conta.
        return JsonResponse::fromJsonString($json)->header('X-Tamanho', (string) strlen($json));
    }

    /**
     * O mesmo desenho, contando o andamento enquanto prepara: uma linha
     * `{"fase","feitos","total"}` por passo, a linha `{"tamanho","versao"}` e,
     * depois dela, o desenho; ou só `{"igual":true}`, se é o que o mapa já tem. Se falhar no meio, a última linha é `{"erro":true}`: o
     * status 200 já foi.
     */
    private function mapaComAndamento(bool $comRevisao, string $tenho, bool $gzip): StreamedResponse
    {
        return response()->stream(function () use ($comRevisao, $tenho, $gzip) {
            set_time_limit(300);   // refazer a cidade inteira passa dos 30 s do padrão
            // Compacta aqui, soltando a cada passo: o middleware só compacta a resposta inteira.
            $z = $gzip ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 5]) : null;
            $enviar = function (string $texto, bool $fim = false) use ($z) {
                echo $z ? deflate_add($z, $texto, $fim ? ZLIB_FINISH : ZLIB_SYNC_FLUSH) : $texto;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            try {
                $json = $this->svc->daCidade($comRevisao, fn (string $fase, int $feitos, int $total) => $enviar(json_encode(compact('fase', 'feitos', 'total')) . "\n"));
                $versao = sha1($json);
                if ($versao === $tenho) {
                    $enviar("{\"igual\":true}\n", true);

                    return;
                }
                $enviar(json_encode(['tamanho' => strlen($json), 'versao' => $versao]) . "\n");
                $enviar($json, true);
            } catch (\Throwable $e) {
                report($e);
                $enviar("{\"erro\":true}\n", true);
            }
        }, 200, array_filter([
            'Content-Type'      => 'application/x-ndjson',
            'Content-Encoding'  => $gzip ? 'gzip' : null,
            'Vary'              => 'Accept-Encoding',
            'Cache-Control'     => 'no-store',
            'X-Accel-Buffering' => 'no',   // o Nginx seguraria os avisos até o fim
        ]));
    }

    public function salvar(Request $request, Lote $lote): JsonResponse
    {
        if (! $this->pode($request)) {
            return response()->json(['message' => 'Só o curador do cadastro pode alterar o zoneamento.'], 403);
        }
        $d = $request->validate([
            'data_unificacao' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ] + $this->regrasDaZona(), $this->mensagensDaZona() + [
            'data_unificacao.before_or_equal' => 'A data da unificação não pode ser futura.',
        ]);

        DB::transaction(function () use ($d, $lote, $request) {
            // Só mexe na zona se ela mudou: gravar a data não vira "alterou zoneamento".
            $atual = DB::table('lote_zoneamentos')->where('lote_id', $lote->id)->get();
            $novas = array_map(fn ($z) => mb_strtoupper(trim($z)), $d['zonas']);
            if ($atual->pluck('zona')->sort()->values()->all() !== collect($novas)->unique()->sort()->values()->all()
                || ($novas && $atual->first()?->fundamento !== $d['fundamento'])) {
                $this->svc->informar($lote, $d['zonas'], $d['fundamento'] ?? null, $request->user()->id);
            }
            $ato = $this->svc->unificacaoDe($lote->id);
            if ($ato && array_key_exists('data_unificacao', $d) && $d['data_unificacao'] !== $ato->data_do_ato) {
                DB::table('lote_atos')->where('id', $ato->id)->update(['data_do_ato' => $d['data_unificacao']]);
                $lote->registrarAuditoria('alterou data da unificação',
                    ['data' => $ato->data_do_ato], ['data' => $d['data_unificacao']]);
            }
        });

        return $this->mostrar($request, $lote);
    }

    /** GET /api/zoneamento/bairros — os bairros com lote e as quadras de cada um, para aplicar a zona. */
    public function bairros(Request $request): JsonResponse
    {
        if (! $this->pode($request)) {
            return response()->json(['message' => 'Só o curador do cadastro pode alterar o zoneamento.'], 403);
        }

        return response()->json(['bairros' => $this->svc->bairrosComLotes()]);
    }

    /** GET /api/zoneamento/bairro?bairro= — os lotes do bairro, com contorno e zona, para marcar no mapa. */
    public function bairro(Request $request): JsonResponse
    {
        abort_unless($this->pode($request), 403, 'Só o curador do cadastro pode alterar o zoneamento.');
        $d = $request->validate(['bairro' => ['required', 'string', 'max:160']]);

        return response()->json(['lotes' => $this->svc->lotesDoBairro($d['bairro'])]);
    }

    /** GET /api/zoneamento/area?oeste=&sul=&leste=&norte= — que bairros têm lote ali. */
    public function area(Request $request): JsonResponse
    {
        abort_unless($this->pode($request), 403, 'Só o curador do cadastro pode alterar o zoneamento.');
        $d = $request->validate(array_fill_keys(['oeste', 'leste'], ['required', 'numeric', 'between:-180,180']) + array_fill_keys(['sul', 'norte'], ['required', 'numeric', 'between:-90,90']));

        return response()->json(['bairros' => $this->svc->bairrosNaArea((float) $d['oeste'], (float) $d['sul'], (float) $d['leste'], (float) $d['norte'])]);
    }

    /** POST /api/zoneamento/lotes/previa — quem receberia a zona. Não grava nada. */
    public function previaVarios(Request $request): JsonResponse
    {
        [$d, $a, $erro] = $this->varios($request);
        if ($erro) {
            return $erro;
        }
        $r = $a['recebem'];

        return response()->json([
            'recebem'   => $r->count(),
            'ja_tinham' => $r->filter(fn ($l) => $a['antes'][$l->id] !== [])->count(),
            'ficam'     => count($a['antes']) - $r->count(),
            'desconhecidas' => $this->svc->desconhecidas($d['zonas']),
        ]);
    }

    /** POST /api/zoneamento/lotes — grava. `esperados` é o total que a prévia mostrou. */
    public function salvarVarios(Request $request): JsonResponse
    {
        [$d, $a, $erro] = $this->varios($request);
        if ($erro) {
            return $erro;
        }
        $n = $a['recebem']->count();
        if ($n !== (int) ($d['esperados'] ?? -1)) {
            return response()->json(['message' => "Os lotes mudaram desde a conferência: agora são {$n}. Confira de novo."], 409);
        }
        $this->svc->informarVarios($a, $d['zonas'], $d['fundamento'] ?? null, $request->user()->id);

        return response()->json(['alterados' => $n, 'message' => $n === 1 ? 'Zoneamento gravado em 1 lote.' : "Zoneamento gravado em {$n} lotes."]);
    }

    /** @return array{0:array,1:array,2:?JsonResponse} */
    private function varios(Request $request): array
    {
        if (! $this->pode($request)) {
            return [[], [], response()->json(['message' => 'Só o curador do cadastro pode alterar o zoneamento.'], 403)];
        }
        $d = $request->validate([
            'ids'         => ['required', 'array', 'min:1', 'max:' . self::MAXIMO],
            'so_sem_zona' => ['required', 'boolean'],
            'esperados'   => ['nullable', 'integer'],
        ] + $this->regrasDaZona(), $this->mensagensDaZona());

        // Aqui, e não na validação: a regra por item, em milhares deles, custa segundos.
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($d['ids'], 'is_scalar')))));

        return [$d, $this->svc->alcancar($ids, (bool) $d['so_sem_zona'], $d['zonas'] === []), null];
    }

    private function regrasDaZona(): array
    {
        return [
            'zonas'      => ['present', 'array', 'max:6'],
            'zonas.*'    => ['required', 'string', 'max:30', 'regex:/^[A-Za-zÀ-ÿ0-9][A-Za-zÀ-ÿ0-9 \-\/]*$/u'],
            'fundamento' => ['nullable', 'required_with:zonas.0', 'string', 'max:200'],
        ];
    }

    private function mensagensDaZona(): array
    {
        return ['fundamento.required_with' => 'Informe a lei ou o motivo do zoneamento.', 'ids.max' => 'São lotes demais de uma vez. Aplique por partes, até 10 mil lotes.', 'zonas.*.regex' => 'Escreva a sigla da zona, como ZR1 ou ZC2.'];
    }

    /** A zona tem efeito legal: o curador externo, que só corrige desenho, não a muda. */
    private function pode(Request $request): bool
    {
        $u = $request->user();

        return (bool) ($u?->podeCurarCadastro() && $u->canEdit());
    }
}
