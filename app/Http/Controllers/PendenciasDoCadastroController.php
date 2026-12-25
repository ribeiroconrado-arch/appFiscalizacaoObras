<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\ErrosDoCadastro;
use App\Services\PendenciasDoCadastro;
use App\Support\InscricaoImobiliaria;
use App\Support\PlanilhaXlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A aba ERROS DO CADASTRO da conferência (ver App\Services\PendenciasDoCadastro).
 * Só curador, como o resto da conferência; nome e CPF de dono não passam aqui.
 *
 *   GET  /api/conferencias/cadastro             a lista e as contagens (bairro vazio = todos)
 *   POST /api/conferencias/cadastro/atualizar   verifica de novo
 *   POST /api/conferencias/cadastro/marcar      andamento: por ids, ou todos os do filtro
 *   POST /api/conferencias/cadastro/apontar     pendência do mapa é erro do cadastro (ou desfaz)
 *   GET  /conferencias/cadastro/planilha        o que está no filtro, em .xlsx
 */
class PendenciasDoCadastroController extends Controller
{
    /** Quantas linhas a tela mostra; as contagens e a planilha são sempre completas. */
    private const NA_TELA = 300;

    public function __construct(private PendenciasDoCadastro $pendencias) {}

    private const FILTRO = [
        'bairro' => ['nullable', 'string', 'max:160'],
        'cartao' => ['nullable', 'in:1,2,3,enviada,certa,corrigida'],
        'busca'  => ['nullable', 'string', 'max:120'],
    ];

    private function exigirCurador(Request $r): void
    {
        abort_unless($r->user()->podeCurarCadastro(), 403, 'A conferência com o cadastro é do curador.');
    }

    /** O código do bairro do desenho; nulo = todos. Bairro sem ligação não vira "todos". */
    private function codigo(?string $bairro): ?string
    {
        if ($bairro === null || $bairro === '') {
            return null;
        }

        return (new BairrosDoDesenho())->codigos()[BairrosDoDesenho::chave($bairro)]
            ?? abort(422, 'Este bairro ainda não foi ligado a um bairro do cadastro.');
    }

    public function index(Request $r): JsonResponse
    {
        $this->exigirCurador($r);
        $d = $r->validate(self::FILTRO);
        $codigo = $this->codigo($d['bairro'] ?? null);
        $q = $this->pendencias->consulta($codigo, $d['cartao'] ?? null, $d['busca'] ?? null);
        $total = (clone $q)->count();
        $linhas = $q->limit(self::NA_TELA)->get();

        // "Ver no mapa": o lote da inscrição ou, sem ele, um lote da mesma quadra.
        $insc = $linhas->pluck('inscricao')->map(fn ($i) => (string) $i);
        $lotes = [];
        foreach (['inscricao_montada', 'inscricao_imobiliaria'] as $campo) {
            $valores = $insc->flatMap(fn ($i) => [$i, InscricaoImobiliaria::formatar($i)])->all();
            foreach (DB::table('lotes')->where('situacao', 'ativo')->whereIn($campo, $valores)->pluck('id', $campo) as $i => $id) {
                $lotes[InscricaoImobiliaria::normalizar((string) $i)] = (int) $id;
            }
        }
        $quadras = [];
        $nomes = $linhas->pluck('user_id')->filter()->unique();
        $nomes = $nomes->isEmpty() ? collect() : DB::table('users')->whereIn('id', $nomes)->pluck('name', 'id');

        return response()->json([
            'contagens' => $this->pendencias->contagens($codigo),
            'total'     => $total,
            'nunca'     => ! DB::table('cadastro_pendencias')->exists(),
            'linhas'    => $linhas->map(function ($p) use ($lotes, &$quadras, $nomes) {
                $i = (string) $p->inscricao;
                $lote = $lotes[$i] ?? null;
                $quadra = substr($i, 0, 9);
                if (! $lote) {
                    $quadras[$quadra] ??= (int) DB::table('lotes')->where('situacao', 'ativo')
                        ->where(fn ($q) => $q->where('inscricao_montada', 'like', $quadra . '%')
                            ->orWhere('inscricao_montada', 'like', substr($i, 0, 2) . '.' . substr($i, 2, 3) . '.' . substr($i, 5, 3) . '.' . $i[8] . '%'))
                        ->min('id');
                }

                return [
                    'id' => (int) $p->id, 'inscricao' => InscricaoImobiliaria::formatar($i), 'bairro' => $p->nome_bairro,
                    'quadra' => ltrim(substr($i, 5, 3), '0'),
                    'lote' => ltrim(substr($i, 8, 4), '0') . (str_ends_with($i, '000') ? '' : '.' . substr($i, 12)),
                    'tipo' => ErrosDoCadastro::TIPOS[$p->tipo] ?? $p->tipo, 'prioridade' => (int) $p->prioridade,
                    'motivo' => $p->motivo, 'conferir' => $p->conferir, 'dados' => json_decode($p->dados ?? '[]', true),
                    'situacao' => $p->situacao, 'situacao_motivo' => $p->situacao_motivo,
                    'situacao_por' => $p->situacao_em ? ($nomes[$p->user_id] ?? 'sistema') : null,
                    'situacao_em' => $p->situacao_em ? date('d/m/Y', strtotime($p->situacao_em)) : null,
                    'curador' => $p->origem === 'curador',
                    'lote_id' => $lote, 'quadra_lote_id' => $lote ? null : ($quadras[$quadra] ?: null),
                ];
            })->values(),
        ]);
    }

    public function atualizar(Request $r): JsonResponse
    {
        $this->exigirCurador($r);
        $d = $r->validate(['bairro' => self::FILTRO['bairro']]);
        $n = $this->pendencias->atualizar($this->codigo($d['bairro'] ?? null));

        return response()->json(['message' => number_format($n, 0, ',', '.') . ' caso(s) em aberto.']);
    }

    public function marcar(Request $r): JsonResponse
    {
        $this->exigirCurador($r);
        $d = $r->validate(self::FILTRO + [
            'situacao' => ['required', 'in:aberta,enviada,certa'],
            'motivo'   => ['nullable', 'string', 'max:500'],
            'ids'      => ['required_without:todos', 'array', 'max:3000'],
            'ids.*'    => ['integer'],
            'todos'    => ['nullable', 'boolean'],
            'ate'      => ['nullable', 'integer'],
        ]);
        $motivo = trim((string) ($d['motivo'] ?? '')) ?: null;
        if ($d['situacao'] === 'certa' && mb_strlen((string) $motivo) < 10) {
            return response()->json(['message' => 'Diga por que está certo assim, em ao menos 10 caracteres.'], 422);
        }
        // "Todos" é só para dizer que a planilha baixada foi enviada.
        if (! empty($d['todos']) && $d['situacao'] !== 'enviada') {
            return response()->json(['message' => 'Em conjunto, só dá para marcar como enviado.'], 422);
        }
        $ids = ! empty($d['todos'])
            ? $this->pendencias->consulta($this->codigo($d['bairro'] ?? null), $d['cartao'] ?? null, $d['busca'] ?? null)
                ->where('situacao', 'aberta')->when($d['ate'] ?? null, fn ($q, $ate) => $q->where('id', '<=', $ate))
                ->pluck('id')->all()
            : $d['ids'];
        $n = $this->pendencias->marcar(array_map('intval', $ids), $d['situacao'], $motivo);

        return response()->json(['message' => $n === 1 ? 'Situação guardada.' : "{$n} casos atualizados.", 'mudaram' => $n]);
    }

    public function apontar(Request $r): JsonResponse
    {
        $this->exigirCurador($r);
        $d = $r->validate([
            'bairro'    => ['required', 'string', 'max:160'],
            'inscricao' => ['required', 'string', 'max:30'],
            'desfazer'  => ['nullable', 'boolean'],
        ]);
        $insc = InscricaoImobiliaria::normalizar($d['inscricao']);
        try {
            if (! empty($d['desfazer'])) {
                $this->pendencias->devolver($d['inscricao']);
            } else {
                // Só o que a conferência deste bairro apontou — e o texto é dela.
                $res = ConferenciaBairroController::resultadoGuardado(
                    DB::table('conferencias_bairro')->where('bairro', $d['bairro'])->first()) ?? [];
                $motivo = null;
                foreach (['area_diferente', 'inativos', 'nao_encontrados', 'sem_lote'] as $tipo) {
                    foreach ($res[$tipo] ?? [] as $l) {
                        if ($insc && InscricaoImobiliaria::normalizar($l['inscricao'] ?? null) === $insc) {
                            $motivo ??= $this->motivo($tipo, $l);
                        }
                    }
                }
                if (! $motivo) {
                    return response()->json(['message' => 'Esta inscrição não está na conferência do bairro. Confira de novo.'], 422);
                }
                $this->pendencias->apontar($d['inscricao'], $motivo);
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => empty($d['desfazer']) ? 'Foi para a aba Erros do cadastro.' : 'Voltou para a lista do mapa.',
            'erros_cadastro' => $this->pendencias->apontadas($this->codigo($d['bairro'])),
            'erros_motivos'  => (object) $this->pendencias->motivos($this->codigo($d['bairro'])),
        ]);
    }

    private function motivo(string $tipo, array $l): string
    {
        $m2 = fn ($v) => $v === null ? 'sem área' : number_format((float) $v, 2, ',', '.') . ' m²';

        return match ($tipo) {
            'area_diferente'  => $l['fracoes'] ?? 'No mapa ' . $m2($l['area_desenho'] ?? null) . ', no cadastro ' . $m2($l['area_cadastro'] ?? null)
                . (isset($l['area_propria']) ? ' (' . $m2($l['area_propria']) . ' próprios do lote)' : ''),
            'inativos'        => 'O lote existe no mapa e a inscrição está inativa no cadastro',
            'nao_encontrados' => 'O lote existe no mapa e o cadastro não tem a inscrição',
            'sem_lote'        => 'Inscrição ativa de ' . $m2($l['area_m2'] ?? null) . ' que não corresponde a lote nenhum',
        };
    }

    public function planilha(Request $r): \Symfony\Component\HttpFoundation\Response
    {
        $this->exigirCurador($r);
        $d = $r->validate(self::FILTRO);
        $codigo = $this->codigo($d['bairro'] ?? null);
        $prio = [1 => '1 - alta', 2 => '2 - média', 3 => '3 - baixa'];
        $sit = ['aberta' => 'A conferir', 'enviada' => 'Enviado ao tributário', 'certa' => 'Está certo assim', 'corrigida' => 'Corrigido'];
        $casos = $this->pendencias->consulta($codigo, $d['cartao'] ?? null, $d['busca'] ?? null)->get();
        $linhas = $casos->map(function ($p) use ($prio, $sit) {
            $x = json_decode($p->dados ?? '[]', true) + array_fill_keys(['mapa', 'area', 'testada', 'fundo', 'direito', 'esquerdo', 'medidas', 'logradouro', 'numero'], null);
            $i = (string) $p->inscricao;

            return [$prio[$p->prioridade] ?? '', InscricaoImobiliaria::formatar($i), $p->nome_bairro, ltrim(substr($i, 5, 3), '0'),
                ltrim(substr($i, 8, 4), '0') . (str_ends_with($i, '000') ? '' : '.' . substr($i, 12)),
                $x['logradouro'], $x['numero'], $x['testada'], $x['fundo'], $x['direito'], $x['esquerdo'], $x['medidas'], $x['area'], $x['mapa'],
                ErrosDoCadastro::TIPOS[$p->tipo] ?? $p->tipo, $p->motivo, $p->conferir, $sit[$p->situacao] ?? '', $p->situacao_motivo];
        })->all();
        $nome = 'erros-do-cadastro-' . \Illuminate\Support\Str::slug(($d['bairro'] ?? '') ?: 'todos-os-bairros') . '-' . now()->format('Y-m-d') . '.xlsx';

        return response(PlanilhaXlsx::gerar('Erros do cadastro', ['Prioridade', 'Inscrição', 'Bairro', 'Quadra', 'Lote', 'Rua', 'Número',
            'Frente (m)', 'Fundo (m)', 'Lado direito (m)', 'Lado esquerdo (m)', 'Área pelas medidas (m²)', 'Área no cadastro (m²)', 'Área no mapa (m²)',
            'O que parece', 'Motivo', 'O que conferir', 'Situação', 'Observação'], $linhas,
            [11, 22, 30, 8, 10, 28, 9, 10, 10, 14, 15, 22, 21, 17, 34, 70, 44, 22, 40]), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="' . $nome . '"',
                'Cache-Control' => 'no-store, private',
                // "Marcar como enviados" vale só para o que saiu nesta planilha.
                'X-Ultimo-Caso' => (string) ($casos->max('id') ?? 0),
                'X-Content-Type-Options' => 'nosniff',
            ]);
    }
}
