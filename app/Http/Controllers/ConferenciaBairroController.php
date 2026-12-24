<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\FonteDoCadastro;
use App\Cadastro\PlanilhaDoCadastro;
use App\Services\ConferenciaComCadastro;
use App\Services\PendenciasDoCadastro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Conferência do BAIRRO com o cadastro da prefeitura — a que continua depois
 * da importação. Só curador: é ferramenta de curadoria, e a lista mostra
 * inscrição e situação de imóveis do cadastro.
 *
 *   GET  /api/conferencias            os bairros e a última conferência de cada
 *   GET  /api/conferencias/bairro     a última conferência de um bairro + justificativas
 *   POST /api/conferencias/bairro     confere de novo (cadastro carregado ou planilha)
 *   POST /api/conferencias/justificar justifica (ou desfaz a justificativa de) uma pendência
 *   GET  /conferencias/bairro/pdf     a listagem em PDF — todas, ou só as de um tipo
 */
class ConferenciaBairroController extends Controller
{
    private const TIPOS = ['nao_encontrados', 'inativos', 'sem_lote', 'sem_inscricao', 'area_diferente'];

    private function exigirCurador(Request $r): ?JsonResponse
    {
        return $r->user()->podeCurarCadastro()
            ? null
            : response()->json(['message' => 'A conferência com o cadastro é do curador.'], 403);
    }

    /**
     * O resultado guardado, só se for de uma conferência. Em 04/11/2026 o
     * comando do levantamento de 2022 deixou em 36 bairros uma linha com a
     * lista dele e nada mais — sem data nem total —, e a lista de bairros
     * caía inteira ("Server Error", 21/12/2026). Essas contam como não
     * conferidas.
     *
     * @return array<string,mixed>|null
     */
    public static function resultadoGuardado(?object $linha): ?array
    {
        $res = $linha && $linha->conferido_em ? json_decode((string) $linha->resultado, true) : null;

        return is_array($res) && array_key_exists('total_divergencias', $res) ? $res : null;
    }

    public function index(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }

        $b = new BairrosDoDesenho();
        $codigos = $b->codigos();
        $ultimas = DB::table('conferencias_bairro')->get()->keyBy('bairro');
        $justif = DB::table('conferencia_justificativas')->selectRaw('bairro, COUNT(*) n')
            ->groupBy('bairro')->pluck('n', 'bairro');

        $apontadas = array_fill_keys(app(PendenciasDoCadastro::class)->apontadas(), true);

        $bairros = DB::table('lotes')->where('situacao', 'ativo')->whereNotNull('bairro')->where('bairro', '<>', '')
            ->distinct()->orderBy('bairro')->pluck('bairro')
            ->map(function ($nome) use ($b, $codigos, $ultimas, $justif, $apontadas) {
                $res = self::resultadoGuardado($u = $ultimas[$nome] ?? null);

                return [
                    'bairro'       => $nome,
                    'oficial'      => $b->oficial($nome),
                    'ligado'       => isset($codigos[BairrosDoDesenho::chave($nome)]),
                    'conferido_em' => $res ? date('d/m/Y H:i', strtotime($u->conferido_em)) : null,
                    'divergencias' => $res ? max(0, (int) $res['total_divergencias'] - (int) ($justif[$nome] ?? 0)
                        - self::apontadasNoResultado($res, $apontadas)) : null,
                ];
            })->values();

        return response()->json(['bairros' => $bairros]);
    }

    public function mostrar(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        $bairro = (string) $r->query('bairro', '');

        $u = DB::table('conferencias_bairro')->where('bairro', $bairro)->first();
        $res = self::resultadoGuardado($u);

        return response()->json([
            'bairro'         => $bairro,
            'oficial'        => (new BairrosDoDesenho())->oficial($bairro),
            'resultado'      => $res,
            // Algum lote mudou depois da conferência? A tela reconfere sozinha
            // (com a mesma fonte) e a pendência resolvida sai da lista.
            'em_dia'         => $res ? app(ConferenciaComCadastro::class)->bairroEmDia($res, $u->conferido_em) : null,
            'justificativas' => $this->justificativas($bairro),
            'erros_cadastro' => $this->errosDoCadastro($res),
            'erros_motivos'  => (object) app(PendenciasDoCadastro::class)->motivos($res['codigo_bairro'] ?? null),
        ]);
    }

    /** Quantas pendências do resultado já são tratadas como erro do cadastro (fora da fila do mapa). */
    private static function apontadasNoResultado(array $res, array $apontadas): int
    {
        $n = 0;
        foreach ($apontadas ? ['nao_encontrados', 'inativos', 'sem_lote', 'area_diferente'] : [] as $tipo) {
            foreach ($res[$tipo] ?? [] as $l) {
                $n += isset($apontadas[\App\Support\InscricaoImobiliaria::normalizar($l['inscricao'] ?? null) ?? '']) ? 1 : 0;
            }
        }

        return $n;
    }

    /** @return list<string> as inscrições do bairro apontadas como erro do cadastro */
    private function errosDoCadastro(?array $res): array
    {
        return empty($res['codigo_bairro']) ? [] : app(PendenciasDoCadastro::class)->apontadas((string) $res['codigo_bairro']);
    }

    public function conferir(Request $r, ConferenciaComCadastro $conferencia): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        $d = $r->validate([
            'bairro'   => ['required', 'string', 'max:160'],
            'planilha' => ['nullable', 'file', 'max:30720'],
            'fonte'    => ['nullable', 'in:ultima,carregado'],
            // A variação de área aceita (zero = exata), em m² ou em % do cadastro.
            'tolerancia_area'    => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'tolerancia_unidade' => ['nullable', 'in:m2,pct'],
        ]);
        if (isset($d['tolerancia_area'])) {
            $conferencia->comTolerancia((float) $d['tolerancia_area'], $d['tolerancia_unidade'] ?? 'm2');
        }
        if (! DB::table('lotes')->where('bairro', $d['bairro'])->where('situacao', 'ativo')->exists()) {
            return response()->json(['message' => 'Esse bairro não tem lote no mapa.'], 422);
        }
        $ant = self::resultadoGuardado(DB::table('conferencias_bairro')->where('bairro', $d['bairro'])->first());

        try {
            // fonte=ultima, sem arquivo: a planilha NÃO é guardada — revisam-se
            // as divergências guardadas contra os lotes de agora. Se a última
            // foi o cadastro carregado (que está no banco), ele roda de novo.
            if (($d['fonte'] ?? null) === 'ultima' && ! $r->hasFile('planilha') && ($ant['fonte'] ?? null) === 'planilha') {
                $resultado = $conferencia->revisarBairro($d['bairro']);
            } else {
                [$fonte, $descricao] = $conferencia->fonteDoPedido($r);
                $resultado = $conferencia->conferirBairro($d['bairro'], $fonte, $descricao);
            }
        } catch (RuntimeException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json([
            'bairro'         => $d['bairro'],
            'resultado'      => $resultado,
            'justificativas' => $this->justificativas($d['bairro']),
            'erros_cadastro' => $this->errosDoCadastro($resultado),
            'erros_motivos'  => (object) app(PendenciasDoCadastro::class)->motivos($resultado['codigo_bairro'] ?? null),
        ]);
    }

    /**
     * GET /conferencias/bairro/pdf?bairro=…&tipo=… — a listagem que a tela
     * mostra, em PDF: todas as divergências, ou só as do cartão escolhido.
     */
    public function pdf(Request $r, \App\Services\ConferenciaPdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless($r->user()->podeCurarCadastro(), 403, 'A conferência com o cadastro é do curador.');
        $d = $r->validate([
            'bairro' => ['required', 'string', 'max:160'],
            'tipo'   => ['nullable', 'in:' . implode(',', self::TIPOS)],
        ]);
        $guardado = self::resultadoGuardado(DB::table('conferencias_bairro')->where('bairro', $d['bairro'])->first());
        abort_unless($guardado !== null, 404, 'Este bairro ainda não foi conferido com o cadastro.');

        $oficial = (new BairrosDoDesenho())->oficial($d['bairro']) ?: $d['bairro'];

        return $pdf->gerar($guardado, $oficial, $d['tipo'] ?? null,
            $this->justificativas($d['bairro']),
            'conferencia-' . \Illuminate\Support\Str::slug($oficial) . '.pdf');
    }

    public function justificar(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        $d = $r->validate([
            'bairro'  => ['required', 'string', 'max:160'],
            'chave'   => ['required', 'string', 'max:60'],
            'tipo'    => ['required', 'in:' . implode(',', self::TIPOS)],
            'motivo'  => ['nullable', 'string', 'max:500'],
            'remover' => ['nullable', 'boolean'],
        ]);
        $onde = ['bairro' => $d['bairro'], 'chave' => $d['chave'], 'tipo' => $d['tipo']];

        if (! empty($d['remover'])) {
            DB::table('conferencia_justificativas')->where($onde)->delete();

            return response()->json(['message' => 'A pendência voltou para a lista.',
                'justificativas' => $this->justificativas($d['bairro'])]);
        }

        // Diferença de área não se justifica: o que é aceitável se diz na
        // variação da conferência; acima dela, o desenho é corrigido.
        if ($d['tipo'] === 'area_diferente') {
            return response()->json(['message' => 'Diferença de área não se justifica: corrija o desenho do lote, '
                . 'ou confira de novo com a variação de área aceitável.'], 422);
        }
        if (mb_strlen(trim((string) ($d['motivo'] ?? ''))) < 10) {
            return response()->json(['message' => 'Descreva o motivo em ao menos 10 caracteres.'], 422);
        }
        DB::table('conferencia_justificativas')->updateOrInsert($onde, [
            'motivo'     => trim($d['motivo']),
            'user_id'    => $r->user()->id,
            'updated_at' => now(),
            'created_at' => now(),
        ]);

        return response()->json(['message' => 'Pendência justificada: sai da lista, e o motivo fica guardado.',
            'justificativas' => $this->justificativas($d['bairro'])]);
    }

    /** @return array<string, array{motivo:string, por:?string, em:string}> "tipo|chave" => ... */
    private function justificativas(string $bairro): array
    {
        return DB::table('conferencia_justificativas as j')
            ->leftJoin('users as u', 'u.id', '=', 'j.user_id')
            ->where('j.bairro', $bairro)
            ->get(['j.tipo', 'j.chave', 'j.motivo', 'u.name', 'j.updated_at'])
            ->mapWithKeys(fn ($j) => [$j->tipo . '|' . $j->chave => [
                'motivo' => $j->motivo, 'por' => $j->name, 'em' => date('d/m/Y', strtotime($j->updated_at)),
            ]])->all();
    }
}
