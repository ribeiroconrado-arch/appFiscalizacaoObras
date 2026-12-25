<?php

namespace App\Http\Controllers;

use App\Cadastro\FonteDoCadastro;
use App\Cadastro\VinculoDoBairro;
use App\Cadastro\PlanilhaDoCadastro;
use App\Models\ImportacaoLote;
use App\Models\Lote;
use App\Services\PreCuradoriaDeLotes;
use App\Repositories\LoteRepository;
use App\Services\ConferenciaComCadastro;
use App\Services\ImportacaoDeBairro;
use App\Services\PendenciasDoCadastro;
use App\Support\InscricaoImobiliaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Importação de bairro pela tela — ver App\Services\ImportacaoDeBairro.
 *
 * QUEM PODE O QUÊ:
 *   curador do cadastro (interno ou externo)  envia, confere, exclui
 *   administrador                             publica
 *
 * Publicar é do administrador, e não de quem enviou, pela mesma razão de
 * qualquer liberação: quem sobe o bairro não é quem o libera para a cidade.
 */
class ImportacaoController extends Controller
{
    /** Teto do arquivo enviado, em KB. Um bairro grande dá poucos MB de GeoJSON. */
    private const TETO_KB = 30720;

    public function __construct(
        private ImportacaoDeBairro $importacao,
        private LoteRepository $lotes,
    ) {}

    private function exigirCurador(Request $r): ?JsonResponse
    {
        return $r->user()->podeCurarCadastro()
            ? null
            : response()->json(['message' => 'A importação de bairro é do curador do cadastro.'], 403);
    }

    /** Curador, e — se for rascunho — quem o carregou ou o administrador. */
    private function exigirCuradorDe(Request $r, ImportacaoLote $i): ?JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }

        return $i->visivelPara($r->user())
            ? null
            : response()->json(['message' => 'Este rascunho de importação é de outro curador e ainda não foi salvo.'], 404);
    }

    /** GET /api/importacoes */
    public function index(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }

        // Rascunho é de quem o carregou (e do administrador); os demais
        // curadores só o enxergam depois de salvo.
        $u = $r->user();
        // EM DOIS PASSOS: o banco ordena só id e situação, e as linhas vêm
        // depois, pelos ids. Ordenar as linhas inteiras carregava junto os
        // relatórios de conferência (JSON de centenas de KB num bairro grande)
        // e estourou a memória de ordenação do MySQL: a lista dava erro 500
        // (24/10/2026, com o Primavera II). Do relatório do cadastro a lista
        // só usa o total de divergências, que o banco extrai sozinho.
        // SEM LIMITE: com 100, a importação mais antiga sumia da lista sem aviso
        // assim que entrava a 101ª (Buritis I e II, 24/12/2026).
        $ids = ImportacaoLote::query()
            ->when(! $u->isAdmin(), fn ($q) => $q->where(fn ($w) => $w
                ->where('status', '<>', 'rascunho')->orWhere('user_id', $u->id)))
            ->orderByRaw("status = 'rascunho' DESC")->orderByDesc('id')->pluck('id')->all();
        $ordem = array_flip($ids);
        $lista = ImportacaoLote::with('usuario:id,name')
            ->select(['id', 'bairro', 'arquivo_nome', 'total_lotes', 'status', 'user_id',
                'created_at', 'salvo_em', 'publicado_em', 'excluido_em', 'conferido_em'])
            ->selectRaw("conferencia_cadastro IS NOT NULL AS tem_conferencia_cadastro,
                CAST(JSON_EXTRACT(conferencia_cadastro, '$.total_divergencias') AS UNSIGNED) AS divergencias_cadastro")
            ->whereIn('id', $ids)->get()
            ->sortBy(fn (ImportacaoLote $i) => $ordem[$i->id])->values()
            ->map(fn (ImportacaoLote $i) => $this->resumo($i));

        return response()->json([
            'importacoes' => $lista,
            'em_revisao'  => $lista->where('status', 'revisao')->count(),
            'pode_publicar' => $r->user()->isAdmin(),
        ]);
    }

    /** GET /api/importacoes/{importacao} — resumo, vínculos e onde fica no mapa. */
    public function mostrar(Request $r, ImportacaoLote $importacao): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }

        return response()->json($this->resumo($importacao) + [
            // As mudanças da revisão com as geometrias ficam no servidor (a ficha usa etapa.mudancas).
            'conferencia'          => collect($importacao->conferencia ?? [])->except('revisao_operacoes')->all() ?: null,
            'conferencia_cadastro' => $importacao->conferencia_cadastro,
            // Já apontadas ao tributário: a ficha as mostra à parte, fora da conta das pendências.
            'erros_cadastro'       => ! empty($importacao->conferencia_cadastro['codigo_bairro'])
                ? app(PendenciasDoCadastro::class)->apontadas((string) $importacao->conferencia_cadastro['codigo_bairro']) : [],
            'erros_motivos'        => (object) app(PendenciasDoCadastro::class)->motivos($importacao->conferencia_cadastro['codigo_bairro'] ?? null),
            'conferencia_em_dia'   => $importacao->emAndamento()
                ? ! $this->importacao->mudouDepoisDaConferencia($importacao) : null,
            'vinculos'             => $importacao->status === 'excluida' ? [] : $this->importacao->vinculos($importacao),
            'extensao'             => $this->lotes->extensaoDaImportacao($importacao->id),
            'pre_curadoria'        => $this->preCuradoria($importacao),
            // Contorno inválido e número repetido: o que ainda falta acertar
            // no desenho, lido da base agora.
            'pendencias_desenho'   => $importacao->emAndamento()
                ? $this->importacao->pendenciasDoDesenho($importacao) : null,
            'vinculo'             => $importacao->status === 'excluida' ? null
                : app(VinculoDoBairro::class)->situacao($importacao->bairro, $importacao->id),
            'justificativa_publicacao' => $importacao->justificativa_publicacao,
            'motivo_exclusao'      => $importacao->motivo_exclusao,
            'pode_publicar'        => $r->user()->isAdmin(),
        ]);
    }

    /**
     * A recusa que a tela mostra. Erro de BANCO (QueryException também é
     * RuntimeException) não vai para a tela: a mensagem dele traz a consulta
     * SQL inteira, com todas as coordenadas do arquivo. Vai para o log, e a
     * tela recebe uma frase.
     */
    private function recusa(RuntimeException $ex): JsonResponse
    {
        if ($ex instanceof \Illuminate\Database\QueryException) {
            \Illuminate\Support\Facades\Log::error('Importação recusada pelo banco: ' . $ex->getMessage());
            return response()->json(['message' => 'O banco recusou um dos lotes do arquivo (' . ($ex->errorInfo[2] ?? 'erro de banco')
                . '). Nada foi gravado. Confira o arquivo no conversor; se persistir, avise o suporte.'], 422);
        }

        return response()->json(['message' => $ex->getMessage()], 422);
    }

    /** POST /api/importacoes/conferir — lê o arquivo e diz o que ele traz. Nada é gravado. */
    public function conferirArquivo(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        $arquivo = $this->arquivoEnviado($r);
        if ($e = $this->recusarPerimetro($arquivo)) { return $e; }

        try {
            $conf = $this->importacao->conferirArquivo($arquivo->getRealPath(), $arquivo->getClientOriginalName(), $this->etapa($r));
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        unset($conf['hash']);
        if ($conf['etapa']) {
            $conf['etapa'] = array_filter($conf['etapa'], fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
        }

        return response()->json($conf);
    }

    /** A etapa pedida pela tela: "este arquivo é uma etapa de…" (ImportacaoDeBairro::conferirArquivo). */
    private function etapa(Request $r): ?array
    {
        $de = trim((string) $r->input('etapa_de', ''));

        // REVISÃO de parte do bairro: os grupos marcados vêm separados por vírgula.
        $revisao = $r->input('etapa_modo') === 'revisao';

        return $de === '' ? null : [
            'de'       => $de,
            'modo'     => $revisao ? 'revisao' : 'etapa',
            'grupos'   => $revisao && $r->has('revisao_grupos')
                ? array_values(array_filter(explode(',', (string) $r->input('revisao_grupos')))) : null,
            'so_novos' => $r->boolean('so_novos', true),
            'ato_id'   => $r->integer('etapa_ato_id') ?: null,
        ];
    }

    /** GET /api/importacoes/bairros-com-lotes — os bairros que podem receber uma etapa, com os decretos. */
    public function bairrosQueRecebemEtapa(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }

        return response()->json(app(\App\Cadastro\EtapaDoBairro::class)->bairrosQueRecebem());
    }

    /** POST /api/importacoes — carrega os lotes como RASCUNHO. */
    public function gravar(Request $r): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        $arquivo = $this->arquivoEnviado($r);
        if ($e = $this->recusarPerimetro($arquivo)) { return $e; }

        try {
            $imp = $this->importacao->gravar($arquivo->getRealPath(), $arquivo->getClientOriginalName(), $r->user(),
                $r->integer('cadastro_bairro_id') ?: null, $this->etapa($r));
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        $p = $this->importacao->pendenciasDoDesenho($imp);
        $pendencias = array_filter([
            $p['invalidos'] ? count($p['invalidos']) . ' com contorno inválido' : null,
            $p['repetidos'] ? count($p['repetidos']) . ' com número repetido (entraram sem número)' : null,
            $p['etapa'] ? count($p['etapa']) . ' em conflito com o mapa (entraram sem número)' : null,
        ]);
        // A etapa somou na importação que o bairro já tinha aberta.
        if (! $imp->wasRecentlyCreated) {
            $s = collect($imp->conferencia['arquivos_somados'])->last();

            return response()->json([
                'message' => "{$s['lotes']} lotes somados "
                    . ($imp->emRascunho() ? "ao rascunho de {$imp->bairro}" : "à importação nº {$imp->id} de {$imp->bairro}")
                    . ", que agora tem {$imp->total_lotes}. "
                    . ($pendencias ? 'Pendências do desenho: ' . implode(' e ', $pendencias) . ' — veja na ficha. ' : '')
                    . 'Confira com o cadastro antes de ' . ($imp->emRascunho() ? 'salvar.' : 'publicar.'),
                'id'      => $imp->id,
            ]);
        }
        $fora = (int) ($imp->conferencia['etapa']['contagem']['existe'] ?? 0);
        $mudancas = count($imp->conferencia['revisao_operacoes'] ?? []);

        return response()->json([
            'message' => (($imp->conferencia['etapa']['modo'] ?? null) === 'revisao'
                    ? "Revisão de {$imp->bairro} carregada como rascunho: {$mudancas} mudança(s) no mapa, que só valem na publicação, e {$imp->total_lotes} lote(s) novo(s) ou em dúvida. "
                    : ($fora ? "Etapa de {$imp->bairro} carregada como rascunho: {$imp->total_lotes} lotes ({$fora} que já existiam ficaram de fora). "
                    : "{$imp->bairro} carregado como rascunho: {$imp->total_lotes} lotes. "))
                . ($pendencias ? 'Pendências do desenho: ' . implode(' e ', $pendencias) . ' — veja na ficha. '
                    : 'Faça a pré-curadoria e a conferência; ')
                . ($pendencias ? 'A' : 'a') . ' importação só vale depois de salva.',
            'id'      => $imp->id,
        ]);
    }

    /** POST /api/importacoes/{importacao}/bairro — liga o bairro a um bairro do cadastro. */
    public function vincularBairro(Request $r, ImportacaoLote $importacao, VinculoDoBairro $vinculo): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }
        if (! $importacao->emAndamento()) {
            return response()->json(['message' => 'O bairro se vincula enquanto a importação não foi publicada.'], 422);
        }
        $d = $r->validate(['cadastro_bairro_id' => ['required', 'integer', 'exists:cadastro_bairros,id']],
            ['cadastro_bairro_id.required' => 'Escolha o bairro do cadastro.']);

        try {
            $b = $vinculo->vincular($importacao->bairro, (int) $d['cadastro_bairro_id'], $importacao->id);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => "{$importacao->bairro} vinculado a {$b->codigo} · {$b->rotulo()}."
            . ($importacao->conferido_em ? ' Confira com o cadastro de novo: o código do bairro mudou.' : '')]);
    }

    /** POST /api/importacoes/{importacao}/lotes/{lote}/numero — só na pré-curadoria. */
    public function numerarLote(Request $r, ImportacaoLote $importacao, Lote $lote, PreCuradoriaDeLotes $svc): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }
        $d = $r->validate(['numero_lote' => ['required', 'string', 'max:20']],
            ['numero_lote.required' => 'Informe o número do lote.']);

        try {
            $l = $svc->numerar($importacao, $lote, $d['numero_lote']);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        $insc = $l->inscricaoFormatada();

        return response()->json(['message' => 'Quadra ' . ($l->quadra ?? '—') . ": lote agora é o nº {$l->numero_lote}"
            . ($insc ? ", inscrição {$insc}." : '.')]);
    }

    /** POST /api/importacoes/{importacao}/lotes/excluir — só na pré-curadoria. */
    public function excluirLotes(Request $r, ImportacaoLote $importacao, PreCuradoriaDeLotes $svc): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }
        $d = $r->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']]);

        try {
            $n = $svc->excluir($importacao, array_map('intval', $d['ids']));
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => $n === 1 ? '1 lote excluído da importação.' : "{$n} lotes excluídos da importação."]);
    }

    /** POST /api/importacoes/{importacao}/salvar — o rascunho passa a valer. */
    public function salvar(Request $r, ImportacaoLote $importacao): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }

        try {
            $this->importacao->salvar($importacao, $r->user());
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => "Importação nº {$importacao->id} salva com {$importacao->total_lotes} lotes. Ela fica na lista, ainda não publicada."]);
    }

    /** POST /api/importacoes/{importacao}/descartar — o rascunho some, sem registro. */
    public function descartar(Request $r, ImportacaoLote $importacao): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }

        try {
            $n = $this->importacao->descartar($importacao);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => "Rascunho de {$importacao->bairro} descartado: {$n} lotes removidos, sem registro."]);
    }

    /**
     * POST /api/importacoes/{importacao}/conferir-cadastro
     *
     * Sem arquivo, confere com o cadastro carregado; com uma planilha .xlsx,
     * confere com ela — só em memória.
     */
    public function conferirCadastro(Request $r, ImportacaoLote $importacao, ConferenciaComCadastro $conferencia): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }
        if (! $importacao->emAndamento()) {
            return response()->json(['message' => 'Só se confere importação que ainda não foi publicada.'], 422);
        }

        $r->validate(['planilha' => ['nullable', 'file', 'max:' . self::TETO_KB],
                      'fonte'    => ['nullable', 'in:ultima,carregado'],
                      'tolerancia_area'    => ['nullable', 'numeric', 'min:0', 'max:100000'],
                      'tolerancia_unidade' => ['nullable', 'in:m2,pct']]);
        if ($r->filled('tolerancia_area')) {
            $conferencia->comTolerancia((float) $r->input('tolerancia_area'), $r->input('tolerancia_unidade', 'm2'));
        }

        try {
            // fonte=ultima, sem arquivo: a planilha NÃO é guardada — revisam-se
            // as divergências guardadas contra os lotes de agora. Se a última
            // foi o cadastro carregado (que está no banco), ele roda de novo.
            $anterior = $importacao->conferencia_cadastro;
            if ($r->input('fonte') === 'ultima' && ! $r->hasFile('planilha') && ($anterior['fonte'] ?? null) === 'planilha') {
                $resultado = $conferencia->revisarImportacao($importacao);
            } else {
                [$fonte, $descricao] = $conferencia->fonteDoPedido($r);
                $resultado = $conferencia->conferir($importacao, $fonte, $descricao);
            }
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json($resultado);
    }

    /** GET /api/importacoes/{importacao}/divergencias.csv */
    public function divergenciasCsv(Request $r, ImportacaoLote $importacao): StreamedResponse|JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }

        $c = $importacao->conferencia_cadastro;
        if (! $c) {
            return response()->json(['message' => 'Esta importação ainda não foi conferida com o cadastro.'], 422);
        }

        $grupos = [
            'nao_encontrados' => 'No arquivo, não encontrado no cadastro',
            'inativos'        => 'Desenhado no mapa, inativo no cadastro',
            'sem_lote'        => 'No cadastro, sem lote no arquivo',
            'sem_inscricao'   => 'Sem quadra ou número — inscrição não se monta',
            'area_diferente'  => 'Diferenças de área ou de frações ideais',
        ];

        $motivos = app(PendenciasDoCadastro::class)->motivos($c['codigo_bairro'] ?? null);

        return response()->streamDownload(function () use ($c, $grupos, $motivos) {
            $out = fopen('php://output', 'w');
            // BOM: sem ele o Excel abre o CSV em ANSI e estraga os acentos.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Divergência', 'Inscrição', 'Quadra', 'Lote', 'Detalhe', 'Com o tributário'], ';');
            foreach ($grupos as $chave => $rotulo) {
                foreach ($c[$chave] ?? [] as $l) {
                    fputcsv($out, [
                        $rotulo, $l['inscricao'] ?? '', $l['quadra'] ?? '', $l['lote'] ?? '',
                        $chave === 'area_diferente' && empty($l['soma_fracoes'])
                            ? sprintf('%s %s m² · cadastro %s m² · diferença %s m²',
                                !empty($l['fracao']) ? 'fração' : 'desenho',
                                number_format((float) ($l['area_desenho'] ?? 0), 2, ',', '.'),
                                number_format((float) ($l['area_cadastro'] ?? 0), 2, ',', '.'),
                                number_format((float) ($l['diferenca'] ?? 0), 2, ',', '.'))
                                . (isset($l['area_propria']) ? ' · área própria pelo cadastro ' . number_format((float) $l['area_propria'], 2, ',', '.') . ' m²' : '')
                                . (isset($l['fracoes']) ? ' · ' . $l['fracoes'] : '')
                            : ($l['isencao'] ?? $l['endereco'] ?? $l['fracoes'] ?? ''),
                        $motivos[InscricaoImobiliaria::normalizar($l['inscricao'] ?? null) ?? ''] ?? '',
                    ], ';');
                }
            }
            fclose($out);
        }, "divergencias-importacao-{$importacao->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /importacoes/{importacao}/divergencias.pdf?tipo=… — a mesma listagem, em PDF. */
    public function divergenciasPdf(Request $r, ImportacaoLote $importacao, \App\Services\ConferenciaPdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        if ($this->exigirCuradorDe($r, $importacao)) { abort(403, 'Esta importação não é sua.'); }
        $d = $r->validate(['tipo' => ['nullable', 'in:' . implode(',', array_keys(\App\Services\ConferenciaPdf::TIPOS))]]);
        $c = $importacao->conferencia_cadastro;
        abort_unless($c, 404, 'Esta importação ainda não foi conferida com o cadastro.');

        return $pdf->gerar($c, "Importação nº {$importacao->id} · {$importacao->bairro}", $d['tipo'] ?? null, [],
            "divergencias-importacao-{$importacao->id}.pdf");
    }

    /** POST /api/importacoes/{importacao}/publicar — só administrador. */
    public function publicar(Request $r, ImportacaoLote $importacao): JsonResponse
    {
        if (! $r->user()->isAdmin()) {
            return response()->json(['message' => 'Publicar a importação é do administrador.'], 403);
        }
        $d = $r->validate(['justificativa' => ['nullable', 'string', 'max:2000']]);

        try {
            $this->importacao->publicar($importacao, $r->user(), $d['justificativa'] ?? null);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => "Importação nº {$importacao->id} publicada: os lotes já aparecem para todos."]);
    }

    /** POST /api/importacoes/{importacao}/excluir */
    public function excluir(Request $r, ImportacaoLote $importacao): JsonResponse
    {
        if ($e = $this->exigirCurador($r)) { return $e; }
        // Só a importação SALVA e não publicada se exclui — a regra mora no
        // serviço (ImportacaoDeBairro::excluir), que recusa rascunho e publicada.
        $d = $r->validate(['motivo' => ['required', 'string', 'min:10', 'max:500']],
            ['motivo.required' => 'Diga por que a importação está sendo excluída.',
             'motivo.min' => 'Descreva o motivo em ao menos 10 caracteres.']);

        try {
            $n = $this->importacao->excluir($importacao, $r->user(), $d['motivo']);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => "Importação nº {$importacao->id} excluída: {$n} lotes apagados."]);
    }

    /**
     * O arquivo do PERÍMETRO URBANO não é loteamento: sem isto ele entraria
     * como zero lotes. A tela troca de fluxo ao ver `perimetro: true`
     * (perimetro-urbano.js); aqui é a garantia para quem chamar a API direto.
     */
    private function recusarPerimetro($arquivo): ?JsonResponse
    {
        return \App\Services\PerimetrosUrbanos::arquivoEhDePerimetro($arquivo->getRealPath())
            ? response()->json(['message' => 'Este arquivo é do perímetro urbano, não de loteamento.', 'perimetro' => true], 422)
            : null;
    }

    /** @return \Illuminate\Http\UploadedFile */
    private function arquivoEnviado(Request $r)
    {
        $r->validate(['arquivo' => ['required', 'file', 'max:' . self::TETO_KB]], [
            'arquivo.required' => 'Escolha o arquivo .geojson do bairro.',
            'arquivo.max'      => 'O arquivo passa de 30 MB. Envie um bairro por vez.',
        ]);
        $arq = $r->file('arquivo');
        $ext = strtolower($arq->getClientOriginalExtension());
        abort_unless(in_array($ext, ['geojson', 'json'], true), 422,
            'O arquivo precisa ser .geojson — converta o DWG com gis/tools/dxf_para_geojson.py.');

        return $arq;
    }

    /**
     * O que foi ajustado na pré-curadoria — o registro próprio da importação,
     * fora do Histórico do cadastro (ver Lote::tabelaDaAuditoria).
     *
     * @return array{total:int, ultimos:list<array<string,mixed>>}
     */
    private function preCuradoria(ImportacaoLote $i): array
    {
        $q = DB::table('auditoria')->where('importacao_id', $i->id)->where('tabela', 'lotes_em_revisao');
        // DESFAZER: só com a importação em andamento. O motivo de não poder
        // vai para a tela (o botão some e a razão aparece no lugar).
        $andamento = $i->emAndamento();
        $desfazer = app(\App\Services\DesfazerAlteracao::class);

        return [
            'total'   => (clone $q)->count(),
            'ultimos' => $q->orderByDesc('id')->limit(100)->get()->map(function ($a) use ($andamento, $desfazer) {
                $motivo = $andamento ? $desfazer->motivoNaRevisao($a) : 'Importação publicada ou excluída';

                return [
                    'id'        => (int) $a->id,
                    'acao'      => $a->acao,
                    'lote'      => $a->descricao,
                    'usuario'   => $a->usuario_nome,
                    'quando'    => date('d/m/Y H:i', strtotime($a->created_at)),
                    'pode_desfazer' => $motivo === null,
                    'motivo'    => $motivo,
                ];
            })->all(),
        ];
    }

    /**
     * POST /api/importacoes/{importacao}/ajustes/{auditoria}/desfazer — desfaz
     * um ajuste da pré-curadoria, como ATO NOVO (a linha original fica). Ver
     * DesfazerAlteracao::motivoNaRevisao para o que pode e o que não pode.
     */
    public function desfazerAjuste(Request $r, ImportacaoLote $importacao, int $auditoria,
                                   \App\Services\DesfazerAlteracao $svc): JsonResponse
    {
        if ($e = $this->exigirCuradorDe($r, $importacao)) { return $e; }
        if (! $importacao->emAndamento()) {
            return response()->json(['message' => 'A importação já foi publicada ou excluída: os ajustes dela não se desfazem mais por aqui.'], 422);
        }
        $a = DB::table('auditoria')->where('id', $auditoria)->where('importacao_id', $importacao->id)
            ->where('tabela', 'lotes_em_revisao')->first();
        if (! $a) {
            return response()->json(['message' => 'Este ajuste não é desta importação.'], 404);
        }

        try {
            $msg = $svc->executar($a, $r->user()->id, $r->user()->name);
        } catch (RuntimeException $ex) {
            return $this->recusa($ex);
        }

        return response()->json(['message' => $msg]);
    }

    /** @return array<string,mixed> */
    private function resumo(ImportacaoLote $i): array
    {
        // Da lista vem só o total (index); da ficha, o relatório inteiro.
        $c = array_key_exists('tem_conferencia_cadastro', $i->getAttributes())
            ? ($i->tem_conferencia_cadastro ? ['total_divergencias' => $i->divergencias_cadastro] : null)
            : $i->conferencia_cadastro;

        return [
            'id'           => $i->id,
            'bairro'       => $i->bairro,
            'arquivo'      => $i->arquivo_nome,
            'lotes'        => $i->total_lotes,
            'status'       => $i->status,
            'status_rotulo' => ImportacaoLote::SITUACOES[$i->status] ?? $i->status,
            'enviado_por'  => $i->usuario?->name,
            'enviado_em'   => $i->created_at?->format('d/m/Y'),
            'salvo_em'     => $i->salvo_em?->format('d/m/Y'),
            'publicado_em' => $i->publicado_em?->format('d/m/Y'),
            'excluido_em'  => $i->excluido_em?->format('d/m/Y'),
            'divergencias' => $c ? (int) ($c['total_divergencias'] ?? 0) : null,
            'conferido_em' => $i->conferido_em?->format('d/m/Y H:i'),
        ];
    }
}
