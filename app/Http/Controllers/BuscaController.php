<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Models\Documento;
use App\Models\Lote;
use App\Models\Vistoria;
use App\Services\ProcedenciaDoLote;
use App\Support\InscricaoImobiliaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Consulta de imóveis SEM abrir o mapa.
 *
 * Razão de existir: a camada de satélite do mapa é serviço pago por
 * requisição. Quem só precisa conferir a situação de um lote — o que é a
 * maior parte das consultas do balcão — não deveria gerar faturamento de
 * imagem aérea para ler quatro campos de texto.
 *
 * Devolve dados do próprio cadastro, sem tocar em serviço externo.
 */
class BuscaController extends Controller
{
    /**
     * GET /api/imoveis/busca
     *
     * Todos os filtros são opcionais, mas ao menos um é exigido: sem nenhum,
     * a resposta seria a base inteira (23 mil lotes) e o aparelho do fiscal
     * é justamente o alvo.
     */
    public function buscar(Request $request): JsonResponse
    {
        $d = $request->validate($this->regras());
        [$q, $usou] = $this->consulta($d);

        if (! $usou) {
            return response()->json(['message' => 'Informe ao menos um filtro para buscar.'], 422);
        }

        $ordenada = fn () => $this->ordenar($q->clone(), $d);

        // PAGINADA quando a tela pede uma página (Consulta de imóveis,
        // 26/11/2026): POR_PAGINA linhas por vez, com o total de verdade. Sem
        // `pagina` — as buscas por termo da vistoria e do documento —, segue a
        // lista única de até 200, como antes.
        if ($request->filled('pagina')) {
            $total = $q->count();
            $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
            $pagina = min(max(1, (int) $request->input('pagina')), $paginas);
            $lotes = $ordenada()->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)->get();

            return response()->json([
                'imoveis'    => $this->linhas($lotes),
                'total'      => $total,
                'pagina'     => $pagina,
                'paginas'    => $paginas,
                'por_pagina' => self::POR_PAGINA,
                'truncado'   => false,
            ]);
        }

        $limite = 200;
        $lotes = $ordenada()->limit($limite + 1)->get();
        $truncado = $lotes->count() > $limite;
        $lotes = $lotes->take($limite);

        return response()->json([
            'imoveis'  => $this->linhas($lotes),
            'total'    => $truncado ? $q->count() : $lotes->count(),
            'truncado' => $truncado,
        ]);
    }

    /** Linhas por página na Consulta de imóveis. */
    private const POR_PAGINA = 50;

    /** As colunas que se ordenam pelo cabeçalho da tabela — todas (26/11/2026). */
    private const ORDENAVEIS = ['inscricao', 'logradouro', 'numero', 'bairro', 'quadra', 'lote', 'area',
        'situacao', 'documentos', 'vistorias'];

    /**
     * A ordem pedida pelo clique no cabeçalho (26/11/2026), feita NO BANCO:
     * com paginação, ordenar no navegador ordenaria só os 50 da página aberta.
     *
     * Logradouro, número, área e situação são do CADASTRO MUNICIPAL: entram por
     * subconsulta pela inscrição — a do lote (a informada, senão a montada,
     * como em InscricaoImobiliaria::filtrarLotes) contra
     * `cadastro_externo_imoveis.insc_digitos`, coluna indexada na colação de
     * `lotes` (migration 2026_11_26_000100). Subconsulta, e não JOIN: uma
     * inscrição gravada com e sem pontos duplicaria a linha do lote.
     *
     * Imóvel fora do cadastro (sem rua, sem número) vai sempre para o FIM, nos
     * dois sentidos: o vazio não é o "menor" nem o "maior" endereço.
     *
     * Empate (mesma quadra, mesmo bairro) cai sempre na ordem natural —
     * bairro, quadra, lote —, e a lista não embaralha de uma página a outra.
     */
    private function ordenar($q, array $d)
    {
        $s = ($d['sentido'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $insc = "COALESCE(NULLIF(REPLACE(REPLACE(lotes.inscricao_imobiliaria, '.', ''), ' ', ''), ''), lotes.inscricao_montada)";
        $cad = fn (string $campo) => "(SELECT ce.{$campo} FROM cadastro_externo_imoveis ce WHERE ce.insc_digitos = {$insc}"
            . ' ORDER BY ce.ausente_desde_carga_id IS NOT NULL, ce.id LIMIT 1)';
        // A rua SEM o tipo: o cadastro grava ora "AV DAS NAÇÕES", ora "NAÇÕES"
        // (TipoDoLogradouro) — com o tipo, toda avenida cairia junto no "A".
        $rua = "REGEXP_REPLACE({$cad('logradouro')}, '^(RUA|R[.]|AVENIDA|AV[.]?|TRAVESSA|TRAV[.]?|TV[.]?|ALAMEDA|AL[.]|ESTRADA|EST[.]|RODOVIA|ROD[.]|PRACA|PRAÇA|PÇA[.]?) +', '')";
        // A mesma situação da etiqueta (seloSituacaoBusca): Ativo, Inativo, Sem info.
        $situacao = "CASE WHEN lotes.situacao = 'inativo' THEN 1 WHEN {$cad('isencao')} IS NULL OR TRIM({$cad('isencao')}) = '' THEN 2"
            . " WHEN LOWER(TRIM({$cad('isencao')})) = 'inativo' THEN 1 ELSE 0 END";

        match ($d['ordem'] ?? null) {
            'logradouro' => $q->orderByRaw("{$rua} IS NULL, {$rua} {$s}"),
            'numero'     => $q->orderByRaw("{$cad('numero_predial')} IS NULL, CAST({$cad('numero_predial')} AS UNSIGNED) {$s}, {$rua} ASC"),
            // A área que a tabela mostra: a do cadastro, senão a do desenho.
            'area'       => $q->orderByRaw("COALESCE({$cad('area_terreno_m2')}, lotes.area_gis_m2) IS NULL, COALESCE({$cad('area_terreno_m2')}, lotes.area_gis_m2) {$s}"),
            'situacao'   => $q->orderByRaw("{$situacao} {$s}"),
            'inscricao'  => $q->orderByRaw("inscricao_montada IS NULL, inscricao_montada {$s}"),
            'bairro'     => $q->orderBy('bairro', $s),
            'quadra'     => $q->orderByRaw("CAST(quadra AS UNSIGNED) {$s}, quadra {$s}"),
            'lote'       => $q->orderByRaw("CAST(numero_lote AS UNSIGNED) {$s}, numero_lote {$s}"),
            'documentos' => $q->orderByRaw("(SELECT COUNT(*) FROM documentos dd WHERE dd.lote_id = lotes.id) {$s}"),
            'vistorias'  => $q->orderByRaw("(SELECT COUNT(*) FROM vistorias vv WHERE vv.lote_id = lotes.id) {$s}"),
            default      => null,
        };

        return $q->orderBy('bairro')->orderByRaw(\App\Support\NumeroDoLote::ORDEM)->orderBy('lotes.id');
    }

    /**
     * GET /imoveis/busca.pdf — a mesma consulta, em A4 (26/11/2026).
     *
     * Os mesmos filtros da tela — TODAS as páginas, e não só a aberta —, até
     * PDF_LIMITE linhas. Passando disso, o PDF diz que foi cortado: listagem
     * que some com o resto em silêncio parece completa.
     */
    public function pdf(Request $request, \App\Services\CabecalhoOficial $cabecalho): \Symfony\Component\HttpFoundation\Response
    {
        // O dompdf gasta ~0,4 MB por linha de tabela (medido: 200 linhas =
        // 100 MB; 500 = 216 MB). O teto do PHP é 128 MB; aqui sobe só para
        // esta geração, e o PDF_LIMITE segura o resto.
        ini_set('memory_limit', '256M');
        $d = $request->validate($this->regras());
        [$q, $usou] = $this->consulta($d);
        abort_unless($usou, 422, 'Informe ao menos um filtro para buscar.');

        // Na MESMA ordem da tela: quem ordenou por quadra quer o papel assim.
        $lotes = $this->ordenar($q->clone(), $d)->limit(self::PDF_LIMITE + 1)->get();
        $truncado = $lotes->count() > self::PDF_LIMITE;
        $lotes = $lotes->take(self::PDF_LIMITE);

        $agora = now();
        $por = auth()->user()?->name;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('impressao.busca', [
            'navegador' => false,
            'orgao'     => $cabecalho->orgao(),
            'brasao'    => $cabecalho->brasao(true),
            'linhas'    => $this->linhas($lotes),
            'filtros'   => $this->filtrosEmTexto($d),
            'total'     => $truncado ? $q->count() : $lotes->count(),
            'truncado'  => $truncado,
            'emitido'   => $agora->format('d/m/Y \à\s H:i'),
            'por'       => $por,
        ])->setPaper('a4', 'landscape');

        // RODAPÉ EM TODA FOLHA (26/11/2026, pedido dele): quem gerou, quando, e
        // "Página N de M" — folha solta de uma listagem longa precisa dizer de
        // onde é. O total de páginas só existe depois de desenhar, por isso o
        // texto entra no canvas, e não no Blade (como em PaginacaoDocumentoA4).
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $fonte = $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica');
        $y = $canvas->get_height() - 20;
        $cinza = [0.33, 0.33, 0.33];
        $quem = 'Gerado' . ($por ? ' por ' . $por : '') . ' em ' . $agora->format('d/m/Y') . ' às ' . $agora->format('H:i');
        $canvas->page_text(28.35, $y, $quem, $fonte, 7, $cinza);
        $canvas->page_text($canvas->get_width() - 100, $y, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fonte, 7, $cinza);

        return $pdf->stream('consulta-de-imoveis.pdf');
    }

    /**
     * Teto de linhas do PDF (~10 folhas de A4 deitado). A máquina tem 1 GB e
     * seis processos PHP: mais que isto, um PDF só pesaria sobre todos os
     * outros usuários.
     */
    private const PDF_LIMITE = 400;

    /** O que foi pedido, em português, para o alto do PDF. @return list<string> */
    private function filtrosEmTexto(array $d): array
    {
        $rotulos = [
            'inscricao' => 'Inscrição', 'inscricao_de' => 'BCI de', 'inscricao_ate' => 'BCI até',
            'logradouro' => 'Logradouro', 'numero' => 'Número', 'quadra' => 'Quadra', 'lote' => 'Lote',
            'bairro' => 'Bairro', 'termo' => 'Texto',
        ];
        $f = [];
        foreach ($rotulos as $campo => $rot) {
            if (($d[$campo] ?? '') !== '' && $d[$campo] !== null) { $f[] = "{$rot}: {$d[$campo]}"; }
        }
        if (! empty($d['vistoria'])) { $f[] = 'Última vistoria: ' . (Vistoria::SITUACOES[$d['vistoria']] ?? $d['vistoria']); }
        if (! empty($d['embargo'])) { $f[] = 'Com embargo ativo'; }
        if (! empty($d['doc_pendente'])) { $f[] = 'Com documento pendente'; }
        if (! empty($d['obra_sem_vistoria'])) { $f[] = 'Projeto aprovado sem vistoria'; }
        if (! empty($d['incluir_inativos'])) { $f[] = 'Incluindo imóveis inativos'; }

        return $f;
    }

    /**
     * As linhas da tabela (e do PDF): o lote, o endereço e a situação no
     * cadastro, e as contagens de documento e vistoria.
     *
     * @param  \Illuminate\Support\Collection<int,Lote>  $lotes
     * @return list<array<string,mixed>>
     */
    private function linhas($lotes): array
    {
        // Contagens numa consulta só: um COUNT por linha faria 200 idas ao
        // banco para montar uma tabela de leitura.
        $ids  = $lotes->pluck('id');
        $docs = Documento::whereIn('lote_id', $ids)->selectRaw('lote_id, COUNT(*) c')
                    ->groupBy('lote_id')->pluck('c', 'lote_id');
        $vist = Vistoria::whereIn('lote_id', $ids)->selectRaw('lote_id, COUNT(*) c')
                    ->groupBy('lote_id')->pluck('c', 'lote_id');

        $areas = new \App\Cadastro\AreaOficial();
        $inscricoes = $lotes->mapWithKeys(fn (Lote $l) => [$l->id => $this->inscricaoDe($l)]);
        $cadastro = $this->cadastroDasInscricoes($inscricoes->filter()->all());

        return $lotes->map(function (Lote $l) use ($docs, $vist, $areas, $inscricoes, $cadastro) {
            $c = $cadastro[InscricaoImobiliaria::normalizar($inscricoes[$l->id]) ?? ''] ?? null;
            $ativoNoCadastro = $c ? \App\Cadastro\RetratoBci::isencaoAtiva($c->isencao) : null;

            return [
                'id'         => $l->id,
                // NOME OFICIAL: fora do mapa é ele que identifica o bairro.
                'bairro'     => $this->bairroOficial($l->bairro),
                'quadra'     => $l->quadra,
                'lote'       => $l->numero_lote,
                'inscricao'  => $inscricoes[$l->id],
                // Endereço DO CADASTRO, pela inscrição (o desenho não tem rua),
                // com o tipo (R., AV.) completado só na leitura.
                'logradouro' => $c ? \App\Cadastro\TipoDoLogradouro::completar($c->logradouro, $c->nome_bairro, $c->codigo_bairro) : null,
                'numero'     => $c ? ($c->numero_predial !== null ? ltrim((string) $c->numero_predial, '0') ?: null : null) : null,
                'area'       => $areas->doLote($l),   // a do cadastro, quando há
                'documentos' => (int) ($docs[$l->id] ?? 0),
                'vistorias'  => (int) ($vist[$l->id] ?? 0),
                // A situação viaja SEMPRE, mesmo sem o filtro: sem ela, a linha
                // de um inativo seria idêntica à de um imóvel vivo, e alguém
                // acabaria lavrando peça contra um lote que não existe mais.
                'situacao'   => $l->situacao,
                'inativado_em' => $l->inativado_em?->format('d/m/Y'),
                // A situação NO CADASTRO (true ativo, false inativo, null sem
                // info.) — a mesma regra do balão e da ficha (RetratoBci).
                'ativo_no_cadastro' => $ativoNoCadastro,
            ];
        })->values()->all();
    }

    /**
     * A linha do cadastro de cada inscrição, numa consulta só. O cadastro grava
     * a inscrição com ou sem pontos; procura pelas duas grafias.
     *
     * @param  array<int,string>  $inscricoes
     * @return array<string,object>  15 dígitos => linha (a primeira presente)
     */
    private function cadastroDasInscricoes(array $inscricoes): array
    {
        $grafias = [];
        foreach ($inscricoes as $i) {
            if ($n = InscricaoImobiliaria::normalizar($i)) {
                $grafias[] = $n;
                $grafias[] = InscricaoImobiliaria::formatar($n);
            }
        }
        if (! $grafias) {
            return [];
        }
        $porInscricao = [];
        foreach (array_chunk(array_values(array_unique($grafias)), 1000) as $parte) {
            $linhas = DB::table('cadastro_externo_imoveis')->whereIn('inscricao', $parte)
                ->orderByRaw('ausente_desde_carga_id IS NOT NULL')->orderBy('id')
                ->get(['inscricao', 'logradouro', 'numero_predial', 'nome_bairro', 'codigo_bairro', 'isencao']);
            foreach ($linhas as $l) {
                $porInscricao[InscricaoImobiliaria::normalizar($l->inscricao)] ??= $l;
            }
        }

        return $porInscricao;
    }

    /**
     * A consulta montada a partir dos filtros. @return array{0:\Illuminate\Database\Eloquent\Builder, 1:bool}
     */
    private function consulta(array $d): array
    {
        // Lote inativo (unificado ou desmembrado) nao e mais um imovel que
        // existe: fica na base para o historico, mas nao se busca nem se marca
        // no mapa. A ficha dele continua abrindo — ver ficha().
        //
        // O FILTRO É O CAMINHO DE VOLTA. Desligado por padrão, porque a
        // consulta de balcão pergunta pelo imóvel que existe hoje; ligado,
        // acha o lote que foi unificado ou desmembrado e leva à história dele.
        // Sem ele, um imóvel com processo em curso desaparecia do sistema no
        // instante em que o ato cadastral era executado.
        $q = empty($d['incluir_inativos']) ? Lote::query()->publicados() : Lote::query()->where('lotes.em_revisao', false);

        return [$q, $this->aplicarFiltros($q, $d)];
    }

    /** @return array<string,array<int,mixed>> */
    private function regras(): array
    {
        return [
            'bairro'        => ['nullable', 'string', 'max:120'],
            'quadra'        => ['nullable', 'string', 'max:20'],
            'lote'          => ['nullable', 'string', 'max:20'],
            'logradouro'    => ['nullable', 'string', 'max:180'],
            'numero'        => ['nullable', 'string', 'max:20'],
            'inscricao'     => ['nullable', 'string', 'max:40'],
            'inscricao_de'  => ['nullable', 'string', 'max:40'],
            'inscricao_ate' => ['nullable', 'string', 'max:40'],
            // Filtros avançados
            'vistoria'      => ['nullable', Rule::in(array_keys(Vistoria::SITUACOES))],
            'embargo'       => ['nullable', 'boolean'],
            'doc_pendente'  => ['nullable', 'boolean'],
            'obra_sem_vistoria' => ['nullable', 'boolean'],
            // Campo único da busca do mapa
            'termo'         => ['nullable', 'string', 'max:120'],
            'incluir_inativos' => ['nullable', 'boolean'],
            'pagina'        => ['nullable', 'integer', 'min:1'],
            'ordem'         => ['nullable', Rule::in(self::ORDENAVEIS)],
            'sentido'       => ['nullable', 'in:asc,desc'],
        ];
    }

    /**
     * A tradução nome-do-desenho → código-do-cadastro, lida uma vez só.
     *
     * Instância própria por requisição: derivar a inscrição lote a lote faria
     * uma consulta por linha, e uma busca devolve até 200 delas.
     */
    private ?BairrosDoDesenho $bairros = null;

    private function inscricaoDe(object $l): ?string
    {
        return ($this->bairros ??= new BairrosDoDesenho())->inscricaoDe($l);
    }

    /** O nome de registro do bairro — o que vale fora do mapa. */
    private function bairroOficial(?string $doDesenho): ?string
    {
        return ($this->bairros ??= new BairrosDoDesenho())->oficial($doDesenho);
    }

    /**
     * As INSCRIÇÕES (15 dígitos) dos imóveis do cadastro que casam com a rua
     * e/ou o número procurados — a chave com que o lote é achado
     * (InscricaoImobiliaria::filtrarLotes).
     *
     * Só considera bairro AMARRADO: sem a amarração nenhum lote tem inscrição
     * montada com aquele código, e a busca não acharia nada mesmo.
     *
     * @return list<string>
     */
    private function cadastroQueCasa(string $logradouro, string $numero): array
    {
        $porCodigo = [];
        foreach (DB::table('cadastro_bairros')->whereNotNull('nome_gis')->get() as $b) {
            $porCodigo[ltrim((string) $b->codigo, '0')][] = $b->nome_gis;
        }
        if (! $porCodigo) {
            return [];
        }

        $q = DB::table('cadastro_externo_imoveis')
            ->whereIn(DB::raw("TRIM(LEADING '0' FROM codigo_bairro)"), array_keys($porCodigo));

        // A rua casa por PEDAÇO — quem digita "babaçu" não devia precisar
        // saber que o cadastro grava "AV BABAÇU". E sem o tipo: a lista
        // oferece "AV. CUIABÁ" (TipoDoLogradouro), e o cadastro pode ter
        // gravado só "CUIABÁ".
        $semTipo = \App\Cadastro\TipoDoLogradouro::semTipo($logradouro);
        if ($semTipo !== '') { $q->where('logradouro', 'like', '%' . $semTipo . '%'); }
        // O número casa EXATO, sem zero à esquerda: é identificação, não busca.
        if ($numero !== '') {
            $q->whereRaw("TRIM(LEADING '0' FROM numero_predial) = ?", [ltrim($numero, '0')]);
        }

        // Teto de segurança: cada imóvel vira um valor no IN da consulta do lote.
        // Era 600 — e uma avenida longa ou um pedaço comum de nome ("brasil")
        // passa disso no cadastro inteiro, cortando o resultado em silêncio
        // (26/11/2026). O MySQL aceita até 65.535 marcadores.
        return $q->limit(5000)->pluck('inscricao')
            ->map(fn ($i) => InscricaoImobiliaria::normalizar($i))->filter()->values()->all();
    }

    /**
     * A inscrição montada EM SQL, para poder ser comparada num intervalo.
     *
     * Derivar em PHP resolve exibir; não resolve filtrar — o intervalo precisa
     * ser um `WHERE`, e o banco não conhece a fórmula. Aqui ela é escrita uma
     * vez em SQL, com o código do bairro vindo de um CASE sobre os bairros
     * amarrados (são poucos: um por loteamento levantado).
     *
     * O CASE compara `bairro` com o nome do cadastro pela colação da coluna,
     * que ignora caixa — o mesmo que `BairrosDoDesenho::chave` faz em PHP.
     *
     * @return array{0:string, 1:array<int,string>, 2:array<int,string>}
     *         expressão, valores dela e os nomes de bairro que ela cobre
     */
    private function inscricaoEmSql(): array
    {
        $pares = DB::table('cadastro_bairros')
            ->whereNotNull('nome_gis')
            ->pluck('codigo', 'nome_gis');

        $casos = '';
        $bind = [];
        foreach ($pares as $nome => $codigo) {
            $casos .= ' WHEN ? THEN ?';
            $bind[] = $nome;
            $bind[] = str_pad((string) (int) $codigo, 3, '0', STR_PAD_LEFT);
        }

        // Lote sem quadra ou sem lote não TEM inscrição montada (ver
        // InscricaoImobiliaria::montar): o CASE devolve nulo em vez de deixar o
        // LPAD fabricar 000/0000. Onde a montagem não sai — bairro sem
        // amarração — vale a última inscrição gravada (InscricoesGravadas).
        $montada = $casos === '' ? 'NULL'
            : "CASE WHEN quadra <> '' AND numero_lote <> '' THEN CONCAT('01', CASE bairro{$casos} END,"
              . " LPAD(CAST(quadra AS UNSIGNED), 3, '0'),"
              . " LPAD(CAST(numero_lote AS UNSIGNED), 4, '0'),"
              . " LPAD(COALESCE(desmembramento, 0), 3, '0')) END";
        $expr = "COALESCE({$montada}, inscricao_montada)";

        return [$expr, $bind, $pares->keys()->all()];
    }

    /**
     * Completa um extremo do intervalo até os 15 dígitos.
     *
     * "01.090.001" com zeros vira o primeiro imóvel da quadra 1; com noves,
     * o último. É o que faz um prefixo digitado significar "esta quadra
     * inteira" em vez de não achar nada.
     *
     * @param  string  $v  o que o fiscal digitou
     * @param  string  $preenche  '0' para o piso, '9' para o teto
     */
    private static function extremo(string $v, string $preenche): string
    {
        $n = preg_replace('/\D/', '', $v);

        return substr(str_pad($n, 15, $preenche), 0, 15);
    }

    /**
     * Aplica os filtros na consulta, respeitando a PRECEDÊNCIA definida.
     *
     * A precedência não é detalhe de interface, é regra do domínio: a
     * inscrição imobiliária identifica um imóvel específico, então combiná-la
     * com bairro ou quadra só produz contradição ("inscrição X que também
     * esteja no bairro Y") — e a resposta vazia que sai daí parece defeito do
     * sistema, não filtro conflitante.
     *
     *   1. intervalo de inscrição (BCI)  — desconsidera todo o resto
     *   2. inscrição unitária            — desconsidera todo o resto
     *   3. demais filtros                — combinados entre si
     *
     * @param  array<string,mixed>  $d
     * @return bool  false quando nenhum filtro foi informado
     */
    private function aplicarFiltros($q, array $d): bool
    {
        $de  = trim((string) ($d['inscricao_de'] ?? ''));
        $ate = trim((string) ($d['inscricao_ate'] ?? ''));

        // 1. Intervalo de BCI. Comparação como texto: a inscrição é código de
        // LARGURA FIXA (15 dígitos), então a ordem alfabética coincide com a
        // numérica e o intervalo se resolve com >= e <=.
        //
        // O que se compara é a inscrição MONTADA EM SQL a partir das partes do
        // lote — a coluna `inscricao_imobiliaria` está vazia nos 2.239, e este
        // filtro devolvia lista vazia para qualquer intervalo, sempre.
        if ($de !== '' || $ate !== '') {
            [$expr, $bind, $bairros] = $this->inscricaoEmSql();

            // Só entra quem TEM inscrição — montada agora ou gravada antes.
            $q->whereRaw("{$expr} IS NOT NULL", $bind);

            // Extremos incompletos viram o menor e o maior do prefixo: quem
            // digita "01.090.001" quer a quadra 1 inteira, não um erro.
            if ($de !== '')  { $q->whereRaw("{$expr} >= ?", [...$bind, self::extremo($de, '0')]); }
            if ($ate !== '') { $q->whereRaw("{$expr} <= ?", [...$bind, self::extremo($ate, '9')]); }

            return true;
        }

        // 2. Inscrição unitária.
        //
        // A INSCRIÇÃO É DESMONTADA, e não comparada como texto. A coluna
        // `inscricao_imobiliaria` está vazia nos 2.239 lotes — o desenho vem do
        // DWG e não a traz —, então procurar por ela nunca achava nada: a tela
        // de Consulta oferecia como PRIMEIRO campo uma busca que não podia dar
        // certo. Mas a inscrição É bairro + quadra + lote + variação (ver
        // App\Support\InscricaoImobiliaria), e por essas quatro o lote se acha.
        if (! empty($d['inscricao'])) {
            $partes = InscricaoImobiliaria::partes($d['inscricao']);

            if ($partes) {
                // O nome do bairro é resolvido em PHP, e não por subconsulta:
                // `lotes.bairro` e `cadastro_bairros.nome_gis` foram criadas com
                // COLAÇÕES DIFERENTES (utf8mb4_0900_ai_ci e utf8mb4_unicode_ci),
                // e o MySQL recusa comparar as duas — "Illegal mix of
                // collations". Trazer os nomes e comparar com literais evita o
                // encontro. A divergência em si continua lá, esperando a
                // próxima consulta que junte as duas tabelas.
                $nomes = DB::table('cadastro_bairros')
                    ->whereRaw('CAST(codigo AS UNSIGNED) = ?', [$partes['bairro']])
                    ->whereNotNull('nome_gis')
                    ->pluck('nome_gis')
                    ->all();

                $n = InscricaoImobiliaria::normalizar($d['inscricao']);
                $q->where(function ($s) use ($partes, $nomes, $n) {
                    $s->where(function ($p) use ($partes, $nomes) {
                        // 821 é a quadra "821" ou a "82A" (também escrita "82/A", "82-A").
                        $grafias = InscricaoImobiliaria::grafiasDaQuadra($partes['quadra']);
                        $p->whereRaw("REPLACE(REPLACE(REPLACE(TRIM(LEADING '0' FROM quadra), '/', ''), '-', ''), ' ', '') IN ("
                                . implode(',', array_fill(0, count($grafias), '?')) . ')', $grafias)
                            ->whereRaw("TRIM(LEADING '0' FROM numero_lote) = ?", [(string) $partes['lote']])
                            ->where('desmembramento', $partes['variacao'])
                            ->whereIn('bairro', $nomes);
                    })
                    // A gravada acha o lote mesmo se a amarração do bairro cair.
                      ->orWhere('inscricao_montada', $n);
                });
            } else {
                // Inscrição pela metade (o fiscal ainda está digitando): vale a
                // busca na coluna, para as que um dia forem informadas à mão.
                $q->where(fn ($s) => $s->where('inscricao_imobiliaria', 'like', '%' . $d['inscricao'] . '%')
                    ->orWhere('inscricao_montada', 'like', preg_replace('/\D/', '', $d['inscricao']) . '%'));
            }

            return true;
        }

        $usou = false;

        // 3. Campo único da busca do mapa: um texto só, que pode ser bairro,
        // inscrição, chave ou "quadra lote".
        if (! empty($d['termo'])) {
            $t = trim($d['termo']);
            $numeros = [];
            preg_match_all('/\d+/', $t, $m);
            $numeros = $m[0];

            // O campo único aceita os DOIS nomes do bairro: quem digita o
            // oficial ("Buritis Primavera V") e quem digita o do desenho
            // ("Buritis V") procuram o mesmo lugar. A coluna só tem o segundo,
            // então o primeiro é traduzido antes.
            $porOficial = ($this->bairros ??= new BairrosDoDesenho())->desenhosQueCasam($t);

            $q->where(function ($s) use ($t, $numeros, $porOficial) {
                $s->where('bairro', 'like', '%' . $t . '%')
                  ->orWhere('inscricao_imobiliaria', 'like', '%' . $t . '%')
                  // Inscrição digitada com ou sem pontos acha a gravada pelo
                  // começo. Oito dígitos no mínimo: menos que isso é número de
                  // quadra e lote, que casaria com meio cadastro.
                  ->when(strlen(preg_replace('/\D/', '', $t)) >= 8,
                      fn ($w) => $w->orWhere('inscricao_montada', 'like', preg_replace('/\D/', '', $t) . '%'))
                  ->orWhere('chave', 'like', '%' . $t . '%');

                if ($porOficial) { $s->orWhereIn('bairro', $porOficial); }

                // "24 9" e "quadra 24 lote 9" caem aqui: dois números soltos
                // são quadra e lote, na ordem em que se fala.
                if (count($numeros) >= 2) {
                    $s->orWhere(fn ($x) => $x->where('quadra', \App\Support\NumeroDoLote::normalizar((string) $numeros[0]))
                        ->where('numero_lote', \App\Support\NumeroDoLote::normalizar((string) $numeros[1])));
                }
            });
            $usou = true;
        }

        // O QUE CHEGA É O NOME OFICIAL — é ele que a tela oferece. A coluna
        // `lotes.bairro` guarda o do desenho, então o oficial é traduzido de
        // volta antes de bater na consulta.
        if (! empty($d['bairro'])) {
            $q->whereIn('bairro', ($this->bairros ??= new BairrosDoDesenho())
                ->nomesDeDesenhoDe($d['bairro']));
            $usou = true;
        }
        if (! empty($d['quadra'])) { $q->where('quadra', \App\Support\NumeroDoLote::normalizar((string) $d['quadra'])); $usou = true; }
        if (! empty($d['lote']))   { $q->where('numero_lote', \App\Support\NumeroDoLote::normalizar((string) $d['lote'])); $usou = true; }

        // ── LOGRADOURO E NÚMERO ──
        //
        // Vêm do CADASTRO DA PREFEITURA, não do desenho: o DWG não traz nome
        // de rua. O caminho até o lote é o mesmo de
        // `CadastroCarregado::linhasDoLote`: a INSCRIÇÃO (17/11/2026), e é por
        // isso que só acha imóvel de bairro cujo cadastro foi carregado E
        // amarrado.
        if (! empty($d['logradouro']) || ! empty($d['numero'])) {
            InscricaoImobiliaria::filtrarLotes($q, $this->cadastroQueCasa($d['logradouro'] ?? '', $d['numero'] ?? ''));
            $usou = true;
        }

        // Situação da última vistoria — não de qualquer uma. Um imóvel
        // regularizado depois de irregular não deve aparecer como irregular.
        if (! empty($d['vistoria'])) {
            $q->whereIn('id', function ($s) use ($d) {
                $s->from('vistorias as v')->selectRaw('v.lote_id')
                  ->whereRaw('v.id = (SELECT MAX(v2.id) FROM vistorias v2 WHERE v2.lote_id = v.lote_id)')
                  ->where('v.situacao', $d['vistoria']);
            });
            $usou = true;
        }

        // Embargo ativo: auto de embargo lavrado e ainda não anulado.
        if (! empty($d['embargo'])) {
            $q->whereIn('id', function ($s) {
                $s->from('documentos')->select('lote_id')
                  ->where('tipo', 'auto_embargo')
                  ->whereIn('status', ['lavrado', 'em_defesa', 'atendido']);
            });
            $usou = true;
        }

        // Documento pendente: lavrado, com prazo, e o prazo ainda corre ou já
        // venceu sem atendimento.
        if (! empty($d['doc_pendente'])) {
            $q->whereIn('id', function ($s) {
                $s->from('documentos')->select('lote_id')
                  ->where('status', 'lavrado')
                  ->where(fn ($x) => $x->whereNotNull('prazo_ate')->orWhereNotNull('defesa_ate'));
            });
            $usou = true;
        }

        // Obra com alvará mas sem nenhuma vistoria — o caso que a fiscalização
        // precisa achar: projeto aprovado que ninguém foi conferir.
        if (! empty($d['obra_sem_vistoria'])) {
            $q->whereIn('id', function ($s) {
                $s->from('obras')->select('lote_id')
                  ->whereNotNull('alvara')->where('alvara', '<>', '');
            })->whereNotIn('id', function ($s) {
                $s->from('vistorias')->select('lote_id');
            });
            $usou = true;
        }

        return $usou;
    }

    /**
     * GET /api/imoveis/{lote}/geometria — o contorno de UM imóvel.
     *
     * Existe por causa do lote INATIVO: ele não está na camada do mapa (o
     * repositório filtra `situacao = 'ativo'`) e não voltaria a estar sem
     * trazer junto o loteamento antigo inteiro, sobreposto ao atual. Aqui se
     * pede um contorno de cada vez, para desenhar por cima e tracejado.
     *
     * Serve a qualquer lote e não só ao inativo: a regra de quem aparece na
     * camada é do mapa, não desta consulta — e uma exceção escrita aqui seria
     * uma segunda regra para manter em dia.
     */
    public function geometria(Lote $lote): JsonResponse
    {
        $geojson = DB::scalar('SELECT ST_AsGeoJSON(geom) FROM lotes WHERE id = ?', [$lote->id]);

        if (! $geojson) {
            return response()->json(['message' => 'Este imóvel não tem desenho no cadastro.'], 404);
        }

        return response()->json([
            'id'         => $lote->id,
            'situacao'   => $lote->situacao,
            'inativado_em' => $lote->inativado_em?->format('d/m/Y'),
            // A prancheta acha a quadra inteira do lote por aqui (31/10/2026).
            'bairro'      => $lote->bairro,
            // O nome que o cabeçalho da prancheta mostra: o da tabela de bairros
            // (Parâmetros › Bairros), e não o que veio escrito no desenho.
            'bairro_oficial' => $this->bairroOficial($lote->bairro),
            'quadra'      => $lote->quadra,
            'numero_lote' => $lote->numero_lote,
            'caixa_quadra' => $this->caixaDaQuadra($lote),
            'geometry'   => json_decode($geojson),
        ]);
    }

    /**
     * [oeste, sul, leste, norte] de TODOS os lotes ativos da quadra do lote —
     * a área que a prancheta carrega em volta dele (Editar lote). Pelos lotes,
     * e não pelo contorno de quadra gerado: bairro sem contorno gerado (ou com
     * a quadra numerada de outro jeito) deixava a quadra cortada (03/11/2026).
     * A caixa é feita aqui porque ST_Envelope não aceita o SRID 4326.
     */
    private function caixaDaQuadra(Lote $lote): ?array
    {
        if (! $lote->bairro || $lote->quadra === null || $lote->quadra === '') {
            return null;
        }
        $c = [INF, INF, -INF, -INF];
        $aneis = DB::table('lotes')->where('bairro', $lote->bairro)->where('quadra', $lote->quadra)
            ->where('situacao', 'ativo')->selectRaw('ST_AsGeoJSON(geom) g')->pluck('g');
        foreach ($aneis as $g) {
            $geo = json_decode((string) $g, true);
            $pts = ($geo['type'] ?? '') === 'MultiPolygon' ? array_merge(...array_merge(...$geo['coordinates'])) : array_merge(...($geo['coordinates'] ?? [[]]));
            foreach ($pts as $p) {
                $c = [min($c[0], $p[0]), min($c[1], $p[1]), max($c[2], $p[0]), max($c[3], $p[1])];
            }
        }

        return is_finite($c[0]) ? $c : null;
    }

    /**
     * GET /api/imoveis/bairros — para o filtro, sem digitação livre.
     *
     * Sem o Eloquent de propósito: o escopo global `sem_geometria` do model
     * força um SELECT com todas as colunas, e aí o DISTINCT passa a valer
     * para a linha inteira — o resultado vinha com um "Jardim Europa IV" por
     * lote, não um por bairro.
     */
    public function bairros(): JsonResponse
    {
        // A lista sai com o NOME OFICIAL: fora do mapa é ele que identifica o
        // bairro (ver App\Cadastro\BairrosDoDesenho::oficial). O que se oferece
        // continua vindo dos LOTES, e não do cadastro inteiro — oferecer um
        // bairro sem lote levantado é oferecer uma busca que devolve vazio.
        $b = new BairrosDoDesenho();

        $nomes = DB::table('lotes')
            ->where('situacao', 'ativo')->where('em_revisao', false)
            ->whereNotNull('bairro')->where('bairro', '<>', '')
            ->distinct()->pluck('bairro')
            ->map(fn ($n) => $b->oficial($n))
            ->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json(['bairros' => $nomes]);
    }

    /**
     * GET /api/imoveis/logradouros
     *
     * As ruas que a busca PODE encontrar.
     *
     * O logradouro não existe no desenho: o DWG traz o polígono, a quadra e o
     * lote, e nunca o nome da rua. Ele vem do cadastro da prefeitura, e só
     * chega a um lote pelo casamento bairro + quadra + lote — o mesmo de
     * `CadastroCarregado`.
     *
     * Por isso a lista sai FILTRADA pelos bairros amarrados: oferecer a rua de
     * um bairro cujo cadastro ninguém carregou é oferecer uma busca que
     * devolve vazio, e o vazio pareceria defeito do sistema. Quando não houver
     * nenhuma, quem responde é a tela — ver `buscarLogradouro`.
     */
    public function logradouros(): JsonResponse
    {
        $codigos = DB::table('cadastro_bairros')
            ->whereNotNull('nome_gis')
            ->pluck('codigo')
            ->map(fn ($c) => ltrim((string) $c, '0'))
            ->all();

        if (! $codigos) {
            return response()->json(['logradouros' => []]);
        }

        $ruas = DB::table('cadastro_externo_imoveis')
            ->whereIn(DB::raw("TRIM(LEADING '0' FROM codigo_bairro)"), $codigos)
            ->whereNotNull('logradouro')->where('logradouro', '<>', '')
            ->distinct()->pluck('logradouro')
            // Com o tipo; o mesmo nome com e sem ele vira um só.
            ->map(fn ($l) => \App\Cadastro\TipoDoLogradouro::completar($l))
            ->unique()->sort()->values();

        return response()->json(['logradouros' => $ruas]);
    }

    /**
     * GET /api/bairros — os bairros DO MUNICÍPIO, para cadastrar lote.
     *
     * Diferente de `bairros()` acima, que lista só os que já têm lote: aqui o
     * lote ainda vai existir, e ele pode ser o primeiro do bairro dele. Um
     * combobox que só oferecesse bairro já usado obrigaria a digitar o nome à
     * mão justamente no caso novo — que é como o mesmo bairro acabou grafado
     * de três jeitos até hoje.
     *
     * Enquanto `cadastro_bairros` estiver vazia, cai no que os lotes têm: a
     * lista da prefeitura chega por carga, e até lá um combobox vazio travaria
     * o cadastro de lote inteiro.
     *
     * `nome` é o que se mostra e `valor` é o que se grava em `lotes.bairro` —
     * são textos diferentes quando o desenho escreve o bairro de outro jeito,
     * e é o de GIS que os lotes existentes já usam.
     */
    public function bairrosDoMunicipio(): JsonResponse
    {
        $cadastrados = DB::table('cadastro_bairros')
            ->orderByRaw('CAST(codigo AS UNSIGNED)')
            ->get(['codigo', 'nome_cadastro', 'nome_gis']);

        if ($cadastrados->isNotEmpty()) {
            return response()->json([
                'fonte'   => 'cadastro',
                'bairros' => $cadastrados->map(fn ($b) => [
                    'codigo' => $b->codigo,
                    'nome'   => $b->nome_cadastro ?: $b->nome_gis,
                    'valor'  => $b->nome_gis ?: $b->nome_cadastro,
                ])->values(),
            ]);
        }

        return response()->json([
            'fonte'   => 'desenho',
            'bairros' => DB::table('lotes')
                ->whereNotNull('bairro')->where('bairro', '<>', '')
                ->distinct()->orderBy('bairro')->pluck('bairro')
                ->map(fn ($n) => ['codigo' => null, 'nome' => $n, 'valor' => $n])
                ->values(),
        ]);
    }

    /**
     * GET /api/imoveis/{lote} — ficha técnica, para exibir NA TELA.
     *
     * Mesmo conteúdo da ficha do mapa, sem a parte gráfica: quem chega por
     * aqui quer os dados, não a imagem aérea.
     */
    public function ficha(Lote $lote): JsonResponse
    {
        // Lote de importação em revisão ainda não existe para quem não revisa.
        abort_if($lote->em_revisao && ! auth()->user()?->podeCurarCadastro(), 404);

        // Primeiro vértice do anel externo, como em LoteRepository::extensao():
        // ST_Centroid não é implementado para SRS geográfico no MySQL. Para
        // centralizar o mapa num lote de 12 m, o erro é irrelevante.
        // Em SRID 4326 o MySQL guarda lat/long — ST_X devolve a LATITUDE.
        $p = DB::selectOne(
            'SELECT ST_X(ST_PointN(ST_ExteriorRing(geom), 1)) AS lat,
                    ST_Y(ST_PointN(ST_ExteriorRing(geom), 1)) AS lon
               FROM lotes WHERE id = ?',
            [$lote->id]
        );

        $documentos = Documento::where('lote_id', $lote->id)
            // Rascunho não é ato: quem é de fora não fica sabendo dele.
            ->when(! auth()->user()?->podeVerDocumentos(), fn ($q) => $q->whereNotIn('status', ['rascunho', 'gravado']))
            ->with('agente:id,name')
            ->latest('created_at')->limit(20)->get()
            ->map(function (Documento $doc) {
                [$stTxt, $stCls] = $doc->statusBadge();
                return [
                    'id'     => $doc->id,
                    'numero' => $doc->numeroFormatado(),
                    'tipo'   => $doc->rotuloTipo(),
                    'data'   => ($doc->data_lavratura ?? $doc->created_at)?->format('d/m/Y'),
                    'status' => ['texto' => $stTxt, 'classe' => $stCls],
                    'agente' => $doc->agente?->name,
                ];
            });

        $vistorias = Vistoria::where('lote_id', $lote->id)
            ->with('fiscal:id,name')
            ->latest('data_hora')->limit(20)->get()
            ->map(fn (Vistoria $v) => [
                'id'       => $v->id,
                'data'     => $v->data_hora?->format('d/m/Y H:i'),
                'fiscal'   => $v->fiscal?->name,
                'situacao' => $v->situacao,
            ]);

        // Externo: a lista fica — é por ela que se sabe que há processo —,
        // mas sem id para abrir e sem o nome de quem lavrou. Mesma regra da
        // linha do tempo, em VistoriaController::historico.
        if (! auth()->user()?->podeVerDocumentos()) {
            $documentos = $documentos->map(fn ($d) => ['id' => null, 'agente' => null, 'restrito' => true] + $d);
            $vistorias  = $vistorias->map(fn ($v) => ['id' => null, 'fiscal' => null, 'restrito' => true] + $v);
        }

        return response()->json([
            'id'        => $lote->id,
            'bairro'    => $this->bairroOficial($lote->bairro),
            'quadra'    => $lote->quadra,
            'lote'      => $lote->numero_lote,
            'inscricao' => $lote->inscricaoFormatada(),
            // logradouro, numero_predial e endereco_bairro, gravados no lote.
            ...(new \App\Cadastro\EnderecosGravados($this->bairros ??= new BairrosDoDesenho()))->doLote($lote),
            'tag_origem' => Lote::tagOrigem($lote->origem),
            'chave'     => $lote->chave,
            // A área do terreno segue o cadastro oficial, quando o lote está nele.
            'area'      => (new \App\Cadastro\AreaOficial())->doLote($lote),
            'area_oficial' => (new \App\Cadastro\AreaOficial())->doCadastro($lote) !== null,
            'fonte'     => $lote->fonte,
            'situacao'  => $lote->situacao,
            'inativado_em' => $lote->inativado_em?->format('d/m/Y'),
            'lat'       => $p?->lat !== null ? (float) $p->lat : null,
            'lon'       => $p?->lon !== null ? (float) $p->lon : null,
            'documentos' => $documentos,
            'vistorias'  => $vistorias,
            'sucessao'  => $this->sucessao($lote),
        ]);
    }

    /**
     * De onde este imóvel veio e no que ele se transformou.
     *
     * Vai embutido na ficha, e não numa rota própria, por duas razões: é uma
     * requisição a menos no aparelho do fiscal, e o modal já monta tudo de um
     * payload só.
     *
     * A consulta é o mesmo par de tabelas lido nos dois sentidos — quem foi
     * `anterior` num ato em que este lote é `posterior` é origem; quem é
     * `posterior` num ato em que ele é `anterior` é destino.
     *
     * @return array{origens: list<array<string,mixed>>, destinos: list<array<string,mixed>>}
     */
    private function sucessao(Lote $lote): array
    {
        // A consulta mora em ProcedenciaDoLote, que a ficha (aba Dados) também usa.
        return ProcedenciaDoLote::de($lote, fn ($b) => $this->bairroOficial($b));
    }
}
