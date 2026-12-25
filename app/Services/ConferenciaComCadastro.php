<?php

namespace App\Services;

use App\Cadastro\AreaComum;
use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\FonteDoCadastro;
use App\Cadastro\PlanilhaDoCadastro;
use App\Cadastro\SequenciaDoDesmembramento;
use Illuminate\Http\Request;
use App\Models\ImportacaoLote;
use App\Support\GeometriaPlana;
use App\Support\InscricaoImobiliaria;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Confere um bairro importado com o cadastro imobiliário da prefeitura, NOS
 * DOIS SENTIDOS, e devolve só o que não bate.
 *
 *   arquivo → cadastro   lote do arquivo cuja inscrição o cadastro não tem,
 *                        ou tem como inativa;
 *   cadastro → arquivo   imóvel ativo do cadastro, naquele bairro, sem lote
 *                        desenhado;
 *   sem inscrição        lote sem quadra ou número — a inscrição não se monta;
 *   área diferente       a área ou a fração da inscrição diverge do cadastro,
 *                        ou as frações não fecham com o terreno.
 *
 * ── A área: exata por padrão, com variação aceitável à escolha ──
 *
 * A metragem do desenho é comparada com a do cadastro, ao centésimo de m². O
 * padrão é NÃO tolerar diferença nenhuma (decisão de 10/10/2026); quem confere
 * pode informar uma variação aceitável, em m² ou em % da área do cadastro —
 * inclusive zero (11/10/2026). A variação usada fica guardada no resultado.
 * Exceção (26/10/2026): até 0,02 m² em lote de medidas quebradas é
 * arredondamento e se resolve sozinho (ver areaDiferente).
 * Condomínio em que a área do cadastro inclui a parte comum (24/12/2026): a
 * comparação é com a área PRÓPRIA do lote (ver App\Cadastro\AreaComum).
 *
 * A diferença NÃO impede a importação nem a publicação: entra na lista de
 * divergências, para ser corrigida ou justificada. E é só AQUI que ela
 * aparece: no resto do sistema a área do terreno de um lote com imóvel no
 * cadastro é sempre a do cadastro (App\Cadastro\AreaOficial).
 *
 * ── A chave é a INSCRIÇÃO, e não quadra + lote ──
 *
 * 01 + bairro + quadra + lote + variação, montada por InscricaoImobiliaria a
 * partir do código amarrado em Parâmetros (BairrosDoDesenho). Quadra e lote
 * sozinhos enganam: na exportação do Buritis há imóveis com a MESMA quadra e o
 * mesmo "Lote" e inscrições diferentes — lote unificado que o cadastro ainda
 * lista pelos números de origem. A inscrição é o que a prefeitura usa para
 * dizer "este imóvel".
 *
 * ── O sentido cadastro → arquivo olha o bairro inteiro ──
 *
 * Um imóvel do cadastro só é "sem lote" se NENHUM lote ativo do bairro tiver a
 * inscrição dele — desta importação ou de antes. Senão, completar um bairro
 * que já tinha parte carregada acusaria como faltante tudo o que já existia.
 */
class ConferenciaComCadastro
{
    public function __construct(private ImportacaoDeBairro $importacao) {}

    /**
     * A variação de área que esta conferência aceita. Nula = não foi pedida:
     * a conferência nova usa zero, e a revisão sem planilha, a da última.
     *
     * @var array{valor:float, unidade:'m2'|'pct'}|null
     */
    private ?array $tolerancia = null;

    /**
     * Condomínio: que parte da área do cadastro é a própria do lote. Nula = a
     * área do cadastro é a do lote, como em todo loteamento comum.
     */
    private ?float $proporcao = null;

    /** Diferença de área que, em lote de medidas quebradas, é arredondamento. */
    private const ARREDONDAMENTO_M2 = 0.02;

    /** Quanto um lado pode fugir do metro inteiro e ainda ser "inteiro" (imprecisão do desenho). */
    private const LADO_INTEIRO_TOL_M = 0.005;

    /** Quantas diferenças de arredondamento a conferência em curso resolveu. */
    private int $arredondamentos = 0;

    /**
     * Define a variação aceitável de área para a próxima conferência.
     *
     * @param  float|null  $valor    quanto; null mantém o padrão
     * @param  string|null $unidade  'm2' (metros quadrados) ou 'pct' (% da área do cadastro)
     */
    public function comTolerancia(?float $valor, ?string $unidade): static
    {
        $this->tolerancia = $valor === null ? null
            : ['valor' => max(0.0, round($valor, 2)), 'unidade' => $unidade === 'pct' ? 'pct' : 'm2'];

        return $this;
    }

    /**
     * A fonte que o pedido escolheu, com a descrição para o carimbo: a
     * planilha anexada (lida só em memória — ela NÃO é guardada) ou o cadastro
     * carregado no sistema. "Revisar sem planilha" não passa por aqui: ver
     * revisarImportacao / revisarBairro.
     *
     * @return array{0: FonteDoCadastro, 1: string}
     */
    public function fonteDoPedido(Request $r): array
    {
        if ($r->hasFile('planilha')) {
            $p = $r->file('planilha');
            if (strtolower($p->getClientOriginalExtension()) !== 'xlsx') {
                throw new RuntimeException('A planilha precisa ser .xlsx (Excel 2007 ou mais novo).');
            }

            return [new PlanilhaDoCadastro($p->getRealPath(), $p->getClientOriginalName()),
                'Planilha ' . $p->getClientOriginalName()];
        }

        $quando = DB::table('cadastro_externo_imoveis')->max('importado_em');

        return [app(FonteDoCadastro::class),
            'Cadastro carregado' . ($quando ? ' · exportação de ' . date('d/m/Y', strtotime($quando)) : '')];
    }

    /**
     * REVISAR AS DIVERGÊNCIAS, sem a planilha — o "Conferir de novo" sem anexo
     * e a reconferência automática depois de cada correção no mapa.
     *
     * A planilha não é guardada (decisão do usuário): o que fica são só as
     * divergências da última conferência. Revisar é olhar cada uma contra os
     * lotes COMO ESTÃO AGORA:
     *
     *   cadastro sem lote   resolvida se algum lote ativo do bairro passou a
     *                       ter aquela inscrição;
     *   não encontrado /    resolvida se o lote saiu (excluído, inativado), ou
     *   inativo             se a inscrição dele passou a ser uma das "sem lote"
     *                       — as duas pontas se encontraram;
     *   sem inscrição       resolvida se o lote saiu, ou se a inscrição que ele
     *                       passou a ter é uma das "sem lote".
     *
     * O que mudou para uma inscrição que a lista não conhece fica PENDENTE e
     * marcado `alterado`: sem a planilha não há como saber se ela existe no
     * cadastro — isso pede uma conferência com a planilha.
     *
     * @param  array<string,mixed>  $anterior
     * @return array<string,mixed>
     */
    private function revisar(array $anterior, string $bairro, ?int $importacaoId): array
    {
        // A variação aceitável: a pedida agora, ou a da conferência que está sendo revista.
        $this->tolerancia ??= $anterior['tolerancia_area'] ?? null;
        $this->arredondamentos = 0;
        $this->proporcao = isset($anterior['area_comum']['proporcao']) ? (float) $anterior['area_comum']['proporcao'] : null;
        $bairros = new BairrosDoDesenho();
        $nomes = $anterior['nomes_do_desenho'] ?? [$bairro];
        $campos = ['id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'inscricao_imobiliaria', 'inscricao_montada', 'importacao_id', 'area_gis_m2', 'terreno_id', 'fracao_ideal_m2', 'area_matricula_m2'];
        $lotes = DB::table('lotes')->where('situacao', 'ativo')->whereIn('bairro', $nomes)->get($campos);
        $terrenos = self::somasDasUnidades($lotes);

        // Os desmembrados que a última conferência deixou sem inscrição: a
        // montada deles (.000) não é inscrição de verdade.
        $semNumeroAntes = [];
        foreach ($anterior['sem_inscricao'] ?? [] as $i) {
            if ($i['desmembrado'] ?? false) { $semNumeroAntes[(int) $i['lote_id']] = true; }
        }
        $porId = [];          // lote ativo => [inscrição atual (ou null), linha]
        $comInscricao = [];   // inscrição => lote, bairro inteiro
        $conferidos = 0;
        foreach ($lotes as $l) {
            $insc = InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l));
            $porId[(int) $l->id] = [$insc, $l];
            if ($insc !== null && ! isset($semNumeroAntes[(int) $l->id])) { $comInscricao[$insc] = $l; }
            $conferidos += ($importacaoId === null || (int) $l->importacao_id === $importacaoId) ? 1 : 0;
        }

        $semLote = [];       // inscrição => item, os que continuam sem lote
        foreach ($anterior['sem_lote'] ?? [] as $item) {
            $semLote[InscricaoImobiliaria::normalizar($item['inscricao'])] = $item;
        }
        $resolvidas = 0;
        $casaramAgora = 0;

        // ÁREA DIFERENTE: a área do cadastro ficou guardada na divergência, então
        // dá para rever sem a planilha — o lote saiu, ou o desenho foi corrigido
        // e agora bate, e a pendência some; senão continua, com a área de agora.
        $areaDiferente = [];
        foreach ($anterior['area_diferente'] ?? [] as $item) {
            $atual = $porId[(int) ($item['lote_id'] ?? 0)] ?? null;
            if (! $atual) { $resolvidas++; continue; }
            $d = $this->areaDiferente($atual[1], $atual[0], $item['area_cadastro'] ?? null, $terrenos, ! empty($item['area_inteira']));
            if ($d === null) { $resolvidas++; } else { $areaDiferente[] = $d; }
        }

        // Lote da lista: saiu? continua igual? casou com um "sem lote"?
        $revisaLote = function (array $item, string $tipo) use (&$porId, &$semLote, &$resolvidas, &$casaramAgora, &$areaDiferente, $terrenos): ?array {
            $atual = $porId[(int) ($item['lote_id'] ?? 0)] ?? null;
            if (! $atual) { $resolvidas++; return null; }                  // excluído ou inativado
            [$insc, $l] = $atual;
            $antes = InscricaoImobiliaria::normalizar($item['inscricao'] ?? null);
            if ($insc !== null && isset($semLote[$insc])) {                 // achou o par no cadastro
                // Casou agora: a área do cadastro veio na pendência "sem lote".
                if ($d = $this->areaDiferente($l, $insc, $semLote[$insc]['area_m2'] ?? null, $terrenos, ! empty($semLote[$insc]['area_inteira']))) { $areaDiferente[] = $d; }
                unset($semLote[$insc]);
                $resolvidas++;
                $casaramAgora++;
                return null;
            }
            if ($insc === $antes) { return $item; }                         // nada mudou
            return ['lote_id' => $l->id, 'inscricao' => InscricaoImobiliaria::formatar($insc),
                'quadra' => $l->quadra, 'lote' => $l->numero_lote, 'alterado' => true]
                + ($tipo === 'inativos' ? ['isencao' => $item['isencao'] ?? null] : []);
        };

        $naoEncontrados = [];
        $inativos = [];
        $semInscricao = [];
        foreach ($anterior['nao_encontrados'] ?? [] as $i) { if ($r = $revisaLote($i, 'nao_encontrados')) { $naoEncontrados[] = $r; } }
        foreach ($anterior['inativos'] ?? [] as $i) {
            // Terreno de fração ideal com a .000 baixada: é a prática do tributário, não pendência.
            if (isset($terrenos[(int) ($i['lote_id'] ?? 0)])) { $resolvidas++; continue; }
            if ($r = $revisaLote($i, 'inativos')) { $inativos[] = $r; }
        }
        foreach ($anterior['sem_inscricao'] ?? [] as $i) {
            // Desmembrado que sobrou sem inscrição ativa no cadastro: só a
            // conferência com o cadastro diz se isso mudou — enquanto o lote
            // continua igual, a pendência continua.
            $atual = $porId[(int) ($i['lote_id'] ?? 0)] ?? null;
            if (($i['desmembrado'] ?? false) && $atual && (int) $atual[1]->desmembramento === (int) ($i['desmembramento'] ?? -1)) {
                $semInscricao[] = $i;
                continue;
            }
            $r = $revisaLote($i, 'sem_inscricao');
            if (! $r) { continue; }
            // Ganhou inscrição que a lista não conhece: deixa de ser "sem
            // inscrição" e passa a "não confirmado no cadastro".
            if (($r['alterado'] ?? false) && $r['inscricao'] !== null) { $naoEncontrados[] = $r; } else { $semInscricao[] = $r; }
        }

        // "Cadastro sem lote" que ganhou lote por outro caminho (desenhado).
        foreach ($semLote as $insc => $item) {
            if (isset($comInscricao[$insc])) {
                if ($d = $this->areaDiferente($comInscricao[$insc], $insc, $item['area_m2'] ?? null, $terrenos, ! empty($item['area_inteira']))) { $areaDiferente[] = $d; }
                unset($semLote[$insc]); $resolvidas++; $casaramAgora++;
            }
        }
        $semLote = array_values($semLote);

        // COBERTURA: some da lista a inscrição que ganhou lote no mapa.
        // Lote inativo do mapa também conta (ver calcular).
        $cobertura = $anterior['cobertura'] ?? null;
        if ($cobertura) {
            $inativosNoMapa = $this->inscricoesInativas($nomes, $bairros, $campos);
            $cobertura['faltam'] = array_values(array_filter($cobertura['faltam'] ?? [], function ($f) use ($comInscricao, $inativosNoMapa) {
                $insc = InscricaoImobiliaria::normalizar($f['inscricao'] ?? null) ?? '';

                return ! isset($comInscricao[$insc]) && ! isset($inativosNoMapa[$insc]);
            }));
            $cobertura['no_mapa'] = (int) $cobertura['esperadas'] - count($cobertura['faltam']);
        }

        return [
            'cobertura'         => $cobertura,
            'nao_encontrados'   => $this->comFracoes($naoEncontrados),
            'inativos'          => $inativos,
            'sem_lote'          => $semLote,
            'sem_inscricao'     => $semInscricao,
            'area_diferente'    => $areaDiferente,
            'tolerancia_area'   => $this->tolerancia ?? ['valor' => 0.0, 'unidade' => 'm2'],
            'area_arredondamento' => (int) ($anterior['area_arredondamento'] ?? 0) + $this->arredondamentos,
            'casaram'           => (int) ($anterior['casaram'] ?? 0) + $casaramAgora,
            'lotes_conferidos'  => $conferidos,
            'total_divergencias' => count($naoEncontrados) + count($inativos) + count($semLote) + count($semInscricao) + count($areaDiferente),
            'revisao'           => ['resolvidas' => $resolvidas, 'em' => now()->format('d/m/Y H:i'),
                                    'por' => auth()->user()?->name],
        ] + $anterior;
    }

    /** Revisa a conferência da IMPORTAÇÃO sem planilha (ver revisar). */
    public function revisarImportacao(ImportacaoLote $imp): array
    {
        $anterior = $imp->conferencia_cadastro
            ?? throw new RuntimeException('A importação ainda não foi conferida. Confira com a planilha ou com o cadastro carregado.');
        $resultado = $this->revisar($anterior, $imp->bairro, $imp->id);
        $imp->update(['conferencia_cadastro' => $resultado, 'conferido_em' => now()]);

        return $resultado;
    }

    /** Revisa a conferência do BAIRRO sem planilha (ver revisar). */
    public function revisarBairro(string $bairro): array
    {
        $guardado = \App\Http\Controllers\ConferenciaBairroController::resultadoGuardado(DB::table('conferencias_bairro')->where('bairro', $bairro)->first())
            ?? throw new RuntimeException('Este bairro ainda não foi conferido. Confira com a planilha ou com o cadastro carregado.');
        $resultado = $this->revisar($guardado, $bairro, null);
        DB::table('conferencias_bairro')->where('bairro', $bairro)->update([
            'resultado'    => json_encode($resultado, JSON_UNESCAPED_UNICODE),
            'conferido_em' => now(),
            'updated_at'   => now(),
        ]);
        PendenciasDoCadastro::atualizarSemFalhar((string) ($resultado['codigo_bairro'] ?? ''));

        return $resultado;
    }

    /**
     * A conferência do bairro ainda vale? Falso quando algum lote do bairro
     * mudou depois dela, ou o número de lotes ativos não é mais o conferido.
     *
     * @param  array<string,mixed>  $resultado
     */
    public function bairroEmDia(array $resultado, string $conferidoEm): bool
    {
        $nomes = $resultado['nomes_do_desenho'] ?? [$resultado['bairro'] ?? ''];
        $ultima = DB::table('lotes')->whereIn('bairro', $nomes)->max('updated_at');
        $ativos = DB::table('lotes')->whereIn('bairro', $nomes)->where('situacao', 'ativo')->count();

        return ! ($ultima && strtotime($ultima) > strtotime($conferidoEm))
            && $ativos === (int) ($resultado['lotes_conferidos'] ?? -1);
    }

    /**
     * Confere a IMPORTAÇÃO: "arquivo" são só os lotes dela.
     *
     * @return array<string,mixed> o resultado, também gravado na importação
     */
    public function conferir(ImportacaoLote $imp, FonteDoCadastro $fonte, string $descricaoFonte): array
    {
        $resultado = $this->calcular($imp->bairro, $fonte, $descricaoFonte, $imp->id,
            'Vincule-o em "Bairro no cadastro", na ficha da importação, e confira de novo.');

        $imp->update(['conferencia_cadastro' => $resultado, 'conferido_em' => now()]);
        // Conferência de rascunho fica só na própria importação: a trilha
        // começa quando ela é salva.
        if (! $imp->emRascunho()) {
            $this->importacao->auditar('conferiu com cadastro', $imp, null, [
                'fonte' => $descricaoFonte, 'divergencias' => $resultado['total_divergencias'],
                'casaram' => $resultado['casaram'],
            ] + ($resultado['numerados'] ? ['desmembrados_renumerados' => count($resultado['numerados'])] : []));
        }

        return $resultado;
    }

    /**
     * Confere o BAIRRO inteiro — publicado ou não, importado pela tela ou pelo
     * comando. É a conferência que fica: o que não dá para resolver agora
     * continua na lista de pendências do bairro, no mapa, até ser corrigido
     * ou justificado (ver ConferenciaBairroController).
     *
     * @return array<string,mixed> o resultado, gravado em conferencias_bairro
     */
    /**
     * ALERTAS DO MAPA — o lote publicado que a última conferência do bairro
     * apontou como desatualizado: inativo no cadastro, fora do cadastro, com
     * área diferente ou sem inscrição. Lido de `conferencias_bairro` (gravada
     * a cada conferência e na publicação), com as justificativas aceitas.
     *
     * @return array<int, array{tipo:string, justificado:bool, motivo:?string, detalhe:?string, conferido_em:?string}>
     */
    public static function alertasDoBairro(string $bairro): array
    {
        $linha = DB::table('conferencias_bairro')->where('bairro', $bairro)->first(['resultado', 'conferido_em']);
        $r = \App\Http\Controllers\ConferenciaBairroController::resultadoGuardado($linha);
        if (! $r) {
            return [];
        }
        $just = DB::table('conferencia_justificativas')->where('bairro', $bairro)->get(['tipo', 'chave', 'motivo'])
            ->mapWithKeys(fn ($j) => [$j->tipo . '|' . $j->chave => $j->motivo])->all();
        $em = $linha->conferido_em ? date('d/m/Y', strtotime($linha->conferido_em)) : null;
        $fmt = fn ($n) => number_format((float) $n, 2, ',', '.');

        $alertas = [];
        // Mais grave primeiro: um lote em duas listas fica com o alerta mais forte.
        foreach (['inativos', 'nao_encontrados', 'area_diferente', 'sem_inscricao'] as $tipo) {
            foreach ($r[$tipo] ?? [] as $l) {
                $id = (int) ($l['lote_id'] ?? 0);
                if (! $id || isset($alertas[$id])) {
                    continue;
                }
                $chave = $tipo === 'sem_inscricao' ? 'lote:' . $id : (string) ($l['inscricao'] ?? '');
                $motivo = $just[$tipo . '|' . $chave] ?? null;
                $detalhe = null;
                if ($tipo === 'area_diferente' && isset($l['area_cadastro'])) {
                    $rotulo = ! empty($l['fracao']) ? 'Fração' : 'Desenho';
                    $detalhe = $l['fracoes'] ?? $rotulo . ' ' . $fmt($l['area_desenho'] ?? 0)
                        . ' m² · cadastro ' . $fmt($l['area_cadastro']) . ' m²'
                        . (isset($l['area_propria']) ? ' (' . $fmt($l['area_propria']) . ' m² próprios)' : '');
                }
                $alertas[$id] = [
                    'tipo'         => $tipo,
                    'justificado'  => $motivo !== null,
                    'motivo'       => $motivo,
                    'detalhe'      => $detalhe,
                    'conferido_em' => $em,
                ];
            }
        }

        return $alertas;
    }

    public function conferirBairro(string $bairro, FonteDoCadastro $fonte, string $descricaoFonte): array
    {
        $resultado = $this->calcular($bairro, $fonte, $descricaoFonte, null,
            'Faça a ligação em Parâmetros → Bairros (ou na ficha de uma importação do bairro) e confira de novo.');
        $resultado['centros_quadras'] = app(\App\Repositories\LoteRepository::class)
            ->centrosDasQuadras($resultado['nomes_do_desenho']);

        DB::table('conferencias_bairro')->updateOrInsert(['bairro' => $bairro], [
            'codigo_bairro' => $resultado['codigo_bairro'],
            'resultado'     => json_encode($resultado, JSON_UNESCAPED_UNICODE),
            'user_id'       => auth()->id(),
            'conferido_em'  => now(),
            'updated_at'    => now(),
            'created_at'    => now(),
        ]);
        PendenciasDoCadastro::atualizarSemFalhar((string) $resultado['codigo_bairro']);

        return $resultado;
    }

    /**
     * O cálculo, dos dois lados. `$importacaoId` decide o que é "arquivo": os
     * lotes daquela importação, ou (null) todos os lotes ativos do bairro.
     *
     * @return array<string,mixed>
     */
    private function calcular(string $bairro, FonteDoCadastro $fonte, string $descricaoFonte,
                              ?int $importacaoId, string $comoLigar): array
    {
        $this->arredondamentos = 0;
        $bairros = new BairrosDoDesenho();
        $codigo = $bairros->codigos()[BairrosDoDesenho::chave($bairro)] ?? null;
        if (! $codigo) {
            throw new RuntimeException("O bairro \"{$bairro}\" ainda não foi ligado a um bairro do "
                . 'cadastro, e sem o código dele não há como montar a inscrição dos lotes. ' . $comoLigar);
        }

        $campos = ['id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'inscricao_imobiliaria', 'inscricao_montada', 'importacao_id', 'area_gis_m2', 'terreno_id', 'fracao_ideal_m2', 'area_matricula_m2', 'origem'];

        // Todos os nomes de desenho amarrados ao MESMO código: o cadastro não
        // sabe que o desenho partiu o bairro em dois nomes.
        $nomes = DB::table('cadastro_bairros')->whereNotNull('nome_gis')->get()
            ->filter(fn ($b) => ltrim((string) $b->codigo, '0') === ltrim((string) $codigo, '0'))
            ->pluck('nome_gis')->push($bairro)->unique()->values()->all();

        $lotesDoBairro = DB::table('lotes')->where('situacao', 'ativo')
            ->whereIn('bairro', $nomes)->get($campos);

        $imoveis = [];
        foreach ($fonte->imoveisDoBairro((string) $codigo) as $c) {
            $imoveis[] = $c;
        }

        // Lotes desmembrados (4A, 4B…): o final da inscrição vem do cadastro,
        // antes de tudo — é ele que decide com que inscrição cada um é conferido.
        [$numerados, $desmembradoSemNumero] = $imoveis
            ? $this->numerarDesmembrados($lotesDoBairro, $imoveis, $bairros, $importacaoId)
            : [[], []];

        $terrenos = self::somasDasUnidades($lotesDoBairro);
        $doBairro = [];              // inscrição => true, bairro inteiro
        $doArquivo = [];             // inscrição => lote, o que está sendo conferido
        $semInscricao = [];
        $lotesConferidos = 0;

        foreach ($lotesDoBairro as $l) {
            $insc = isset($desmembradoSemNumero[(int) $l->id]) ? null
                : InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l));
            $conta = $importacaoId === null || (int) $l->importacao_id === $importacaoId;
            $lotesConferidos += $conta ? 1 : 0;

            if ($insc === null) {
                if ($conta) {
                    $semInscricao[] = $this->lote($l, null) + (isset($desmembradoSemNumero[(int) $l->id])
                        ? ['desmembrado' => true, 'desmembramento' => (int) $l->desmembramento,
                           'motivo' => 'Desmembrado sem inscrição ativa livre no cadastro para esta parte.']
                        : []);
                }
                continue;
            }
            $doBairro[$insc] = true;
            if ($conta) {
                $doArquivo[$insc] = $l;
            }
        }

        // Para a COBERTURA, lote INATIVO do mapa também conta: o lote juntado
        // numa unificação (ou que saiu num desmembramento) foi importado, só
        // não vale mais. Sem isto ele aparecia como "sem lote" (22/10/2026).
        $inativosNoMapa = $this->inscricoesInativas($nomes, $bairros, $campos);

        // Condomínio cuja área do cadastro inclui a parte comum? Os próprios
        // lotes que casam dizem, e a proporção vale para a comparação abaixo.
        $areaComum = $this->areaComum($imoveis, $doArquivo, $terrenos);
        $this->proporcao = $areaComum['proporcao'] ?? null;

        $naoEncontrados = [];
        $inativos = [];
        $semLote = [];
        $areaDiferente = [];
        $semAreaNoCadastro = 0;
        $casaram = 0;
        $noCadastro = 0;
        $vistos = [];
        $cobertura = ['esperadas' => 0, 'no_mapa' => 0, 'faltam' => [],
                      'ignoradas' => ['desmembramentos' => 0, 'unificacoes' => 0]];

        foreach ($imoveis as $c) {
            $insc = $c['inscricao'];
            if (isset($vistos[$insc])) {
                continue;   // linha repetida da mesma inscrição (várias construções)
            }
            $vistos[$insc] = true;
            $noCadastro++;

            $ativo = \App\Cadastro\RetratoBci::isencaoAtiva($c['isencao']);

            // COBERTURA: toda inscrição do bairro tem lote no mapa? Ativa ou
            // inativa; desmembramento e unificação ficam de fora (ver tipoDaInscricao).
            $tipo = self::tipoDaInscricao($insc);
            if ($tipo) {
                $cobertura['ignoradas'][$tipo === 'desmembramento' ? 'desmembramentos' : 'unificacoes']++;
            } else {
                $cobertura['esperadas']++;
                if (isset($doBairro[$insc]) || isset($inativosNoMapa[$insc])) {
                    $cobertura['no_mapa']++;
                } else {
                    $cobertura['faltam'][] = [
                        'inscricao' => InscricaoImobiliaria::formatar($insc),
                        'quadra'    => $c['quadra'],
                        'lote'      => $c['lote'],
                        'area_m2'   => $c['area_terreno_m2'],
                        'endereco'  => $c['endereco'],
                        'ativo'     => $ativo !== false,
                    ];
                }
            }

            if (isset($doArquivo[$insc])) {
                // FRAÇÃO IDEAL (21/12/2026): o tributário INATIVA a .000 do terreno
                // quando cria as frações (não cobrar IPTU do dono anterior nem
                // repetido); o terreno original fica guardado — no mapa, ativo, com
                // as unidades ligadas a ele. Não é pendência: confere a área.
                $baixadaNaFracao = $ativo === false && isset($terrenos[(int) $doArquivo[$insc]->id]);
                if ($ativo === false && ! $baixadaNaFracao) {
                    $inativos[] = $this->lote($doArquivo[$insc], $insc) + ['isencao' => $c['isencao']];
                } else {
                    $casaram++;
                    // A inscrição bate: agora a METRAGEM, que tem de ser a mesma.
                    if ($c['area_terreno_m2'] === null) {
                        $semAreaNoCadastro++;
                    } elseif ($d = $this->areaDiferente($doArquivo[$insc], $insc, $c['area_terreno_m2'], $terrenos, AreaComum::inteira($c['isencao'] ?? null))) {
                        $areaDiferente[] = $d;
                    }
                }
            } elseif ($ativo !== false && ! isset($doBairro[$insc])) {
                $semLote[] = [
                    'inscricao' => InscricaoImobiliaria::formatar($insc),
                    'quadra'    => $c['quadra'],
                    'lote'      => $c['lote'],
                    'area_m2'   => $c['area_terreno_m2'],
                    'endereco'  => $c['endereco'],
                ] + ($areaComum && AreaComum::inteira($c['isencao'] ?? null) ? ['area_inteira' => true] : []);
            }
        }

        // Fonte SEM NENHUM imóvel do bairro não é base de comparação: conferir
        // contra ela marcaria todo lote como "não encontrado" — e gravaria esse
        // resultado por cima da última conferência boa. Foi o que aconteceu com
        // o cadastro carregado, que não tem o Buritis: recusa, e diz o porquê.
        if ($noCadastro === 0) {
            throw new RuntimeException(($fonte instanceof PlanilhaDoCadastro
                    ? 'A planilha' : 'O cadastro carregado no sistema')
                . " não tem nenhum imóvel do bairro de código {$codigo}, então não há com o que comparar. "
                . 'Confira com uma planilha .xlsx da exportação que traga esse bairro. A conferência anterior foi mantida.');
        }

        foreach ($doArquivo as $insc => $l) {
            if (! isset($vistos[$insc])) {
                $naoEncontrados[] = $this->lote($l, $insc);
            }
        }
        $naoEncontrados = $this->comFracoes($naoEncontrados);

        return [
            'bairro'            => $bairro,
            'nomes_do_desenho'  => $nomes,
            'fonte'             => $fonte->nome(),
            'fonte_descricao'   => $descricaoFonte,
            'codigo_bairro'     => (string) $codigo,
            'lotes_conferidos'  => $lotesConferidos,
            'imoveis_no_cadastro' => $noCadastro,
            'casaram'           => $casaram,
            'nao_encontrados'   => $naoEncontrados,
            'inativos'          => $inativos,
            'sem_lote'          => $semLote,
            'sem_inscricao'     => $semInscricao,
            'area_diferente'    => $areaDiferente,
            // À PARTE das divergências: os lotes desmembrados (4A, 4B…) que
            // esta conferência renumerou pelo cadastro (ver numerarDesmembrados).
            'numerados'         => $numerados,
            // À PARTE das divergências: as inscrições do bairro (ativas ou não,
            // sem desmembramento e unificação) que não têm lote no mapa — para
            // saber se TODOS os lotes do loteamento foram importados.
            'cobertura'         => $cobertura,
            // A variação de área aceita nesta conferência (zero = exata).
            'tolerancia_area'   => $this->tolerancia ?? ['valor' => 0.0, 'unidade' => 'm2'],
            // Condomínio: a parte da área do cadastro que é própria do lote (nulo = toda).
            'area_comum'        => $areaComum,
            // Imóveis que casaram mas o cadastro não traz a área do terreno:
            // não deu para comparar — e zero diferenças, sem este número,
            // pareceria que todas as áreas batem.
            'sem_area_no_cadastro' => $semAreaNoCadastro,
            // Diferenças de arredondamento resolvidas sozinhas (ver areaDiferente).
            'area_arredondamento' => $this->arredondamentos,
            'total_divergencias' => count($naoEncontrados) + count($inativos) + count($semLote) + count($semInscricao) + count($areaDiferente),
            // Planilha sem coluna de situação: "inativo no cadastro" não pôde
            // ser conferido — e zero inativos, sem este aviso, pareceria certeza.
            'sem_situacao'      => property_exists($fonte, 'temSituacao') && $fonte->temSituacao === false,
            'conferido_por'     => auth()->user()?->name,
            'conferido_em'      => now()->format('d/m/Y H:i'),
        ];
    }

    /**
     * NUMERA OS DESMEMBRADOS pelo cadastro (regra de 03/11/2026, ver
     * App\Cadastro\SequenciaDoDesmembramento): o lote sem letra e os 4A, 4B…
     * do mesmo número, na mesma quadra, recebem os finais das inscrições
     * ATIVAS da família — em sequência, e trocados quando a área diz que o
     * desenho está invertido.
     *
     * Grava `desmembramento` (e a inscrição montada) só nos lotes desta
     * conferência cujo final mudou; a trilha é o próprio resultado, em
     * `numerados` (como em InscricoesGravadas: a causa, não cada linha).
     * Ficam de fora os grupos com inscrição informada à mão, unidade de
     * fração ideal, lote que já nasceu de desmembramento no sistema, ou duas
     * partes com a mesma letra — ali a regra não tem como decidir.
     *
     * @param  iterable<object>  $lotesDoBairro  alterados no lugar (o desmembramento novo)
     * @param  list<array<string,mixed>>  $imoveis
     * @return array{0: list<array<string,mixed>>, 1: array<int,true>}
     *         os renumerados, e os que sobraram sem inscrição (lote_id => true)
     */
    private function numerarDesmembrados(iterable $lotesDoBairro, array $imoveis, BairrosDoDesenho $bairros, ?int $importacaoId): array
    {
        $grupos = [];
        foreach ($lotesDoBairro as $l) {
            $nl = SequenciaDoDesmembramento::numeroELetra($l->numero_lote);
            if ($nl) {
                $grupos[$l->bairro . '|' . $l->quadra . '|' . $nl[0]][$nl[1]][] = $l;
            }
        }

        // O cadastro por família (12 primeiros dígitos): final => área, só as ativas.
        $familias = [];
        foreach ($imoveis as $c) {
            $insc = InscricaoImobiliaria::normalizar($c['inscricao'] ?? null);
            if (! $insc || \App\Cadastro\RetratoBci::isencaoAtiva($c['isencao'] ?? null) === false) continue;
            $familias[substr($insc, 0, 12)][(int) substr($insc, 12)] ??=
                is_numeric($c['area_terreno_m2'] ?? null) ? (float) $c['area_terreno_m2'] : null;
        }

        $numerados = [];
        $semNumero = [];
        foreach ($grupos as $porLetra) {
            if (count($porLetra) < 2 && isset($porLetra[''])) continue;   // só o lote sem letra: não é desmembrado
            ksort($porLetra);                                              // '' (sem letra), A, B…
            $partes = [];
            foreach ($porLetra as $lotes) {
                if (count($lotes) > 1) continue 2;                         // letra repetida
                $partes[] = $lotes[0];
            }
            foreach ($partes as $l) {
                if (! empty($l->inscricao_imobiliaria) || ! empty($l->terreno_id) || $l->origem === 'desmembramento') continue 2;
            }

            $base = clone $partes[0];
            $base->numero_lote = (string) SequenciaDoDesmembramento::numeroELetra($base->numero_lote)[0];
            $base->desmembramento = 0;
            $prefixo = substr((string) $bairros->montadaAgora($base), 0, 12);
            if (strlen($prefixo) !== 12) continue;

            $finais = SequenciaDoDesmembramento::atribuir(
                array_map(fn ($l) => $l->area_gis_m2 !== null ? (float) $l->area_gis_m2 : null, $partes),
                $familias[$prefixo] ?? []);

            foreach ($partes as $i => $l) {
                if ($importacaoId !== null && (int) $l->importacao_id !== $importacaoId) continue;
                $final = $finais[$i];
                if ($final === null) {
                    $semNumero[(int) $l->id] = true;
                    continue;
                }
                if ($final === (int) $l->desmembramento) continue;

                $antes = $bairros->inscricaoDe($l);
                $l->desmembramento = $final;
                $agora = $bairros->montadaAgora($l);
                DB::table('lotes')->where('id', $l->id)->update([
                    'desmembramento' => $final, 'inscricao_montada' => $agora,
                    'inscricao_montada_em' => now(), 'updated_at' => now(),
                ]);
                $l->inscricao_montada = $agora;
                $numerados[] = $this->lote($l, $agora) + ['antes' => InscricaoImobiliaria::formatar($antes)];
            }
        }

        return [$numerados, $semNumero];
    }

    /**
     * A divergência de ÁREA de um lote que casou pela inscrição, ou null se
     * as áreas batem (ou se o cadastro não informa a dele).
     *
     * "Bater" é a diferença, ao centésimo de m², caber na variação aceitável
     * desta conferência — que por padrão é zero (ver o cabeçalho da classe).
     *
     * Em condomínio ($this->proporcao), compara-se com a área PRÓPRIA, que é uma
     * parte da do cadastro; `$inteira` é a exceção: área pública não entra no rateio.
     *
     * @return array<string,mixed>|null
     */
    private function areaDiferente(object $l, ?string $inscricao, mixed $areaCadastro, array $terrenos, bool $inteira = false): ?array
    {
        if ($areaCadastro === null || $areaCadastro === '' || ! is_numeric($areaCadastro)) {
            return null;
        }
        $cadastro = round((float) $areaCadastro, 2);
        // A principal também pode ser uma unidade. A soma de todas as frações
        // tem uma conferência própria, independente da tolerância da inscrição.
        $unidades = $terrenos[(int) $l->id] ?? null;
        $fracao = ! empty($l->terreno_id) || ($unidades !== null && $l->fracao_ideal_m2 !== null);
        $valor = $fracao ? $l->fracao_ideal_m2 : $l->area_gis_m2;
        $desenho = $valor !== null ? round((float) $valor, 2) : null;
        $saldo = null;
        if ($unidades !== null) {
            $terreno = $l->area_matricula_m2 > 0 ? $l->area_matricula_m2 : $l->area_gis_m2;
            $saldo = FracaoIdealDeLote::conferirSoma($unidades + (float) $l->fracao_ideal_m2, (float) $terreno);
        }
        $propria = $this->proporcao !== null && ! $inteira && ! $fracao ? round($cadastro * $this->proporcao, 2) : null;
        $diverge = $this->divergeDaInscricao($l, $desenho, $propria ?? $cadastro, $fracao, $propria !== null);
        if (! $diverge && ! $saldo) {
            return null;
        }

        // Guardar a área original da inscrição para a revisão sem planilha.
        $item = $this->lote($l, $inscricao) + [
            'area_desenho'  => $desenho,
            'area_cadastro' => $cadastro,
            'diferenca'     => $desenho !== null ? round($desenho - ($propria ?? $cadastro), 2) : null,
        ];
        if ($propria !== null) {
            $item['area_propria'] = $propria;
        } elseif ($this->proporcao !== null && $inteira) {
            $item['area_inteira'] = true;
        }
        if ($fracao) {
            $item['fracao'] = true;
        }
        if ($saldo) {
            $item['fracoes'] = FracaoIdealDeLote::textoDaDiferenca($saldo);
            if (! $diverge) {
                $item['soma_fracoes'] = $saldo;
                $item['diferenca'] = $saldo['diferenca'];
            }
        }

        return $item;
    }

    /**
     * A proporção do condomínio, pelos lotes que casam e estão ativos no
     * cadastro. Fração ideal e área pública não entram na conta.
     *
     * @param  list<array<string,mixed>>  $imoveis
     * @param  array<string,object>  $lotes  inscrição => lote
     * @return array{proporcao:float, lotes:int}|null
     */
    private function areaComum(array $imoveis, array $lotes, array $terrenos): ?array
    {
        $pares = [];
        foreach ($imoveis as $c) {
            $l = $lotes[$c['inscricao']] ?? null;
            if (! $l || isset($pares[$c['inscricao']]) || AreaComum::inteira($c['isencao'] ?? null) || ! empty($l->terreno_id) || isset($terrenos[(int) $l->id])
                    || \App\Cadastro\RetratoBci::isencaoAtiva($c['isencao']) === false) {
                continue;
            }
            $pares[$c['inscricao']] = [(float) $l->area_gis_m2, (float) $c['area_terreno_m2']];
        }

        return AreaComum::descobrir(array_values($pares));
    }

    private function divergeDaInscricao(object $l, ?float $desenho, float $cadastro, bool $fracao, bool $propria = false): bool
    {
        if ($desenho === $cadastro) {
            return false;
        }
        // Dentro da variação aceitável (em m², ou em % da área do cadastro)?
        $t = $this->tolerancia ?? ['valor' => 0.0, 'unidade' => 'm2'];
        $aceita = $t['unidade'] === 'pct' ? $cadastro * $t['valor'] / 100 : $t['valor'];
        if ($desenho !== null && abs($desenho - $cadastro) <= round($aceita, 2) + 0.000001) {
            return false;
        }
        // ARREDONDAMENTO (26/10/2026): até 0,02 m² num lote de medidas
        // quebradas não é erro de desenho — os lados já vêm com centímetros
        // (10,19 × 22,53) e cada sistema arredonda a conta de um jeito. Não é
        // divergência, e vale a área do cadastro, que já é a do resto do
        // sistema (AreaOficial). Lote de medidas inteiras (12 × 20) não tem o
        // que arredondar: 240,02 ali é desenho torto, e continua apontado.
        if ($desenho !== null && ! $fracao
                && abs($desenho - $cadastro) <= ($propria ? AreaComum::FOLGA_M2 : self::ARREDONDAMENTO_M2) + 0.000001
                && ($propria || $this->medidasQuebradas((int) $l->id))) {   // a área própria já é uma conta arredondada
            $this->arredondamentos++;

            return false;
        }

        return true;
    }

    /** Lote com algum lado sem metro inteiro (ver temMedidaQuebrada), pela geometria gravada. */
    private function medidasQuebradas(int $loteId): bool
    {
        $gj = DB::table('lotes')->where('id', $loteId)->selectRaw('ST_AsGeoJSON(geom) g')->value('g');
        $anel = $gj ? (json_decode($gj, true)['coordinates'][0] ?? []) : [];

        return count($anel) >= 4 && self::temMedidaQuebrada(GeometriaPlana::projetar($anel));
    }

    /**
     * Algum lado do anel (em metros) tem centímetros? 10,19 m sim; 12,00 m e
     * 20,002 m não — o milímetro que sobra é imprecisão do desenho, não medida.
     * O lado vai de CANTO a canto: vértice repetido ou no meio de uma reta
     * (a menos de 1 cm dela) parte o lado em dois pedaços quebrados, e não é
     * medida nenhuma.
     *
     * @param  list<array{0:float,1:float}>  $anel
     */
    public static function temMedidaQuebrada(array $anel): bool
    {
        if (count($anel) > 1 && $anel[0] == end($anel)) {
            array_pop($anel);
        }
        // Tira o vértice que não é canto, até não sobrar nenhum.
        do {
            $tirou = false;
            for ($i = 0, $n = count($anel); $n > 3 && $i < $n; $i++) {
                [$a, $b, $c] = [$anel[($i - 1 + $n) % $n], $anel[$i], $anel[($i + 1) % $n]];
                $ac = hypot($c[0] - $a[0], $c[1] - $a[1]);
                $fora = $ac > 0 ? abs(($c[0] - $a[0]) * ($b[1] - $a[1]) - ($c[1] - $a[1]) * ($b[0] - $a[0])) / $ac : 0;
                if (hypot($b[0] - $a[0], $b[1] - $a[1]) < 0.05 || $fora < 0.01) {
                    array_splice($anel, $i, 1);
                    $tirou = true;
                    break;
                }
            }
        } while ($tirou);

        for ($i = 0, $n = count($anel); $i < $n; $i++) {
            $p = $anel[$i];
            $q = $anel[($i + 1) % $n];
            $lado = hypot($q[0] - $p[0], $q[1] - $p[1]);
            if (abs($lado - round($lado)) >= self::LADO_INTEIRO_TOL_M) {
                return true;
            }
        }

        return false;
    }

    /**
     * A inscrição é de DESMEMBRAMENTO ou de UNIFICAÇÃO? Essas não entram na
     * cobertura: o lote do loteamento é a inscrição de origem.
     *
     *   desmembramento  variação diferente de 000 (01.001.002.0003.002);
     *   unificação      número de lote de 100 para cima: os números dos lotes
     *                   juntados, lado a lado (01.001.001.0708.000 = 07 + 08).
     *                   Nenhum loteamento do mapa numera lote acima de 91
     *                   (conferido em 21/10/2026); o único acima de 99 é uma
     *                   unificação (Buritis II, Q05 L0102).
     */
    /**
     * As inscrições dos lotes INATIVOS do mapa (unificados, desmembrados): para
     * a cobertura eles foram importados.
     *
     * @param  list<string>  $nomes  os nomes de desenho do bairro
     * @param  list<string>  $campos
     * @return array<string,true>
     */
    private function inscricoesInativas(array $nomes, BairrosDoDesenho $bairros, array $campos): array
    {
        $r = [];
        foreach (DB::table('lotes')->where('situacao', 'inativo')->whereIn('bairro', $nomes)->get($campos) as $l) {
            if ($insc = InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l))) {
                $r[$insc] = true;
            }
        }

        return $r;
    }

    public static function tipoDaInscricao(?string $inscricao): ?string
    {
        $p = InscricaoImobiliaria::partes($inscricao);
        if (! $p) {
            return null;
        }
        if ($p['variacao'] !== 0) {
            return 'desmembramento';
        }

        return $p['lote'] >= 100 ? 'unificacao' : null;
    }

    /** @return array<string,mixed> */
    /**
     * Terreno de fração ideal cujas frações não fecham com a área dele: o
     * aviso vai junto da pendência (ex.: Riva Q36/3, terreno do canto sem
     * inscrição no cadastro, unidades somando menos que o terreno). É erro do
     * cadastro, para a correção do IPTU — não se esconde (21/12/2026).
     *
     * @param  list<array<string,mixed>>  $itens
     * @return list<array<string,mixed>>
     */
    private function comFracoes(array $itens): array
    {
        foreach ($itens as &$i) {
            unset($i['fracoes']);
            $d = isset($i['lote_id']) ? FracaoIdealDeLote::diferencaDasFracoes((int) $i['lote_id']) : null;
            if ($d) {
                $i['fracoes'] = FracaoIdealDeLote::textoDaDiferenca($d);
            }
        }

        return $itens;
    }

    /** Soma das unidades ativas por terreno, ainda sem a fração da própria principal. */
    private static function somasDasUnidades(iterable $lotes): array
    {
        $somas = [];
        foreach ($lotes as $l) {
            if (! empty($l->terreno_id)) {
                $id = (int) $l->terreno_id;
                $somas[$id] = ($somas[$id] ?? 0.0) + (float) $l->fracao_ideal_m2;
            }
        }

        return $somas;
    }

    private function lote(object $l, ?string $inscricao): array
    {
        return [
            'lote_id'   => $l->id,
            'inscricao' => InscricaoImobiliaria::formatar($inscricao),
            'quadra'    => $l->quadra,
            'lote'      => $l->numero_lote,
        ];
    }
}
