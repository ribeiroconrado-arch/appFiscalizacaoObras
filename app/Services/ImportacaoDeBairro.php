<?php

namespace App\Services;

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\InscricoesGravadas;
use App\Cadastro\VinculoDoBairro;
use App\Models\ImportacaoLote;
use App\Models\User;
use App\Repositories\LoteRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Importar um bairro pela TELA: conferir o arquivo, gravar em revisão, publicar
 * ou desfazer a importação inteira.
 *
 * ── O ciclo ──
 *
 *   conferir   lê o GeoJSON e diz o que ele traz, sem gravar nada;
 *   gravar     carrega os lotes como RASCUNHO (`em_revisao = 1`) — só quem
 *              carregou enxerga, e nada entra na trilha;
 *              pré-curadoria e conferência com o cadastro já valem aqui;
 *   salvar     o rascunho passa a valer: vira importação em revisão;
 *   descartar  o rascunho some inteiro, sem registro;
 *   conferir   com o cadastro da prefeitura (ConferenciaComCadastro);
 *   publicar   o administrador libera; justificativa se houver divergência;
 *   excluir    apaga os lotes da importação salva, se nenhum tiver vínculo.
 *
 * ── Por que a tela NÃO atualiza lote existente ──
 *
 * O comando `gis:importar-lotes` concilia: lote que já existe é ATUALIZADO no
 * lugar (ON DUPLICATE KEY UPDATE). Pela tela isso seria um atalho perigoso — a
 * atualização valeria na hora, para todos, antes de qualquer revisão, e não
 * teria como ser desfeita junto com o resto da importação. Aqui lote que já
 * existe é CONFLITO e barra a gravação; reconciliar bairro já carregado
 * continua sendo trabalho do comando, deliberado.
 *
 * A leitura do arquivo, o índice de identidade e a contagem de preservados
 * saíram do comando para cá, e o comando os chama: são as mesmas regras nos
 * dois caminhos.
 */
class ImportacaoDeBairro
{
    /** Linhas por INSERT. 200 mantém o pacote longe do max_allowed_packet. */
    public const LOTE_INSERCAO = 200;

    /** Quantos itens de cada lista a conferência devolve para a tela. */
    private const AMOSTRA = 40;

    public function __construct(private LoteRepository $lotes) {}

    /**
     * Lê o GeoJSON e prepara as linhas de `lotes`.
     *
     * @return array{linhas: list<array<string,mixed>>, ignoradas: int, feicoes: int, bairros: list<string>}
     */
    public function lerArquivo(string $caminho, ?string $nome = null): array
    {
        if (! is_file($caminho)) {
            throw new RuntimeException("Arquivo não encontrado: {$caminho}");
        }

        $gj = json_decode(file_get_contents($caminho), true);
        if (! is_array($gj) || ($gj['type'] ?? null) !== 'FeatureCollection') {
            throw new RuntimeException('O arquivo não é uma FeatureCollection GeoJSON.');
        }

        $feicoes = $gj['features'] ?? [];
        $linhas = [];
        $bairros = [];
        $ignoradas = 0;
        $agora = now();

        foreach ($feicoes as $f) {
            $geom = $f['geometry'] ?? null;
            // A tabela declara POLYGON. MultiPolygon entraria como geometria de
            // tipo incompatível e o INSERT falharia no meio da importação —
            // melhor recusar aqui, contando, do que abortar no meio.
            if (! $geom || ($geom['type'] ?? null) !== 'Polygon') {
                $ignoradas++;
                continue;
            }

            $p = $f['properties'] ?? [];
            $bairro = $p['bairro'] ?? null;
            if (! $bairro) { $ignoradas++; continue; }

            // Texto, sempre: o GeoJSON pode trazer 5 onde a base guarda "5", e
            // a comparação com a chave de identidade é de texto.
            $texto = fn ($v) => ($v === null || trim((string) $v) === '') ? null : trim((string) $v);

            // O QUE NÃO É QUADRA NEM NÚMERO entra como "sem": o conversor marca
            // quadra desconhecida com "?", e às vezes põe no número o NOME da
            // área ("CONJ. ESPORTIVO PAULO COSENTINO", 31 letras numa coluna de
            // 20). Antes o banco recusava o arquivo inteiro e a tela mostrava o
            // SQL (COND CIDADE JARDIM, 19/10/2026). Assim o lote entra, cai em
            // "sem quadra ou sem número" e é corrigido no mapa; o nome fica na fonte.
            $quadra = $texto($p['quadra'] ?? null);
            $numero = $texto($p['numero_lote'] ?? null);
            $nomeDaArea = null;
            if ($quadra !== null && (preg_match('/^\?+$/', $quadra) || mb_strlen($quadra) > 20)) $quadra = null;
            if ($numero !== null && (preg_match('/^\?+$/', $numero) || mb_strlen($numero) > 20)) {
                if (! preg_match('/^\?+$/', $numero)) $nomeDaArea = $numero;
                $numero = null;
            }
            // "04" do DWG é o lote 4 (NumeroDoLote): normalizado AQUI, antes de
            // contar repetidos — "4" e "04" no mesmo arquivo são repetidos.
            $numero = \App\Support\NumeroDoLote::normalizar($numero);
            $quadra = \App\Support\NumeroDoLote::normalizar($quadra);
            $fonte = $p['fonte'] ?? ($nome ?? basename($caminho));

            $bairros[$bairro] = true;
            $linhas[] = [
                'bairro'      => $bairro,
                'quadra'      => $quadra,
                'numero_lote' => $numero,
                'chave'       => \App\Support\NumeroDoLote::naChave(mb_substr($p['chave'] ?? ($bairro . '|?|?'), 0, 180)),
                'area_gis_m2' => $p['area_gis_m2'] ?? null,
                'fonte'       => mb_substr($nomeDaArea ? "{$fonte} · {$nomeDaArea}" : (string) $fonte, 0, 180),
                'geojson'     => json_encode($geom),
                'ts'          => $agora,
            ];
        }

        return [
            'linhas'    => $linhas,
            'ignoradas' => $ignoradas,
            'feicoes'   => count($feicoes),
            'bairros'   => array_keys($bairros),
        ];
    }

    /**
     * A ETAPA (21/11/2026): o arquivo é uma etapa de um bairro que já está no
     * mapa. Os lotes passam a ter o nome do desenho desse bairro, qualquer
     * que seja o nome no arquivo ("JARDIM RIVA II" entra como JARDIM RIVA).
     *
     * @param  array<string,mixed>  $lido  o de lerArquivo
     * @return array<string,mixed>
     */
    private function comoEtapaDe(array $lido, string $bairro): array
    {
        $lido['nome_no_arquivo'] = $lido['bairros'];
        foreach ($lido['linhas'] as &$l) {
            $l['bairro'] = $bairro;
            $l['chave'] = \App\Support\NumeroDoLote::naChave(mb_substr(
                $bairro . '|' . ($l['quadra'] ?? '?') . '|' . ($l['numero_lote'] ?? '?'), 0, 180));
        }
        unset($l);
        $lido['bairros'] = $lido['linhas'] ? [$bairro] : [];

        return $lido;
    }

    /** As mudanças da revisão sem as geometrias (para a tela e para a ficha). */
    private static function semGeometria(array $ops): array
    {
        return array_map(function ($o) {
            $o = collect($o)->except(['geometria', 'linhas'])->all();
            if (isset($o['partes'])) {
                $o['partes'] = array_map(fn ($p) => collect($p)->except('geometria')->all(), $o['partes']);
            }

            return $o;
        }, $ops);
    }

    /** As quadras dos lotes novos (sem os conflitos), em ordem natural. */
    private function quadrasDosNovos(array $linhas, array $tipos): array
    {
        $q = [];
        foreach ($linhas as $i => $l) {
            if (($tipos[$i] ?? 'novo') === 'novo' && $l['quadra'] !== null) {
                $q[$l['quadra']] = true;
            }
        }
        $q = array_keys($q);
        usort($q, 'strnatcmp');

        return array_map('strval', $q);
    }

    /**
     * O que o arquivo traz e o que impede gravá-lo. NADA é gravado.
     *
     * Com `$etapa` (de, so_novos, ato_id), o arquivo é uma etapa de um bairro
     * que já existe: os lotes são comparados com o mapa (EtapaDoBairro).
     *
     * É a conferência que faltou quando o Buritis entrou com 105 lotes sem
     * quadra: importação que grava direto só mostra o problema depois, no mapa.
     *
     * @return array<string,mixed>
     */
    public function conferirArquivo(string $caminho, string $nome, ?array $etapa = null): array
    {
        $lido = $this->lerArquivo($caminho, $nome);
        $impedimentos = [];
        $etapa = $etapa && ! empty($etapa['de']) ? $etapa : null;

        if ($etapa) {
            if (! DB::table('lotes')->where('bairro', $etapa['de'])->where('situacao', 'ativo')->exists()) {
                $impedimentos[] = "O bairro {$etapa['de']} não tem lotes no mapa: importe-o como bairro novo.";
            }
            $lido = $this->comoEtapaDe($lido, $etapa['de']);
        }
        $linhas = $lido['linhas'];

        if (! $linhas) {
            $impedimentos[] = 'O arquivo não tem nenhum polígono com bairro.';
        }
        if (count($lido['bairros']) > 1) {
            $impedimentos[] = 'O arquivo traz ' . count($lido['bairros']) . ' bairros ('
                . implode(', ', $lido['bairros']) . '). Envie um bairro por importação — '
                . 'é o que permite revisar, publicar e desfazer cada um por si.';
        }
        $bairro = $lido['bairros'][0] ?? null;

        // A comparação com o mapa: o que já existe, o que é novo, os conflitos.
        $comparacao = null;
        $atoDaEtapa = null;
        $revisao = $etapa && ($etapa['modo'] ?? 'etapa') === 'revisao';
        $grupos = $revisao ? array_values(array_intersect($etapa['grupos'] ?? \App\Cadastro\RevisaoDoBairro::GRUPOS_PADRAO,
            \App\Cadastro\RevisaoDoBairro::GRUPOS)) : [];
        if ($etapa && $linhas) {
            $comparacao = $revisao
                ? app(\App\Cadastro\RevisaoDoBairro::class)->classificar($linhas, $bairro, $grupos)
                : app(\App\Cadastro\EtapaDoBairro::class)->classificar($linhas, $bairro);
            if (! empty($etapa['ato_id'])) {
                $dec = new \App\Cadastro\DecretosDasQuadras();
                $papel = $revisao ? 'alterou' : 'criou';
                $atoDaEtapa = collect($dec->doBairro($dec->bairro($bairro))['atos'])
                    ->first(fn ($a) => $a['id'] === (int) $etapa['ato_id'] && $a['papel'] === $papel);
                if (! $atoDaEtapa) {
                    $impedimentos[] = $revisao
                        ? 'O decreto escolhido não é uma alteração deste bairro.'
                        : 'O decreto escolhido não é uma aprovação, ampliação ou etapa deste bairro.';
                }
            }
            $c = $comparacao['contagem'];
            if ($revisao) {
                $mudam = count(array_filter($comparacao['operacoes'], fn ($o) => in_array($o['grupo'], $grupos, true)))
                    + (in_array('novo', $grupos, true) ? $c['novo'] : 0) + $c['duvidoso'];
                if ($mudam === 0) {
                    $impedimentos[] = $c['igual'] === count($linhas)
                        ? 'O arquivo é igual ao mapa nas quadras dele: não há o que revisar.'
                        : 'Nenhuma mudança marcada: marque ao menos um grupo para revisar.';
                }
            } elseif (! empty($etapa['so_novos']) && $c['novo'] + $c['numero'] + $c['sobre'] === 0) {
                $impedimentos[] = 'Todos os lotes do arquivo já existem no mapa, com o mesmo desenho: não há o que importar.';
            }
        }

        // Sem quadra ou sem número não há identidade: entra, e a correção é
        // feita no mapa com as ferramentas de curadoria.
        $semIdentidade = array_values(array_filter($linhas,
            fn ($l) => $l['quadra'] === null || $l['numero_lote'] === null));

        // Repetidos DENTRO do arquivo: o índice único recusaria o segundo.
        $contagem = [];
        foreach ($linhas as $l) {
            if ($l['quadra'] !== null && $l['numero_lote'] !== null) {
                $k = $l['quadra'] . '|' . $l['numero_lote'];
                $contagem[$k] = ($contagem[$k] ?? 0) + 1;
            }
        }
        $repetidos = [];
        foreach ($contagem as $k => $n) {
            if ($n > 1) {
                [$q, $lt] = explode('|', $k, 2);
                $repetidos[] = ['quadra' => $q, 'lote' => $lt, 'vezes' => $n];
            }
        }
        // Repetido NÃO impede mais o carregamento: os lotes repetidos entram
        // SEM número (o índice único não aceitaria dois iguais, e escolher um
        // deles aqui seria chute), e a ficha da importação os lista para o
        // curador decidir no mapa qual é o certo — ver gravar() e
        // pendenciasDoDesenho().

        // Lotes que JÁ EXISTEM ativos na base, pela chave de identidade — a
        // coluna gerada que o índice único usa.
        $conflitos = $this->conflitos($linhas);
        // Na etapa com "só os novos", o que já existe fica de fora e os
        // conflitos entram sem número: não barram.
        if ($conflitos['total'] > 0 && ! ($etapa && ($revisao || ! empty($etapa['so_novos'])))) {
            $impedimentos[] = $conflitos['total'] . ' lote(s) do arquivo já existem na base. '
                . 'Pela tela só se importa lote novo; reconciliar bairro já carregado é pelo comando gis:importar-lotes.';
        }

        $hash = hash_file('sha256', $caminho);
        $mesmoArquivo = ImportacaoLote::where(fn ($q) => $q->where('arquivo_hash', $hash)
                ->orWhereJsonContains('conferencia->arquivos_somados', [['hash' => $hash]]))
            ->whereIn('status', ['rascunho', 'revisao', 'publicada'])->first();
        if ($mesmoArquivo) {
            $impedimentos[] = $mesmoArquivo->emRascunho()
                ? "Este mesmo arquivo já está carregado como rascunho por {$mesmoArquivo->usuario?->name}. "
                  . 'Continue aquele rascunho, ou descarte-o antes de carregar de novo.'
                : "Este mesmo arquivo já foi importado (importação nº {$mesmoArquivo->id}).";
        }

        // ETAPA com o bairro já em importação (25/12/2026): os lotes SOMAM na
        // importação aberta, em rascunho ou salva, em vez de esperar que ela
        // seja publicada. Continua havendo uma só aberta por bairro — é nela
        // que entra o lote desenhado à mão (emRevisaoNoBairro).
        $somaEm = null;
        if ($bairro) {
            $aberta = ImportacaoLote::where('bairro', $bairro)->whereIn('status', ['rascunho', 'revisao'])->first();
            if ($aberta && ! $mesmoArquivo) {
                $motivo = $etapa && ! $revisao
                    ? $this->porQueNaoSoma($aberta, $atoDaEtapa['id'] ?? null, auth()->user())
                    : ($aberta->emRascunho()
                        ? "O bairro {$bairro} já tem um rascunho de importação carregado por {$aberta->usuario?->name}. "
                        : "O bairro {$bairro} já tem a importação nº {$aberta->id} salva e não publicada. ")
                      . ($revisao ? 'Publique ou descarte aquela antes de enviar a revisão — ou, para somar os lotes deste arquivo aos de lá, '
                              . 'escolha "Uma etapa ou ampliação de um bairro que já existe".'
                          : 'Para somar os lotes deste arquivo aos de lá, escolha "Uma etapa ou ampliação de um bairro que já existe".');
                if ($motivo) {
                    $impedimentos[] = $motivo;
                } else {
                    $somaEm = ['id' => $aberta->id, 'status' => $aberta->status, 'arquivo' => $aberta->arquivo_nome,
                        'lotes' => DB::table('lotes')->where('importacao_id', $aberta->id)->where('situacao', 'ativo')->count()];
                }
            }
        }

        if ($indice = $this->problemaNoIndice()) {
            $impedimentos[] = $indice;
        }

        return [
            'arquivo'        => $nome,
            'hash'           => $hash,
            'bairro'         => $bairro,
            'feicoes'        => $lido['feicoes'],
            'lidos'          => count($linhas),
            'ignoradas'      => $lido['ignoradas'],
            'sem_quadra'     => count($semIdentidade),
            'sem_quadra_amostra' => array_map(fn ($l) => [
                'quadra' => $l['quadra'], 'lote' => $l['numero_lote'],
            ], array_slice($semIdentidade, 0, self::AMOSTRA)),
            'repetidos'      => array_slice($repetidos, 0, self::AMOSTRA),
            'repetidos_total' => count($repetidos),
            'conflitos'      => $conflitos['amostra'],
            'conflitos_total' => $conflitos['total'],
            // Informativo: o bairro já tem lotes, mas nenhum destes colide.
            'lotes_do_bairro_na_base' => $bairro
                ? DB::table('lotes')->where('bairro', $bairro)->where('situacao', 'ativo')->count()
                : 0,
            // A que bairro do cadastro o nome do arquivo está ligado — e, se
            // a nenhum, a lista para ligar já no carregamento.
            'vinculo'        => $bairro ? app(VinculoDoBairro::class)->situacao($bairro) : null,
            'etapa'          => $etapa && $revisao ? [
                'modo'            => 'revisao',
                'de'              => $bairro,
                'nome_no_arquivo' => $lido['nome_no_arquivo'] ?? [],
                'grupos'          => $grupos,
                'ato'             => $atoDaEtapa ? ['id' => $atoDaEtapa['id'], 'ato' => $atoDaEtapa['ato'], 'rotulo' => $atoDaEtapa['rotulo']] : null,
                'contagem'        => $comparacao['contagem'] ?? null,
                'avisos'          => $comparacao['avisos'] ?? null,
                'quadras'         => $comparacao['quadras'] ?? [],
                // As mudanças, sem as geometrias: a tela lista; a gravação usa as completas.
                'mudancas'        => self::semGeometria(array_slice($comparacao['operacoes'] ?? [], 0, 400)),
                'duvidosos'       => array_slice($comparacao['duvidosos'] ?? [], 0, self::AMOSTRA),
                'desenho'         => $comparacao['desenho'] ?? null,
                '_tipos'          => $comparacao['tipos'] ?? [],
                '_operacoes'      => $comparacao['operacoes'] ?? [],
                '_duvidosos'      => $comparacao['duvidosos'] ?? [],
            ] : ($etapa ? [
                'modo'            => 'etapa',
                'de'              => $bairro,
                'nome_no_arquivo' => $lido['nome_no_arquivo'] ?? [],
                'so_novos'        => ! empty($etapa['so_novos']),
                'ato'             => $atoDaEtapa ? ['id' => $atoDaEtapa['id'], 'ato' => $atoDaEtapa['ato'], 'rotulo' => $atoDaEtapa['rotulo']] : null,
                'contagem'        => $comparacao['contagem'] ?? null,
                'numero'          => array_slice($comparacao['numero'] ?? [], 0, self::AMOSTRA),
                'sobre'           => array_slice($comparacao['sobre'] ?? [], 0, self::AMOSTRA),
                'quadras_novas'   => $comparacao ? $this->quadrasDosNovos($linhas, $comparacao['tipos']) : [],
                'desenho'         => $comparacao['desenho'] ?? null,
                // Internos (o controlador tira antes de responder): a gravação usa.
                '_tipos'          => $comparacao['tipos'] ?? [],
                '_numero'         => $comparacao['numero'] ?? [],
                '_sobre'          => $comparacao['sobre'] ?? [],
            ] : null),
            // O bairro do arquivo já tem lotes: é etapa dele. Vai junto da
            // leitura para a tela não depender da lista de bairros (25/12/2026).
            'etapa_sugerida' => ! $etapa && $bairro && DB::table('lotes')->where('bairro', $bairro)
                ->where('situacao', 'ativo')->exists() ? $bairro : null,
            // A importação aberta do bairro em que os lotes desta etapa entram.
            'soma_em'        => $somaEm,
            'impedimentos'   => $impedimentos,
            'pode_gravar'    => $impedimentos === [],
        ];
    }

    /** Por que uma etapa não pode somar na importação aberta do bairro (null = pode). */
    private function porQueNaoSoma(ImportacaoLote $aberta, ?int $atoId, ?User $autor): ?string
    {
        if ($autor && ! $aberta->visivelPara($autor)) {
            return "O bairro {$aberta->bairro} já tem um rascunho de importação carregado por {$aberta->usuario?->name}, "
                . 'que ainda não foi salvo. Depois de salvo, esta etapa pode somar nele.';
        }
        $etapa = $aberta->conferencia['etapa'] ?? null;
        if (($etapa['modo'] ?? null) === 'revisao') {
            return "O bairro {$aberta->bairro} tem uma revisão aberta, e etapa não se soma a revisão. Publique ou descarte a revisão antes.";
        }
        // Na publicação, as quadras da importação recebem UM decreto só.
        if ((int) ($etapa['ato_id'] ?? 0) !== (int) $atoId) {
            return 'O decreto escolhido é diferente do da importação aberta deste bairro'
                . (! empty($etapa['ato']['ato']) ? " ({$etapa['ato']['ato']})" : ' (sem decreto)')
                . '. Escolha o mesmo, ou publique aquela antes de enviar esta etapa.';
        }

        return null;
    }

    /**
     * Carrega os lotes como RASCUNHO: existem na base, mas só quem carregou os
     * vê, e a importação ainda não vale — ver salvar() e descartar().
     *
     * Etapa de bairro com importação aberta: os lotes somam nela, e a situação
     * dela não muda (`soma_em`, em conferirArquivo).
     */
    public function gravar(string $caminho, string $nome, User $autor, ?int $cadastroBairroId = null, ?array $etapa = null): ImportacaoLote
    {
        $conf = $this->conferirArquivo($caminho, $nome, $etapa);
        if (! $conf['pode_gravar']) {
            throw new RuntimeException(implode(' ', $conf['impedimentos']));
        }

        $lido = $this->lerArquivo($caminho, $nome);
        $et = $conf['etapa'];
        if ($et) {
            $lido = $this->comoEtapaDe($lido, $et['de']);
        }
        $linhas = $lido['linhas'];

        // ETAPA: o que já existe fica de fora; o que conflita (mesmo número
        // com outro desenho, ou sobreposto a outro lote) entra SEM número e
        // vai para as pendências, como o repetido.
        $conflitoDaEtapa = [];
        if ($et && $et['modo'] === 'revisao') {
            // REVISÃO: no rascunho só entra o que é novo (com número) e o
            // duvidoso (sem número, nas pendências). O que muda no mapa fica
            // guardado e só vale na publicação (RevisaoDoBairro::aplicar).
            foreach ($et['_duvidosos'] as $d) {
                $conflitoDaEtapa[$d['indice']] = ['tipo' => 'duvidoso', 'detalhe' => $d['detalhe'], 'outro_id' => $d['outro_id']];
            }
            $tipos = $et['_tipos'];
            $comNovos = in_array('novo', $et['grupos'], true);
            foreach ($linhas as $i => &$l) {
                $l['_etapa'] = $conflitoDaEtapa[$i] ?? null;
                $t = $tipos[$i] ?? 'novo';
                $l['_fora'] = ! ($t === 'duvidoso' || ($t === 'novo' && $comNovos));
            }
            unset($l);
            $linhas = array_values(array_filter($linhas, fn ($l) => ! $l['_fora']));
            $conf['revisao_operacoes'] = array_values(array_filter($et['_operacoes'],
                fn ($o) => in_array($o['grupo'], $et['grupos'], true)));
            $conf['etapa'] = collect($et)->except(['_tipos', '_operacoes', '_duvidosos', 'desenho', 'duvidosos', 'mudancas'])->all()
                + ['ato_id' => $et['ato']['id'] ?? null, 'mudancas' => self::semGeometria($conf['revisao_operacoes'])];
        } elseif ($et) {
            foreach ($et['_numero'] as $n) {
                $conflitoDaEtapa[$n['indice']] = ['tipo' => 'numero',
                    'detalhe' => "Q {$n['quadra']} · L {$n['lote']} já existe com outro desenho ({$n['iguais']}% em comum)",
                    'outro_id' => $n['lote_id']];
            }
            foreach ($et['_sobre'] as $s) {
                $conflitoDaEtapa[$s['indice']] = ['tipo' => 'sobre',
                    'detalhe' => "cobre {$s['porcento']}% do Q " . ($s['cobre_quadra'] ?? '—') . ' · L ' . ($s['cobre_lote'] ?? '—')
                        . ($s['cobre_bairro'] !== $et['de'] ? " ({$s['cobre_bairro']})" : ''),
                    'outro_id' => $s['cobre_id']];
            }
            $tipos = $et['_tipos'];
            foreach ($linhas as $i => &$l) {
                $l['_etapa'] = $conflitoDaEtapa[$i] ?? null;
                $l['_fora'] = ($tipos[$i] ?? 'novo') === 'existe';
            }
            unset($l);
            $linhas = array_values(array_filter($linhas, fn ($l) => ! $l['_fora']));
            $conf['etapa'] = collect($et)->except(['_tipos', '_numero', '_sobre', 'desenho', 'numero', 'sobre'])->all()
                + ['ato_id' => $et['ato']['id'] ?? null];
        }

        return DB::transaction(function () use ($conf, $linhas, $autor, $cadastroBairroId) {
            $soma = $conf['soma_em'] ? ImportacaoLote::lockForUpdate()->find($conf['soma_em']['id']) : null;
            if ($conf['soma_em'] && (! $soma?->emAndamento() || ! $soma->visivelPara($autor))) {
                throw new RuntimeException('A importação aberta deste bairro mudou de situação agora há pouco. Leia o arquivo de novo.');
            }
            $imp = $soma ?? ImportacaoLote::create([
                'bairro'       => $conf['bairro'],
                'arquivo_nome' => $conf['arquivo'],
                'arquivo_hash' => $conf['hash'],
                'user_id'      => $autor->id,
                'status'       => 'rascunho',
                'total_lotes'  => count($linhas),
                'conferencia'  => collect($conf)->except(['hash', 'impedimentos', 'pode_gravar', 'vinculo', 'soma_em', 'etapa_sugerida'])->all(),
            ]);
            // Daqui para a frente, id maior que este é lote deste arquivo.
            $ultimoAntes = (int) DB::table('lotes')->max('id');

            // Os conflitos da etapa: um a um, sem número, anotados.
            $conflitosEtapa = [];
            foreach (array_filter($linhas, fn ($l) => ! empty($l['_etapa'])) as $l) {
                DB::insert(
                    'INSERT INTO lotes (bairro, quadra, numero_lote, chave, area_gis_m2, fonte, geom,
                                        origem, importacao_id, em_revisao, created_at, updated_at)
                     VALUES (?, ?, NULL, ?, ?, ?, ST_GeomFromGeoJSON(?, 1, 4326), ?, ?, 1, ?, ?)',
                    [$l['bairro'], $l['quadra'], $l['chave'], $l['area_gis_m2'], $l['fonte'], $l['geojson'],
                     'importacao', $imp->id, $l['ts'], $l['ts']]
                );
                $conflitosEtapa[] = ['lote_id' => (int) DB::getPdo()->lastInsertId(), 'quadra' => $l['quadra'],
                    'lote' => $l['numero_lote'], 'tipo' => $l['_etapa']['tipo'], 'detalhe' => $l['_etapa']['detalhe'],
                    'outro_id' => $l['_etapa']['outro_id']];
            }
            $linhas = array_values(array_filter($linhas, fn ($l) => empty($l['_etapa'])));

            // Quadra+lote que aparece mais de uma vez no arquivo: esses lotes
            // entram um a um, SEM número, e o id de cada um fica anotado na
            // importação com o número que tinham — é a lista que a ficha
            // mostra para o curador escolher, no mapa, qual é o certo.
            $vezes = [];
            foreach ($linhas as $l) {
                if ($l['quadra'] !== null && $l['numero_lote'] !== null) {
                    $k = $l['quadra'] . '|' . $l['numero_lote'];
                    $vezes[$k] = ($vezes[$k] ?? 0) + 1;
                }
            }
            $ehRepetida = fn (array $l) => $l['quadra'] !== null && $l['numero_lote'] !== null
                && $vezes[$l['quadra'] . '|' . $l['numero_lote']] > 1;
            $repetidas = array_values(array_filter($linhas, $ehRepetida));
            $linhas = array_values(array_filter($linhas, fn (array $l) => ! $ehRepetida($l)));

            $repetidosLotes = [];
            foreach ($repetidas as $l) {
                DB::insert(
                    'INSERT INTO lotes (bairro, quadra, numero_lote, chave, area_gis_m2, fonte, geom,
                                        origem, importacao_id, em_revisao, created_at, updated_at)
                     VALUES (?, ?, NULL, ?, ?, ?, ST_GeomFromGeoJSON(?, 1, 4326), ?, ?, 1, ?, ?)',
                    [$l['bairro'], $l['quadra'], $l['chave'], $l['area_gis_m2'], $l['fonte'], $l['geojson'],
                     'importacao', $imp->id, $l['ts'], $l['ts']]
                );
                $repetidosLotes[] = ['lote_id' => (int) DB::getPdo()->lastInsertId(),
                    'quadra' => $l['quadra'], 'lote' => $l['numero_lote']];
            }

            foreach (array_chunk($linhas, self::LOTE_INSERCAO) as $bloco) {
                $valores = [];
                $params  = [];
                foreach ($bloco as $l) {
                    $valores[] = '(?, ?, ?, ?, ?, ?, ST_GeomFromGeoJSON(?, 1, 4326), ?, ?, 1, ?, ?)';
                    array_push($params,
                        $l['bairro'], $l['quadra'], $l['numero_lote'], $l['chave'],
                        $l['area_gis_m2'], $l['fonte'], $l['geojson'], 'importacao', $imp->id,
                        $l['ts'], $l['ts']);
                }
                // INSERT puro, sem ON DUPLICATE: a conferência já provou que
                // nenhum destes existe. Se um aparecer entre a conferência e
                // aqui, o índice recusa e a transação desfaz tudo — que é o
                // certo, em vez de sobrescrever em silêncio.
                DB::insert(
                    'INSERT INTO lotes (bairro, quadra, numero_lote, chave, area_gis_m2, fonte, geom,
                                        origem, importacao_id, em_revisao, created_at, updated_at) VALUES '
                    . implode(',', $valores),
                    $params
                );
            }

            // A mesma conferência de LoteRepository::diagnostico, só sobre o
            // que ACABOU de entrar: um defeito antigo de outro bairro não
            // pode barrar esta importação, nem este passar escondido por ele.
            // Vale também ao SOMAR numa importação aberta (27/12/2026): um lote
            // antigo do Parque das Águas com a linha se cruzando recusava um
            // arquivo perfeito, e a mensagem culpava o arquivo.
            $d = DB::selectOne('SELECT SUM(ST_SRID(geom) <> 4326) AS srid_errado,
                                       SUM(NOT ST_IsValid(geom))  AS geometria_invalida
                                  FROM lotes WHERE importacao_id = ? AND id > ?', [$imp->id, $ultimoAntes]);
            // SRID errado continua barrando: é o arquivo inteiro no sistema de
            // coordenadas errado, e não há o que corrigir lote a lote.
            if ((int) $d->srid_errado > 0) {
                throw new RuntimeException("O arquivo tem {$d->srid_errado} lote(s) fora de EPSG:4326. "
                    . 'Converta o desenho para EPSG:4326 e envie de novo. Nada foi gravado.');
            }
            // CONTORNO INVÁLIDO (linha que se cruza) NÃO barra mais: um lote
            // torto não pode segurar um bairro inteiro. Ele entra no rascunho,
            // a ficha o lista (pendenciasDoDesenho) e o curador conserta com
            // Editar lote ou exclui e redesenha. Quem garante que não passa
            // adiante é salvar(), que recusa rascunho com geometria inválida.

            if ($soma) {
                $tortos = (int) $d->geometria_invalida === 0 ? [] : DB::table('lotes')->where('importacao_id', $imp->id)
                    ->where('id', '>', $ultimoAntes)->whereRaw('NOT ST_IsValid(geom)')->orderBy('id')->get(['quadra', 'numero_lote'])
                    ->map(fn ($l) => 'Q ' . ($l->quadra ?? '—') . ' · L ' . ($l->numero_lote ?? '—'))->all();
                $this->somarNaAberta($imp, $conf, $autor, $repetidosLotes, $conflitosEtapa, $tortos);
            } else {
                $imp->update(['conferencia' => ($imp->conferencia ?? []) + [
                    'repetidos_lotes'    => $repetidosLotes,
                    'conflitos_etapa'    => $conflitosEtapa,
                    'geometria_invalida' => (int) $d->geometria_invalida,
                ]]);
            }

            // Escolhido na leitura do arquivo. Se a ligação for recusada, o
            // carregamento inteiro volta — melhor do que um rascunho que não
            // é o que a pessoa pediu.
            if ($cadastroBairroId) {
                app(VinculoDoBairro::class)->vincular($imp->bairro, $cadastroBairroId, $imp->id);
            }

            // Sem trilha: rascunho ainda não é importação. O registro nasce
            // em salvar().
            return $imp;
        });
    }

    /**
     * O registro da importação aberta depois que uma etapa somou nela: o total,
     * as pendências das duas e o arquivo que entrou. A conferência com o
     * cadastro fica vencida sozinha (mudouDepoisDaConferencia).
     *
     * @param  list<string>  $tortos  os lotes DESTE arquivo com contorno inválido, "Q 1 · L 2"
     */
    private function somarNaAberta(ImportacaoLote $imp, array $conf, User $autor, array $repetidos, array $conflitos, array $tortos): void
    {
        // Só salvar() barra contorno inválido, e a importação salva já passou por ele.
        if ($imp->emRevisao() && $tortos) {
            throw new RuntimeException(count($tortos) . ' lote(s) deste arquivo têm contorno inválido ('
                . implode(', ', array_slice($tortos, 0, 5)) . (count($tortos) > 5 ? '…' : '')
                . "), e a importação nº {$imp->id} já está salva. Corrija o desenho e envie de novo. Nada foi gravado.");
        }
        $antes = (int) $imp->total_lotes;
        $total = DB::table('lotes')->where('importacao_id', $imp->id)->where('situacao', 'ativo')->count();
        $entraram = $conf['etapa']['contagem'];
        $entraram = $entraram['novo'] + $entraram['numero'] + $entraram['sobre'];
        $c = $imp->conferencia ?? [];
        $c['repetidos_lotes']    = array_merge($c['repetidos_lotes'] ?? [], $repetidos);
        $c['conflitos_etapa']    = array_merge($c['conflitos_etapa'] ?? [], $conflitos);
        $c['geometria_invalida'] = (int) ($c['geometria_invalida'] ?? 0) + count($tortos);
        $c['arquivos_somados']   = array_merge($c['arquivos_somados'] ?? [], [[
            'arquivo' => $conf['arquivo'], 'hash' => $conf['hash'], 'lotes' => $entraram,
            'ja_existiam' => (int) $conf['etapa']['contagem']['existe'],
            'por' => $autor->name, 'em' => now()->format('d/m/Y H:i'),
        ]]);
        $imp->update([
            'conferencia'  => $c,
            'total_lotes'  => $total,
            'arquivo_nome' => mb_substr($imp->arquivo_nome . ' + ' . $conf['arquivo'], 0, 200),
        ]);
        // Rascunho não tem trilha; a importação salva já tem.
        if ($imp->emRevisao()) {
            $this->auditar('somou etapa', $imp, ['lotes' => $antes],
                ['lotes' => $total, 'arquivo' => $conf['arquivo'], 'entraram' => $entraram]);
        }
    }

    /**
     * O que o DESENHO desta importação ainda deve, lido da base AGORA: os lotes
     * de contorno inválido e os que vieram com número repetido e continuam sem
     * número. Cada item traz o id do lote, para a ficha levar o curador até
     * ele no mapa. O que já foi corrigido ou excluído sai da lista sozinho.
     *
     * @return array{invalidos: list<array<string,mixed>>, repetidos: list<array<string,mixed>>}
     */
    public function pendenciasDoDesenho(ImportacaoLote $imp): array
    {
        $invalidos = DB::select('SELECT id, quadra, numero_lote FROM lotes
                                  WHERE importacao_id = ? AND situacao = "ativo" AND NOT ST_IsValid(geom)
                                  ORDER BY ' . \App\Support\NumeroDoLote::ORDEM . ' LIMIT 200', [$imp->id]);

        $anotados = collect($imp->conferencia['repetidos_lotes'] ?? []);
        $semNumero = $anotados->isEmpty() ? collect() : DB::table('lotes')
            ->whereIn('id', $anotados->pluck('lote_id'))->where('importacao_id', $imp->id)
            ->where('situacao', 'ativo')->whereNull('numero_lote')->pluck('id')->flip();

        // Os conflitos da etapa: saem da lista quando o lote ganha número ou é excluído.
        $daEtapa = collect($imp->conferencia['conflitos_etapa'] ?? []);
        $etapaAberta = $daEtapa->isEmpty() ? collect() : DB::table('lotes')
            ->whereIn('id', $daEtapa->pluck('lote_id'))->where('importacao_id', $imp->id)
            ->where('situacao', 'ativo')->whereNull('numero_lote')->pluck('id')->flip();

        return [
            'invalidos' => array_map(fn ($l) => ['lote_id' => (int) $l->id, 'quadra' => $l->quadra,
                'lote' => $l->numero_lote], $invalidos),
            'repetidos' => $anotados->filter(fn ($r) => $semNumero->has($r['lote_id']))->values()->all(),
            'etapa'     => $daEtapa->filter(fn ($r) => $etapaAberta->has($r['lote_id']))->values()->all(),
        ];
    }

    /**
     * O rascunho passa a VALER: vira importação em revisão, entra na trilha e
     * na lista de todos os curadores. Daqui em diante, conferência, publicação
     * e exclusão seguem registradas.
     */
    public function salvar(ImportacaoLote $imp, User $autor): void
    {
        if (! $imp->emRascunho()) {
            throw new RuntimeException('Esta importação já foi salva.');
        }

        // A pré-curadoria pode ter mexido nos desenhos: a mesma conferência
        // do carregamento, sobre o que está na base agora.
        $ruins = (int) DB::scalar('SELECT COUNT(*) FROM lotes WHERE importacao_id = ? AND situacao = "ativo"
                                     AND (NOT ST_IsValid(geom) OR ST_SRID(geom) <> 4326)', [$imp->id]);
        if ($ruins > 0) {
            throw new RuntimeException("{$ruins} lote(s) do rascunho têm contorno inválido — estão em \"Pendências do desenho\", "
                . 'na ficha da importação. Edite ou exclua cada um na pré-curadoria antes de salvar.');
        }
        $ativos = DB::table('lotes')->where('importacao_id', $imp->id)->where('situacao', 'ativo')->count();
        if ($ativos === 0 && empty($imp->conferencia['revisao_operacoes'])) {
            throw new RuntimeException('O rascunho não tem nenhum lote. Descarte-o em vez de salvar.');
        }

        DB::transaction(function () use ($imp, $autor, $ativos) {
            $ajustes = DB::table('auditoria')->where('importacao_id', $imp->id)
                ->where('tabela', 'lotes_em_revisao')->count();
            $imp->update([
                'status'      => 'revisao',
                'total_lotes' => $ativos,
                'salvo_por'   => $autor->id,
                'salvo_em'    => now(),
            ]);
            $this->auditar('importou', $imp, null, [
                'bairro' => $imp->bairro, 'arquivo' => $imp->arquivo_nome, 'lotes' => $ativos,
                'ajustes_pre_curadoria' => $ajustes,
                'conferido' => (bool) $imp->conferido_em,
            ]);
        });
    }

    /**
     * Desfaz o rascunho por inteiro, SEM registro: lotes, atos internos, os
     * ajustes da pré-curadoria e o próprio registro da importação. Ele nunca
     * valeu — não há o que guardar.
     */
    public function descartar(ImportacaoLote $imp): int
    {
        if (! $imp->emRascunho()) {
            throw new RuntimeException('Só se descarta rascunho. Importação salva se exclui, com motivo.');
        }
        // Lote em rascunho só o autor vê, mas a regra é a mesma da exclusão:
        // nada que prenda o lote ao resto do sistema some junto.
        if ($v = $this->vinculos($imp)) {
            throw new RuntimeException('Há lotes do rascunho com vínculos ('
                . implode(', ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys($v), $v))
                . '). Nada foi descartado.');
        }

        return DB::transaction(function () use ($imp) {
            $ids = DB::table('lotes')->where('importacao_id', $imp->id)->pluck('id');

            // Lote apagado DURANTE a pré-curadoria já saiu de `lotes`, mas a
            // cópia em lotes_apagados ficaria órfã — e restaurável, como se
            // tivesse sido de todos. Ela é achada pelo registro da pré-curadoria.
            $apagadosNoRascunho = DB::table('auditoria')->where('importacao_id', $imp->id)
                ->where('tabela', 'lotes_em_revisao')->pluck('registro_id');
            if (Schema::hasTable('lotes_apagados')) {
                DB::table('lotes_apagados')->whereIn('lote_id', $apagadosNoRascunho->merge($ids)->unique())->delete();
            }

            $internos = DB::table('lote_ato_lotes')->whereIn('lote_id',
                DB::table('lotes')->where('importacao_id', $imp->id)->select('id'))->distinct()->pluck('ato_id');
            DB::table('lote_atos')->whereIn('id', $internos)->delete();

            $bairros = DB::table('lotes')->where('importacao_id', $imp->id)->distinct()->pluck('bairro')->all();
            $n = DB::table('lotes')->where('importacao_id', $imp->id)->delete();
            $this->largarDerivadosDeBairroVazio($bairros);
            DB::table('auditoria')->where('importacao_id', $imp->id)->delete();
            DB::table('auditoria')->where('tabela', 'importacoes_lotes')->where('registro_id', $imp->id)->delete();
            $imp->delete();

            return $n;
        });
    }

    /**
     * O que prende os lotes desta importação ao resto do sistema.
     *
     * É a mesma checagem que o `--substituir` do comando sempre fez antes de
     * apagar — vistoria, documento, obra e sucessão —, somada ao que veio
     * depois dele: protocolo, ordem de serviço e ficha do BCI.
     *
     * @return array<string,int>
     */
    public function vinculos(ImportacaoLote $imp): array
    {
        $ids = fn () => DB::table('lotes')->where('importacao_id', $imp->id)->select('id');
        $conta = fn (string $tabela) => Schema::hasTable($tabela)
            ? DB::table($tabela)->whereIn('lote_id', $ids())->count()
            : 0;

        return array_filter([
            'vistorias'      => $conta('vistorias'),
            'documentos'     => $conta('documentos'),
            'protocolos'     => $conta('protocolos'),
            'ordens_servico' => $conta('ordens_servico'),
            'obras'          => $conta('obras'),
            // Só a sucessão que SAI da importação prende: desmembrar ou
            // unificar lotes do próprio bairro em revisão é pré-curadoria, e
            // some junto com ele.
            'sucessao'       => DB::table('lote_ato_lotes')->whereIn('lote_id', $ids())
                ->whereIn('ato_id', $this->atosExternos($imp))->count(),
        ]);
    }

    /**
     * Atos de sucessão (lote_atos) que envolvem algum lote FORA desta
     * importação. Os demais são internos — nasceram na pré-curadoria.
     */
    private function atosExternos(ImportacaoLote $imp)
    {
        return DB::table('lote_ato_lotes as al')
            ->join('lotes as l', 'l.id', '=', 'al.lote_id')
            ->where(fn ($q) => $q->whereNull('l.importacao_id')->orWhere('l.importacao_id', '<>', $imp->id))
            ->select('al.ato_id');
    }

    /**
     * Libera os lotes a todos.
     *
     * A conferência com o cadastro tem de estar FEITA e EM DIA: publicar sobre
     * uma conferência antiga seria publicar sobre um retrato que já não é o
     * bairro. Havendo divergência, só com justificativa — que fica gravada.
     */
    public function publicar(ImportacaoLote $imp, User $admin, ?string $justificativa): void
    {
        if (! $imp->emRevisao()) {
            throw new RuntimeException('Só se publica importação salva e ainda não publicada.');
        }
        if (! $imp->conferido_em) {
            throw new RuntimeException('Confira a importação com o cadastro da prefeitura antes de publicar.');
        }
        if ($this->mudouDepoisDaConferencia($imp)) {
            throw new RuntimeException('Houve alteração nos lotes depois da última conferência. Confira de novo antes de publicar.');
        }

        $divergencias = (int) ($imp->conferencia_cadastro['total_divergencias'] ?? 0);
        $justificativa = trim((string) $justificativa);
        if ($divergencias > 0 && mb_strlen($justificativa) < 20) {
            throw new RuntimeException("A conferência encontrou {$divergencias} divergência(s). "
                . 'Corrija-as, ou escreva uma justificativa (mínimo de 20 caracteres) para publicar mesmo assim.');
        }

        DB::transaction(function () use ($imp, $admin, $justificativa, $divergencias) {
            DB::table('lotes')->where('importacao_id', $imp->id)->update(['em_revisao' => false]);
            // A conferência da importação passa a ser a do bairro (quando é mais
            // nova): é dela que saem os alertas de lote desatualizado no mapa.
            $linhaAtual = DB::table('conferencias_bairro')->where('bairro', $imp->bairro)->first(['conferido_em', 'resultado']);
            $atual = $linhaAtual?->conferido_em;
            if ($imp->conferencia_cadastro && (! $atual || strtotime($atual) < strtotime((string) $imp->conferido_em))) {
                // ETAPA (21/11/2026): a conferência da importação só fala dos
                // lotes DELA. Sozinha, ela apagaria do mapa os alertas dos lotes
                // de antes: as listas deles continuam, somadas.
                $resultado = self::somarConferencia($imp->conferencia_cadastro,
                    $linhaAtual ? json_decode((string) $linhaAtual->resultado, true) : null, $imp->id);
                DB::table('conferencias_bairro')->updateOrInsert(['bairro' => $imp->bairro], [
                    'codigo_bairro' => $imp->conferencia_cadastro['codigo_bairro'] ?? null,
                    'resultado'     => json_encode($resultado, JSON_UNESCAPED_UNICODE),
                    'user_id'       => $admin->id,
                    'conferido_em'  => $imp->conferido_em,
                    'updated_at'    => now(),
                    'created_at'    => now(),
                ]);
            }
            $imp->update([
                'status'        => 'publicada',
                'publicado_por' => $admin->id,
                'publicado_em'  => now(),
                'justificativa_publicacao' => $justificativa !== '' ? $justificativa : null,
            ]);
            // ETAPA: as quadras só desta importação ficam com o decreto escolhido.
            $etapa = $imp->conferencia['etapa'] ?? null;
            $quadras = null;
            if ($etapa && ($etapa['modo'] ?? 'etapa') !== 'revisao') {
                $quadras = app(\App\Cadastro\EtapaDoBairro::class)->marcarQuadras($imp, $etapa['ato_id'] ?? null);
                $imp->update(['conferencia' => array_merge($imp->conferencia, ['etapa' => $etapa + ['quadras' => $quadras]])]);
            }

            $this->auditar('publicou', $imp, ['status' => 'revisao'], [
                'status' => 'publicada', 'divergencias' => $divergencias,
                'justificativa' => $justificativa !== '' ? $justificativa : null,
            ] + ($quadras ? ['quadras_do_decreto' => $quadras['marcadas'], 'quadras_mistas' => $quadras['mistas']] : []));
        });

        // REVISÃO: as mudanças guardadas passam agora, uma a uma, pelas
        // ferramentas de sempre (cada uma na sua transação, com a trilha dela).
        $imp->refresh();
        $etapa = $imp->conferencia['etapa'] ?? null;
        if ($etapa && ($etapa['modo'] ?? null) === 'revisao') {
            $rev = app(\App\Cadastro\RevisaoDoBairro::class);
            $resultado = $rev->aplicar($imp);
            $marcadas = $rev->marcarQuadras($imp, $etapa['ato_id'] ?? null, $etapa['quadras'] ?? []);
            $imp->update(['conferencia' => array_merge($imp->conferencia, [
                'etapa' => $etapa + ['resultado' => [
                    'aplicadas' => count($resultado['aplicadas']), 'falhas' => $resultado['falhas'], 'quadras_marcadas' => $marcadas,
                ]],
            ])]);
            $this->auditar('revisou', $imp, null, [
                'bairro' => $imp->bairro, 'aplicadas' => $resultado['aplicadas'], 'falhas' => $resultado['falhas'],
                'quadras_do_decreto' => $marcadas,
            ]);
        }

        // Publicado, o bairro passa a valer: a inscrição dos lotes fica gravada.
        (new InscricoesGravadas())->gravar(
            DB::table('lotes')->where('importacao_id', $imp->id)->distinct()->pluck('bairro')->all()
        );
    }

    /**
     * A conferência da importação somada à do bairro: as divergências dos
     * lotes que NÃO são desta importação (e continuam ativos) seguem da
     * conferência anterior. `sem_lote` olha o bairro inteiro e vem da nova.
     *
     * @param  array<string,mixed>       $nova
     * @param  array<string,mixed>|null  $anterior
     * @return array<string,mixed>
     */
    public static function somarConferencia(array $nova, ?array $anterior, int $importacaoId): array
    {
        if (! $anterior) {
            return $nova;
        }
        $listas = ['nao_encontrados', 'inativos', 'sem_inscricao', 'area_diferente'];
        $ids = [];
        foreach ($listas as $t) {
            foreach ($anterior[$t] ?? [] as $l) {
                if (! empty($l['lote_id'])) {
                    $ids[] = (int) $l['lote_id'];
                }
            }
        }
        if (! $ids) {
            return $nova;
        }
        // Só os de outras importações, ainda ativos.
        $vivos = DB::table('lotes')->whereIn('id', array_unique($ids))->where('situacao', 'ativo')
            ->where(fn ($q) => $q->whereNull('importacao_id')->orWhere('importacao_id', '<>', $importacaoId))
            ->pluck('id')->flip();
        $somados = 0;
        foreach ($listas as $t) {
            $jaTem = collect($nova[$t] ?? [])->pluck('lote_id')->filter()->map(fn ($x) => (int) $x)->flip();
            foreach ($anterior[$t] ?? [] as $l) {
                $id = (int) ($l['lote_id'] ?? 0);
                if ($id && $vivos->has($id) && ! $jaTem->has($id)) {
                    $nova[$t][] = $l;
                    $somados++;
                }
            }
        }
        $nova['total_divergencias'] = (int) ($nova['total_divergencias'] ?? 0) + $somados;
        $nova['lotes_conferidos'] = (int) ($nova['lotes_conferidos'] ?? 0) + (int) ($anterior['lotes_conferidos'] ?? 0);
        $nova['somada_a_anterior'] = $somados;

        return $nova;
    }

    /**
     * Apaga os lotes da importação SALVA e ainda não publicada, desde que
     * nenhum deles tenha vínculo.
     *
     * Só a salva, por decisão do usuário: o rascunho se descarta (nunca
     * valeu), e a publicada já é o cadastro de todos — a partir dali os lotes
     * mudam pelas ferramentas da curadoria, com histórico, e não somem em bloco.
     *
     * O desenho de cada lote vai antes para `lotes_apagados`, como em qualquer
     * exclusão do cadastro (ver LotesApagados): apagar sem guardar a geometria
     * é a única operação do cadastro que não teria volta. O registro da
     * importação fica, marcado como excluído, com o motivo.
     *
     * @return int quantos lotes foram apagados
     */
    public function excluir(ImportacaoLote $imp, User $autor, string $motivo): int
    {
        if ($imp->status === 'excluida') {
            throw new RuntimeException('Esta importação já foi excluída.');
        }
        if ($imp->emRascunho()) {
            throw new RuntimeException('Rascunho não se exclui: descarte-o.');
        }
        if ($imp->status === 'publicada') {
            throw new RuntimeException('Importação publicada não se exclui: os lotes já valem para todos. '
                . 'Corrija-os pelas ferramentas da curadoria.');
        }
        if ($v = $this->vinculos($imp)) {
            throw new RuntimeException('Há lotes desta importação com vínculos ('
                . implode(', ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys($v), $v))
                . '). Nada foi apagado.');
        }

        return DB::transaction(function () use ($imp, $autor, $motivo) {
            $agora = now();
            DB::insert(
                "INSERT INTO lotes_apagados (lote_id, bairro, quadra, numero_lote, desmembramento, chave,
                        inscricao_imobiliaria, area_gis_m2, frente_m, fundos_m, lado_direito_m,
                        lado_esquerdo_m, area_matricula_m2, fonte, origem, geom, user_id,
                        usuario_nome, motivo, apagado_em, created_at, updated_at)
                 SELECT id, bairro, quadra, numero_lote, desmembramento, chave,
                        inscricao_imobiliaria, area_gis_m2, frente_m, fundos_m, lado_direito_m,
                        lado_esquerdo_m, area_matricula_m2, fonte, origem, geom, ?, ?, ?, ?, ?, ?
                   FROM lotes WHERE importacao_id = ?",
                [$autor->id, $autor->name, "Importação nº {$imp->id} excluída: {$motivo}",
                 $agora, $agora, $agora, $imp->id]
            );

            // Atos internos da pré-curadoria saem antes: a FK da sucessão é
            // RESTRICT, e eles não têm sentido sem os lotes.
            $internos = DB::table('lote_ato_lotes')
                ->whereIn('lote_id', DB::table('lotes')->where('importacao_id', $imp->id)->select('id'))
                ->distinct()->pluck('ato_id');
            DB::table('lote_atos')->whereIn('id', $internos)->delete();

            $bairros = DB::table('lotes')->where('importacao_id', $imp->id)->distinct()->pluck('bairro')->all();
            $apagados = DB::table('lotes')->where('importacao_id', $imp->id)->delete();
            $this->largarDerivadosDeBairroVazio($bairros);

            $anterior = $imp->status;
            $imp->update([
                'status'          => 'excluida',
                'excluido_por'    => $autor->id,
                'excluido_em'     => $agora,
                'motivo_exclusao' => $motivo,
            ]);
            $this->auditar('excluiu importação', $imp, ['status' => $anterior],
                ['status' => 'excluida', 'lotes_apagados' => $apagados, 'motivo' => $motivo]);

            return $apagados;
        });
    }

    /**
     * Bairro que ficou sem lote ativo nenhum perde o que foi DERIVADO dos
     * lotes: o contorno das quadras e os trechos de rua gerados. Sem isto o
     * mapa seguia desenhando as quadras e os nomes de um loteamento que já
     * não tem lote. O contorno do bairro em si fica guardado, mas não é
     * servido enquanto o bairro estiver vazio (BairroContornoController).
     * Os nomes de rua informados à mão (`ruas_manuais`) não são tocados.
     *
     * @param  iterable<string|null>  $bairros
     */
    private function largarDerivadosDeBairroVazio(iterable $bairros): void
    {
        foreach ($bairros as $b) {
            if ($b === null || DB::table('lotes')->where('bairro', $b)->where('situacao', 'ativo')->exists()) {
                continue;
            }
            foreach (['quadras', 'ruas_trechos'] as $tabela) {
                if (Schema::hasTable($tabela)) {
                    DB::table($tabela)->where('bairro', $b)->delete();
                }
            }
        }
    }

    /**
     * Lote novo nascido DENTRO de um bairro em revisão entra na mesma revisão.
     *
     * Sem isto, desenhar o lote que faltou no arquivo — que é justamente a
     * correção que a conferência pede — o publicaria na hora, antes do resto
     * do bairro. Usado por DesenhoDeLote, DesmembramentoDeLote e
     * UnificacaoDeLotes, somado aos atributos do lote criado.
     *
     * @return array{importacao_id?: int, em_revisao?: bool}
     */
    public static function emRevisaoNoBairro(?string $bairro): array
    {
        if (! $bairro || ! Schema::hasColumn('lotes', 'em_revisao')) {
            return [];
        }
        $id = DB::table('importacoes_lotes')->where('bairro', $bairro)
            ->whereIn('status', ['rascunho', 'revisao'])->value('id');

        return $id ? ['importacao_id' => (int) $id, 'em_revisao' => true] : [];
    }

    /**
     * Uma operação de curadoria não pode juntar lote em revisão com lote
     * publicado, nem lotes de importações diferentes.
     *
     * O registro de cada lado vai para um lugar (Histórico do cadastro ou a
     * ficha da importação) e o resultado precisaria nascer num dos dois: uma
     * unificação que mistura os dois lados publicaria um pedaço do bairro que
     * ainda está em revisão, ou esconderia um imóvel que todos já viam.
     *
     * @param  list<int>  $ids
     */
    public static function misturaRevisao(array $ids): ?string
    {
        if (! $ids || ! Schema::hasColumn('lotes', 'em_revisao')) {
            return null;
        }
        $grupos = DB::table('lotes')->whereIn('id', $ids)
            ->selectRaw('em_revisao, COALESCE(importacao_id, 0) AS imp')->distinct()->get()
            ->map(fn ($g) => $g->em_revisao ? 'revisao:' . $g->imp : 'publicado')
            ->unique();

        return $grupos->count() > 1
            ? 'A seleção mistura lotes de uma importação não publicada com lotes publicados (ou de outra '
              . 'importação). Faça a pré-curadoria só com os lotes da importação.'
            : null;
    }

    /** Alguém mexeu nos lotes da importação depois da última conferência? */
    public function mudouDepoisDaConferencia(ImportacaoLote $imp): bool
    {
        if (! $imp->conferido_em) {
            return true;
        }
        // Religar o bairro troca o código — e com ele todas as inscrições.
        $codigo = (new BairrosDoDesenho())->codigos()[BairrosDoDesenho::chave($imp->bairro)] ?? null;
        if (ltrim((string) $codigo, '0') !== ltrim((string) ($imp->conferencia_cadastro['codigo_bairro'] ?? ''), '0')) {
            return true;
        }
        $ultima = DB::table('lotes')->where('importacao_id', $imp->id)->max('updated_at');
        $total  = DB::table('lotes')->where('importacao_id', $imp->id)->where('situacao', 'ativo')->count();

        return ($ultima && strtotime($ultima) > $imp->conferido_em->getTimestamp())
            || $total !== (int) ($imp->conferencia_cadastro['lotes_conferidos'] ?? -1);
    }

    /**
     * Quantos lotes do arquivo já existem na base com geometria feita à mão.
     *
     * São os que o `IF(origem = 'importacao', ...)` do comando vai preservar.
     * Contar aqui é o que permite RELATAR a preservação: sem isso ela seria
     * silenciosa, e silêncio é exatamente o defeito que ela veio corrigir.
     *
     * @param  list<array<string,mixed>>  $linhas
     */
    public function contarPreservados(array $linhas): int
    {
        if (! Schema::hasColumn('lotes', 'origem')) {
            return 0;   // base ainda sem a migração da sucessão
        }

        $n = 0;
        // Em blocos: um `whereIn` com 23 mil triplas estoura o max_allowed_packet.
        foreach (array_chunk($linhas, 500) as $bloco) {
            $n += DB::table('lotes')
                ->where('origem', '<>', 'importacao')
                ->where('situacao', 'ativo')
                ->where(function ($q) use ($bloco) {
                    foreach ($bloco as $l) {
                        $q->orWhere(fn ($w) => $w
                            ->where('bairro', $l['bairro'])
                            ->where('quadra', $l['quadra'])
                            ->where('numero_lote', $l['numero_lote']));
                    }
                })
                ->count();
        }

        return $n;
    }

    /**
     * Existe índice único de identificação? Devolve o motivo quando ele falta
     * e não pode ser criado; null quando está tudo certo.
     *
     * Dois índices podem ocupar este papel:
     *
     *   uk_lotes_identificacao         (bairro, quadra, numero_lote) — o antigo
     *   uk_lotes_identificacao_ativos  sobre a coluna gerada `chave_identidade`,
     *                                  que só tem valor quando o lote está ativo
     *
     * Quadra nula não atrapalha em nenhum dos dois: no MySQL o índice único
     * trata cada NULL como distinto.
     *
     * Sem índice, o ON DUPLICATE KEY UPDATE do comando nunca dispara e a
     * importação DUPLICA em silêncio; por isso ele é criado aqui quando falta.
     */
    public function problemaNoIndice(): ?string
    {
        $existe = fn (string $nome) => (bool) DB::selectOne(
            'SELECT COUNT(*) n FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = "lotes"
                AND index_name = ?',
            [$nome]
        )->n;

        if ($existe('uk_lotes_identificacao_ativos') || $existe('uk_lotes_identificacao')) {
            return null;
        }

        // Só entre ATIVOS: lote inativo não disputa identidade com ninguém.
        $duplicadas = DB::selectOne('SELECT COUNT(*) n FROM (
            SELECT 1 FROM lotes
             WHERE situacao = "ativo" AND quadra IS NOT NULL AND numero_lote IS NOT NULL
             GROUP BY bairro, quadra, numero_lote
            HAVING COUNT(*) > 1
        ) t')->n;

        if ($duplicadas > 0) {
            return "Não há índice único de identificação, e ele não pode ser criado: {$duplicadas} "
                . 'combinações bairro|quadra|lote estão repetidas entre lotes ativos. '
                . 'Diagnóstico: php artisan gis:conferir';
        }

        DB::statement('ALTER TABLE lotes ADD UNIQUE KEY uk_lotes_identificacao (bairro, quadra, numero_lote)');

        return null;
    }

    /**
     * Lotes do arquivo que colidem com lote ATIVO da base.
     *
     * @param  list<array<string,mixed>>  $linhas
     * @return array{total: int, amostra: list<array<string,mixed>>}
     */
    private function conflitos(array $linhas): array
    {
        $chaves = [];
        foreach ($linhas as $l) {
            if ($l['quadra'] !== null && $l['numero_lote'] !== null) {
                $chaves[] = $l['bairro'] . '|' . $l['quadra'] . '|' . $l['numero_lote'];
            }
        }

        $total = 0;
        $amostra = [];
        $temColunaGerada = Schema::hasColumn('lotes', 'chave_identidade');
        foreach (array_chunk(array_unique($chaves), 500) as $bloco) {
            $q = DB::table('lotes')->where('situacao', 'ativo');
            $temColunaGerada
                ? $q->whereIn('chave_identidade', $bloco)
                : $q->whereIn(DB::raw("CONCAT(bairro, '|', quadra, '|', numero_lote)"), $bloco);
            $achados = $q->get(['id', 'quadra', 'numero_lote', 'em_revisao']);
            $total += $achados->count();
            foreach ($achados as $a) {
                if (count($amostra) < self::AMOSTRA) {
                    $amostra[] = ['id' => $a->id, 'quadra' => $a->quadra, 'lote' => $a->numero_lote];
                }
            }
        }

        return ['total' => $total, 'amostra' => $amostra];
    }

    /** Uma linha na trilha, no mesmo formato de RegistraAuditoria. */
    public function auditar(string $acao, ImportacaoLote $imp, ?array $antes, ?array $depois): void
    {
        $u = auth()->user();
        DB::table('auditoria')->insert([
            'user_id'          => $u?->id,
            'usuario_nome'     => $u?->name ?? 'sistema',
            'matricula'        => $u?->matricula,
            'acao'             => $acao,
            'tabela'           => 'importacoes_lotes',
            'registro_id'      => $imp->id,
            'descricao'        => mb_substr("Importação nº {$imp->id} — {$imp->bairro}", 0, 200),
            'dados_anteriores' => $antes ? json_encode($antes, JSON_UNESCAPED_UNICODE) : null,
            'dados_novos'      => $depois ? json_encode($depois, JSON_UNESCAPED_UNICODE) : null,
            'ip'               => Request::ip(),
            'dispositivo'      => substr((string) Request::userAgent(), 0, 255),
            'created_at'       => now(),
        ]);
    }
}
