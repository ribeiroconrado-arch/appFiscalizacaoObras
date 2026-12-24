<?php

namespace App\Http\Controllers;

use App\Models\Lote;
use App\Services\ZoneamentoDosLotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** O bloco Zoneamento da ficha do imóvel. Ver App\Services\ZoneamentoDosLotes. */
class ZoneamentoController extends Controller
{
    public function __construct(private ZoneamentoDosLotes $svc)
    {
    }

    public function mostrar(Request $request, Lote $lote): JsonResponse
    {
        abort_if($lote->em_revisao && ! $request->user()?->podeCurarCadastro(), 404);

        return response()->json($this->svc->doLote($lote) + ['pode_editar' => $this->pode($request)]);
    }

    /** GET /api/mapa/zoneamento — a camada do mapa. O bairro em revisão só vai para o curador. */
    public function mapa(Request $request): JsonResponse
    {
        return JsonResponse::fromJsonString($this->svc->daCidade((bool) $request->user()?->podeCurarCadastro()));
    }

    public function salvar(Request $request, Lote $lote): JsonResponse
    {
        if (! $this->pode($request)) {
            return response()->json(['message' => 'Só o curador do cadastro pode alterar o zoneamento.'], 403);
        }
        $d = $request->validate([
            'zonas'           => ['present', 'array', 'max:6'],
            'zonas.*'         => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \-\/]*$/'],
            'fundamento'      => ['nullable', 'required_with:zonas.0', 'string', 'max:200'],
            'data_unificacao' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'fundamento.required_with' => 'Informe a lei ou o motivo do zoneamento.',
            'zonas.*.regex'            => 'Escreva a sigla da zona, como ZR1 ou ZC2.',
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

    /** A zona tem efeito legal: o curador externo, que só corrige desenho, não a muda. */
    private function pode(Request $request): bool
    {
        $u = $request->user();

        return (bool) ($u?->podeCurarCadastro() && $u->canEdit());
    }
}
