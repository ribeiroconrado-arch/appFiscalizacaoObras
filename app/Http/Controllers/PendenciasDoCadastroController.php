<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\ErrosDoCadastro;
use App\Services\ErrosDoCadastroPdf;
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
 *   GET  /api/conferencias/cadastro/opcoes      quantos casos cada escolha do filtro traria
 *   GET  /conferencias/cadastro/planilha        o que está no filtro, em .xlsx
 *   GET  /conferencias/cadastro/pdf             o mesmo, em PDF para o Setor de Tributação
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
        'origem' => ['nullable', 'in:curador,regra'],
        'tipo'   => ['nullable', 'string', 'max:40'],
        'de'     => ['nullable', 'date_format:Y-m-d'],
        'ate_dia' => ['nullable', 'date_format:Y-m-d'],
    ];

    /**
     * O filtro da tela, na ordem de PendenciasDoCadastro::consulta. Um lugar só:
     * lista, planilha, PDF e "marcar todos" têm de falar dos mesmos casos.
     *
     * @return array{0:?string,1:?string,2:?string,3:array<string,?string>}
     */
    private function filtro(array $d): array
    {
        return [$this->codigo($d['bairro'] ?? null), $d['cartao'] ?? null, $d['busca'] ?? null,
            ['origem' => $d['origem'] ?? null, 'tipo' => $d['tipo'] ?? null, 'de' => $d['de'] ?? null, 'ate' => $d['ate_dia'] ?? null]];
    }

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
        [$codigo, $cartao, $busca, $mais] = $this->filtro($d);
        $q = $this->pendencias->consulta($codigo, $cartao, $busca, $mais);
        $total = (clone $q)->count();
        $ultimo = (int) (clone $q)->reorder()->max('id');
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
            'contagens' => $this->pendencias->contagens($codigo, $busca, $mais),
            'opcoes'    => $this->comOsTipos($this->pendencias->opcoes($codigo, $cartao, $busca, $mais)),
            'total'     => $total,
            // Para o PDF e o "marcar como enviados" falarem só do que a tela contou.
            'ultimo'    => $ultimo,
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
                    'encontrado_em' => $p->created_at ? \Illuminate\Support\Carbon::parse($p->created_at)->setTimezone('America/Cuiaba')->format('d/m/Y') : null,
                    'lote_id' => $lote, 'quadra_lote_id' => $lote ? null : ($quadras[$quadra] ?: null),
                ];
            })->values(),
        ]);
    }

    public function opcoes(Request $r): JsonResponse
    {
        $this->exigirCurador($r);

        return response()->json($this->comOsTipos($this->pendencias->opcoes(...$this->filtro($r->validate(self::FILTRO)))));
    }

    /** As contagens por tipo com o nome de cada um, do que tem mais casos ao que tem menos. */
    private function comOsTipos(array $o): array
    {
        arsort($o['tipo']);
        $o['tipo'] = array_map(fn ($t, $n) => ['tipo' => (string) $t, 'rotulo' => ErrosDoCadastro::TIPOS[$t] ?? $t, 'n' => $n],
            array_keys($o['tipo']), $o['tipo']);

        return $o;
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
            ? $this->pendencias->consulta(...$this->filtro($d))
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

    /** GET /conferencias/cadastro/pdf?modelo=resumido|resposta&… — os casos do filtro (ErrosDoCadastroPdf). */
    public function pdf(Request $r, ErrosDoCadastroPdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        $this->exigirCurador($r);
        $d = $r->validate(self::FILTRO + [
            'modelo' => ['required', 'in:' . implode(',', ErrosDoCadastroPdf::MODELOS)],
            'ate'    => ['nullable', 'integer'],
        ]);
        [$codigo, $cartao, $busca, $mais] = $this->filtro($d);
        $casos = $this->pendencias->consulta($codigo, $cartao, $busca, $mais)
            ->when($d['ate'] ?? null, fn ($q, $ate) => $q->where('id', '<=', $ate))
            ->get(['id', 'inscricao', 'nome_bairro', 'tipo', 'origem', 'motivo', 'conferir', 'dados']);

        $dia = fn (string $v) => implode('/', array_reverse(explode('-', $v)));
        $n = $casos->count();
        $escolhas = array_filter([
            ['1' => 'prioridade alta', '2' => 'prioridade média', '3' => 'prioridade baixa', 'enviada' => 'já enviados',
                'certa' => 'marcados como "está certo assim"', 'corrigida' => 'corrigidos'][$cartao ?? ''] ?? null,
            $mais['tipo'] ? '"' . (ErrosDoCadastro::TIPOS[$mais['tipo']] ?? $mais['tipo']) . '"' : null,
            $mais['de'] ? 'de ' . $dia($mais['de']) : null,
            $mais['ate'] ? 'até ' . $dia($mais['ate']) : null,
            trim((string) $busca) !== '' ? 'pesquisa "' . trim($busca) . '"' : null,
        ]);
        $bairro = $codigo === null ? null
            : (DB::table('cadastro_bairros')->where('codigo', $codigo)->value('nome_cadastro') ?: $d['bairro']);
        $achado = ['curador' => 'na curadoria do mapa', 'regra' => 'na verificação automática'][$mais['origem'] ?? ''] ?? null;
        $texto = number_format($n, 0, ',', '.') . ($n === 1 ? ' caso' : ' casos')
            . ($achado ? ($n === 1 ? ' encontrado ' : ' encontrados ') . $achado : '') . ($escolhas ? ': ' . implode(', ', $escolhas) : '')
            . ' · ' . ($bairro ?? 'todos os bairros');

        return $pdf->gerar($casos, $d['modelo'], $texto, ($mais['origem'] ?? null) === 'curador',
            'erros-do-cadastro-' . \Illuminate\Support\Str::slug($bairro ?? 'todos-os-bairros') . '-' . now('America/Cuiaba')->format('Y-m-d') . '.pdf');
    }

    public function planilha(Request $r): \Symfony\Component\HttpFoundation\Response
    {
        $this->exigirCurador($r);
        $d = $r->validate(self::FILTRO);
        $prio = [1 => '1 - alta', 2 => '2 - média', 3 => '3 - baixa'];
        $sit = ['aberta' => 'A conferir', 'enviada' => 'Enviado ao tributário', 'certa' => 'Está certo assim', 'corrigida' => 'Corrigido'];
        $casos = $this->pendencias->consulta(...$this->filtro($d))->get();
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
