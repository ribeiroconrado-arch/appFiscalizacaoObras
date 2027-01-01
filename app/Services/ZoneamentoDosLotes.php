<?php

namespace App\Services;

use App\Cadastro\BairrosDoDesenho;
use App\Models\Lote;
use App\Support\FundirLotes;
use App\Support\InscricaoImobiliaria;
use App\Support\NumeroDoLote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * O ZONEAMENTO DO IMÓVEL (24/12/2026).
 *
 * De onde sai, nesta ordem:
 *   1. o que o curador informou para o lote (lote_zoneamentos);
 *   2. o lote que veio de unificação, desmembramento ou fração ideal: as zonas
 *      dos lotes de origem, TODAS elas;
 *   3. a lei: bairro, quadra e lote (zoneamento_regras). A lei mais nova que
 *      cita o lote vence.
 *
 * MAIS DE UMA ZONA NÃO É ERRO. Decisão dele: o lote unificado de zonas
 * diferentes guarda as duas, porque a que vale depende das aberturas do
 * projeto. O sistema mostra todas, com a origem de cada uma e a data da
 * unificação, e não escolhe. A própria lei também dá duas zonas a alguns lotes
 * ("frente para a Av. São Paulo"; lote repetido em duas linhas).
 */
final class ZoneamentoDosLotes
{
    /** Os nomes dos arts. 7º e 8º da Lei 497/1998. Sigla que a lei não explica fica sem nome. */
    private const NOMES = [
        'ZR' => 'Zona Residencial', 'ZC' => 'Zona de Comércio', 'ZS' => 'Zona de Serviço',
        'ZQU' => 'Zona de Qualificação Urbana', 'ZREC' => 'Zona de Recuperação Urbana',
        'ZRU' => 'Zona de Reestruturação Urbana', 'ZI' => 'Zona Industrial',
        'ZCA' => 'Zona Comercial Adensada', 'ZEI' => 'Zona de Uso Exclusivamente Industrial',
        'ZE' => 'Zona de Expansão', 'ZER' => 'Zona de Expansão Residencial',
        'ZEIA' => 'Zona Especial de Interesse Ambiental', 'ZEIP' => 'Zona Especial de Interesse do Patrimônio',
    ];

    /**
     * A base já lida, só durante daCidade(): sem ela seriam cinco consultas por lote.
     *
     * @var array{regras:array<string,\Illuminate\Support\Collection>,manuais:array<int,list<object>>,com_origem:array<int,true>}|null
     */
    private ?array $base = null;

    public function __construct(private BairrosDoDesenho $bairros)
    {
    }

    /**
     * A camada do mapa: a cidade inteira, com os lotes de MESMAS ZONAS de cada
     * quadra num desenho só. A unidade de fração ideal não entra: o terreno dela
     * já é o lote desenhado.
     *
     * Os lotes vizinhos de mesma zona saem fundidos (FundirLotes): desenhar os
     * quase 50 mil, um a um, pesava 7 MB e travava o celular. O resultado fica
     * guardado por bairro, e só o bairro que mudou é refeito.
     *
     * Conferir o que mudou leva segundos e refazer a cidade passa de um minuto:
     * `$avisar(fase, feitos, total)` conta o andamento para a barra do mapa.
     *
     * @param  null|callable(string,int,int):void  $avisar
     */
    public function daCidade(bool $comRevisao, ?callable $avisar = null): string
    {
        $avisar ??= static fn () => null;
        $guarda = Cache::store('file');
        $chave = 'zoneamento-mapa:' . (int) $comRevisao;
        $digitais = $this->digitaisDosBairros($avisar);
        $guardados = $guarda->get($chave, []);
        $prontos = array_intersect_key($guardados, $digitais);
        $refazer = array_filter($digitais, fn ($d, $b) => ($prontos[$b]['digital'] ?? null) !== $d, ARRAY_FILTER_USE_BOTH);
        if ($refazer) {
            $feitos = 0;
            $avisar('refazer', 0, count($refazer));
            foreach ($this->desenharBairros(array_keys($refazer), $comRevisao) as $b => $feito) {
                $prontos[$b] = $feito + ['digital' => $digitais[$b]];
                // Guarda no caminho: quem cancela no meio não joga fora o que já foi desenhado.
                if (++$feitos % 10 === 0) {
                    $guarda->forever($chave, $prontos);
                }
                $avisar('refazer', $feitos, count($refazer));
            }
            ksort($prontos);
        }
        if ($refazer || count($prontos) !== count($guardados) || ! $guarda->get($chave . ':inteira')) {
            $guarda->forever($chave, $prontos);
            $guarda->forever($chave . ':inteira', true);
        }

        return self::juntar($prontos);
    }

    /**
     * O último desenho pronto, sem conferir se algo mudou: sai na hora. Quem usa
     * confere depois com daCidade(). Null enquanto a cidade nunca foi feita inteira.
     */
    public function guardada(bool $comRevisao): ?string
    {
        $guarda = Cache::store('file');
        $chave = 'zoneamento-mapa:' . (int) $comRevisao;
        $prontos = $guarda->get($chave . ':inteira') ? $guarda->get($chave) : null;

        return $prontos ? self::juntar($prontos) : null;
    }

    private static function juntar(array $prontos): string
    {
        return '{"type":"FeatureCollection","zonas":' . json_encode((object) array_merge([], ...array_column($prontos, 'zonas')))
            . ',"ressalvas":' . json_encode(array_values(array_unique(array_merge([], ...array_column($prontos, 'ressalvas')))))
            . ',"features":[' . implode(',', array_filter(array_column($prontos, 'json'))) . ']}';
    }

    /**
     * O que decide o desenho de cada bairro, resumido num texto. Sai do conteúdo,
     * e não de `updated_at`, que correção feita direto no banco não muda.
     *
     * @param  callable(string,int,int):void  $avisar
     * @return array<string,string> bairro => digital
     */
    private function digitaisDosBairros(callable $avisar): array
    {
        // Os lotes vão em fatias de id, que é a parte demorada; as outras consultas contam como uma fatia cada.
        $fatia = 5000;
        $ultimo = (int) DB::table('lotes')->max('id');
        $passos = intdiv($ultimo, $fatia) + 1 + 3;
        $passo = 0;
        $avisar('conferir', 0, $passos);
        $soma = fn (string $tabela, string $campos) => json_encode(DB::table($tabela)->selectRaw("COUNT(*) n, SUM(CRC32(CONCAT_WS('|', {$campos}))) s")->first());
        $geral = sha1(implode('|', [
            filemtime(__FILE__), filemtime((new \ReflectionClass(FundirLotes::class))->getFileName()),
            $soma('zoneamento_leis', 'id, nome, data, ressalva'), $soma('zoneamento_regras', 'id, lei_id, codigo_bairro, quadra, lote, zona, condicao'),
            $soma('cadastro_bairros', 'id, codigo, nome_gis, nome_cadastro'),
        ]));
        $porBairro = fn ($q, string $campos) => $q->groupBy('l.bairro')->selectRaw("l.bairro, COUNT(*) n, SUM(CRC32(CONCAT_WS('|', {$campos}))) s")
            ->get()->mapWithKeys(fn ($x) => [(string) $x->bairro => "{$x->n}-{$x->s}"]);
        $avisar('conferir', ++$passo, $passos);
        $somas = [];
        for ($de = 0; $de <= $ultimo; $de += $fatia) {
            $parte = $porBairro(DB::table('lotes as l')->whereBetween('l.id', [$de, $de + $fatia - 1]), "l.id, l.bairro, IFNULL(l.quadra, ''), IFNULL(l.numero_lote, ''), IFNULL(l.desmembramento, ''), l.situacao, l.em_revisao, IFNULL(l.terreno_id, 0),
                IFNULL(l.inscricao_imobiliaria, ''), IFNULL(l.inscricao_montada, ''), IFNULL(CRC32(ST_AsWKB(l.geom)), '')");
            foreach ($parte as $b => $d) {
                [$n, $s] = explode('-', $d);
                $somas[$b] = [($somas[$b][0] ?? 0) + (int) $n, ($somas[$b][1] ?? 0) + (int) $s];
            }
            $avisar('conferir', ++$passo, $passos);
        }
        $lotes = collect($somas)->map(fn ($x) => "{$x[0]}-{$x[1]}");
        $manuais = $porBairro(DB::table('lote_zoneamentos as z')->join('lotes as l', 'l.id', '=', 'z.lote_id'), 'z.id, z.lote_id, z.zona, z.fundamento');
        $avisar('conferir', ++$passo, $passos);
        // O lote de origem pode ser de outro bairro, e a zona dele vale para o que nasceu.
        $atos = $porBairro(DB::table('lote_ato_lotes as z')->join('lotes as l', 'l.id', '=', 'z.lote_id')
            ->leftJoin('lote_ato_lotes as o', fn ($j) => $j->on('o.ato_id', '=', 'z.ato_id')->whereIn('o.papel', ['anterior', 'terreno']))
            ->leftJoin('lotes as v', 'v.id', '=', 'o.lote_id')->leftJoin('lote_zoneamentos as m', 'm.lote_id', '=', 'v.id'),
            "z.id, z.ato_id, z.papel, IFNULL(v.id, 0), IFNULL(v.bairro, ''), IFNULL(v.quadra, ''), IFNULL(v.numero_lote, ''), IFNULL(v.desmembramento, ''),
            IFNULL(v.inscricao_imobiliaria, ''), IFNULL(v.inscricao_montada, ''), IFNULL(m.zona, ''), IFNULL(m.fundamento, '')");
        $avisar('conferir', $passos, $passos);

        return $lotes->map(fn ($d, $b) => sha1("{$geral}|{$d}|" . ($manuais[$b] ?? '') . '|' . ($atos[$b] ?? '')))->all();
    }

    /**
     * @param  list<string>  $bairros
     * @return \Generator<string,array{zonas:array<string,?string>,ressalvas:list<string>,json:string}>
     */
    private function desenharBairros(array $bairros, bool $comRevisao): \Generator
    {
        $this->lerBase();
        try {
            foreach ($bairros as $bairro) {
                $grupos = $zonas = $ressalvas = [];
                $lotes = DB::table('lotes')->where('situacao', 'ativo')->whereNull('terreno_id')->whereNotNull('geom')
                    ->where('bairro', (string) $bairro)
                    ->when(! $comRevisao, fn ($q) => $q->where('em_revisao', false))
                    ->select('id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'terreno_id', 'inscricao_imobiliaria', 'inscricao_montada')
                    ->selectRaw('ST_AsGeoJSON(geom, 7) AS geojson')->orderBy('id')->get();
                foreach ($lotes as $l) {
                    $doLote = $this->zonasDe($l);
                    $siglas = array_values(array_unique(array_column($doLote, 'zona')));
                    sort($siglas, SORT_NATURAL);
                    foreach ($doLote as $z) {
                        $zonas[$z['zona']] ??= self::nome($z['zona']);
                        if ($z['ressalva']) {
                            $ressalvas[$z['ressalva']] = true;
                        }
                    }
                    $geo = json_decode($l->geojson, true);
                    $partes = $geo['type'] === 'Polygon' ? [$geo['coordinates']] : $geo['coordinates'];
                    $k = implode('|', [$l->quadra, ...$siglas]);
                    $grupos[$k] ??= ['zonas' => $siglas, 'n' => 0, 'partes' => [], 'centros' => []];
                    $grupos[$k]['n']++;
                    array_push($grupos[$k]['partes'], ...$partes);
                    $anel = $partes[0][0];
                    $grupos[$k]['centros'][] = [array_sum(array_column($anel, 1)) / count($anel), array_sum(array_column($anel, 0)) / count($anel)];
                }
                yield (string) $bairro => ['zonas' => $zonas, 'ressalvas' => array_keys($ressalvas), 'json' => implode(',', array_map(fn ($g) => json_encode([
                    'type'       => 'Feature',
                    // Todos os anéis num polígono só; o mapa pinta com `nonzero` (ver FundirLotes).
                    'geometry'   => ($c = FundirLotes::contorno($g['partes'])) ? ['type' => 'Polygon', 'coordinates' => $c] : ['type' => 'MultiPolygon', 'coordinates' => $g['partes']],
                    'properties' => ['bairro' => (string) $bairro, 'zonas' => $g['zonas'], 'n' => $g['n'], 'rotulo' => self::rotulo($g['centros'])],
                ]), $grupos))];
            }
        } finally {
            $this->base = null;
        }
    }

    /** Lê tudo de uma vez, para muitos lotes. Quem chama desfaz com `base = null`. */
    private function lerBase(): void
    {
        $this->base = [
            'regras'     => $this->consultaDasRegras()->get()->groupBy(fn ($r) => $r->codigo_bairro . '|' . $r->quadra)->all(),
            'manuais'    => DB::table('lote_zoneamentos')->orderBy('zona')->get()->groupBy('lote_id')->map->all()->all(),
            'quadras'    => [],
        ] + $this->origensDaCidade();
    }

    /**
     * De onde veio cada lote, de uma vez só: perguntar lote a lote dava milhares de consultas.
     *
     * @return array{com_origem:array<int,list<int>>,anteriores:array<int,object>}
     */
    private function origensDaCidade(): array
    {
        $comOrigem = array_fill_keys(DB::table('lote_ato_lotes')->where('papel', 'posterior')->pluck('lote_id')->all(), []);
        $pares = DB::table('lote_ato_lotes as eu')->join('lote_ato_lotes as outro', 'outro.ato_id', '=', 'eu.ato_id')
            ->where('eu.papel', 'posterior')->whereIn('outro.papel', ['anterior', 'terreno'])->select('eu.lote_id as novo', 'outro.lote_id as velho')->get();
        foreach ($pares as $p) {
            $comOrigem[$p->novo][] = $p->velho;
        }
        $anteriores = [];
        foreach ($pares->pluck('velho')->unique()->chunk(1000) as $ids) {
            foreach (DB::table('lotes')->whereIn('id', $ids->all())->select('id', 'bairro', 'quadra', 'numero_lote', 'desmembramento',
                'terreno_id', 'inscricao_imobiliaria', 'inscricao_montada')->get() as $l) {
                $anteriores[$l->id] = $l;
            }
        }

        return ['com_origem' => $comOrigem, 'anteriores' => $anteriores];
    }

    /** O centro de lote mais perto do meio do grupo: o meio puro cairia em lote de outra zona. */
    private static function rotulo(array $centros): array
    {
        $lat = array_sum(array_column($centros, 0)) / count($centros);
        $lon = array_sum(array_column($centros, 1)) / count($centros);
        usort($centros, fn ($a, $b) => (($a[0] - $lat) ** 2 + ($a[1] - $lon) ** 2) <=> (($b[0] - $lat) ** 2 + ($b[1] - $lon) ** 2));

        return [round($centros[0][0], 6), round($centros[0][1], 6)];
    }

    private function consultaDasRegras(): \Illuminate\Database\Query\Builder
    {
        return DB::table('zoneamento_regras as r')->join('zoneamento_leis as l', 'l.id', '=', 'r.lei_id')
            ->orderByDesc('l.data')->orderBy('r.id')
            ->select('r.codigo_bairro', 'r.quadra', 'r.lote', 'r.zona', 'r.condicao', 'r.lei_id', 'l.nome', 'l.ressalva');
    }

    public static function nome(string $zona): ?string
    {
        if (! preg_match('/^([A-Z]+?)(\d*)$/', $zona, $m) || ! isset(self::NOMES[$m[1]])) {
            return null;
        }

        return trim(self::NOMES[$m[1]] . ' ' . $m[2]);
    }

    /** Só as siglas. @return list<string> */
    public function siglas(object $lote): array
    {
        return array_values(array_unique(array_column($this->zonasDe($lote), 'zona')));
    }

    /** O bloco Zoneamento da ficha. @return array<string,mixed> */
    public function doLote(Lote $lote): array
    {
        $manual = $this->manuais($lote);
        $calculadas = $this->calculadas($lote);
        $zonas = $manual ?: $calculadas;
        $siglas = array_unique(array_column($zonas, 'zona'));
        $unificacao = $this->unificacaoDe($lote->id);
        $origens = $unificacao ? $this->anteriores($unificacao->id) : [];

        return [
            'zonas'      => array_map(fn ($z) => $z + ['nome' => self::nome($z['zona'])], $zonas),
            'manual'     => $manual !== [],
            'da_lei'     => $manual ? array_values(array_unique(array_column($calculadas, 'zona'))) : [],
            'divergente' => count($siglas) > 1,
            'ressalvas'  => array_values(array_unique(array_filter(array_column($zonas, 'ressalva')))),
            'unificacao' => $unificacao ? [
                'data'      => $unificacao->data_do_ato,
                'lancada'   => $unificacao->created_at ? substr($unificacao->created_at, 0, 10) : null,
                // Origem que a lei não cita: sem dizer, o lote pareceria inteiro na outra zona.
                'sem_zona'  => array_values(array_map(fn (Lote $l) => $l->numero_lote ?? '—',
                    array_filter($origens, fn (Lote $l) => $this->zonasDe($l) === []))),
            ] : null,
        ];
    }

    /** @return list<array{zona:string,fonte:string,condicao:?string,lotes:list<string>,ressalva:?string}> */
    public function zonasDe(object $lote, int $nivel = 0): array
    {
        return $this->manuais($lote) ?: $this->calculadas($lote, $nivel);
    }

    /** @return list<array<string,mixed>> */
    private function manuais(object $lote): array
    {
        $gravadas = $this->base
            ? collect($this->base['manuais'][$lote->id] ?? [])
            : DB::table('lote_zoneamentos')->where('lote_id', $lote->id)->orderBy('zona')->get();

        return $gravadas
            ->map(fn ($z) => ['zona' => $z->zona, 'fonte' => $z->fundamento, 'condicao' => null, 'lotes' => [], 'ressalva' => null])
            ->all();
    }

    /** @return list<array<string,mixed>> */
    private function calculadas(object $lote, int $nivel = 0): array
    {
        // Sucessão em círculo não existe; o limite só protege de base estragada.
        if ($nivel < 8 && ($origens = $this->origens($lote))) {
            $juntas = [];
            foreach ($origens as $o) {
                foreach ($this->zonasDe($o, $nivel + 1) as $z) {
                    $k = $z['zona'] . '|' . $z['condicao'] . '|' . $z['fonte'];
                    $juntas[$k] ??= ['lotes' => []] + $z;
                    $juntas[$k]['lotes'][] = $o->numero_lote ?? '—';
                }
            }
            if ($juntas) {
                return array_values(array_map(fn ($z) => ['lotes' => array_values(array_unique($z['lotes']))] + $z, $juntas));
            }
        }

        return $this->daLei($lote);
    }

    /** Os lotes de onde este veio: antecessores do ato, ou o terreno da unidade. @return list<Lote> */
    private function origens(object $lote): array
    {
        if ($this->base && ! isset($this->base['com_origem'][$lote->id]) && ! $lote->terreno_id) {
            return [];
        }
        $ids = $this->base ? ($this->base['com_origem'][$lote->id] ?? []) : DB::table('lote_ato_lotes as eu')
            ->join('lote_ato_lotes as outro', 'outro.ato_id', '=', 'eu.ato_id')
            ->where('eu.lote_id', $lote->id)->where('eu.papel', 'posterior')
            ->whereIn('outro.papel', ['anterior', 'terreno'])->pluck('outro.lote_id')->all();
        if (! $ids && $lote->terreno_id) {
            $ids = [$lote->terreno_id];
        }

        return $ids ? $this->lotes($ids) : [];
    }

    /** @return list<Lote> */
    private function anteriores(int $ato): array
    {
        return $this->lotes(DB::table('lote_ato_lotes')->where('ato_id', $ato)->where('papel', 'anterior')->pluck('lote_id')->all());
    }

    /** @return list<object> */
    private function lotes(array $ids): array
    {
        if ($this->base && ! array_diff_key(array_flip($ids), $this->base['anteriores'])) {
            return array_map(fn ($id) => $this->base['anteriores'][$id], array_values(array_unique($ids)));   // no mapa a ordem não aparece
        }

        return Lote::whereIn('id', $ids)->orderByRaw(NumeroDoLote::ORDEM)->get()->all();
    }

    public function unificacaoDe(int $loteId): ?object
    {
        return DB::table('lote_atos as a')->join('lote_ato_lotes as al', 'al.ato_id', '=', 'a.id')
            ->where('al.lote_id', $loteId)->where('al.papel', 'posterior')->where('a.tipo', 'unificacao')
            ->orderByDesc('a.id')->first(['a.id', 'a.data_do_ato', 'a.created_at']);
    }

    /** @return list<array<string,mixed>> */
    private function daLei(object $lote): array
    {
        // O bairro sai da INSCRIÇÃO: o número do loteamento na lei é o código dele no cadastro.
        $bairro = InscricaoImobiliaria::partes($this->bairros->inscricaoDe($lote))['bairro'] ?? null;
        if ($bairro === null || (string) $lote->quadra === '' || (string) $lote->numero_lote === '') {
            return [];
        }
        $quadra = self::chave($lote->quadra);
        if (! $this->base) {
            return $this->doLoteNaQuadra(self::porLei($this->regrasDaQuadra((int) $bairro, $quadra)), $lote);
        }
        // No mapa a quadra repete em cada lote dela: as regras são lidas e separadas uma vez.
        $regras = $this->base['quadras'][(int) $bairro . '|' . $quadra] ??= self::porLei($this->regrasDaQuadra((int) $bairro, $quadra));

        return $this->doLoteNaQuadra($regras, $lote);
    }

    /**
     * As regras separadas por lei, da mais nova para a mais velha, e dentro dela
     * por número de lote, 'quadra' (inteira) ou 'bairro' (inteiro).
     *
     * @return array<int,array<string,list<object>>>
     */
    private static function porLei(\Illuminate\Support\Collection $regras): array
    {
        $leis = [];
        foreach ($regras as $r) {
            $leis[$r->lei_id][$r->lote ?? ($r->quadra === '*' ? 'bairro' : 'quadra')][] = $r;
        }

        return $leis;
    }

    /** @param array<int,array<string,list<object>>> $regras  @return list<array<string,mixed>> */
    private function doLoteNaQuadra(array $regras, object $lote): array
    {
        if (! $regras) {
            return [];
        }

        $zonas = [];
        // "5/6" é o lote desenhado já unificado: cada número responde pelo seu.
        $numeros = preg_split('#[/+]#', self::chave($lote->numero_lote), -1, PREG_SPLIT_NO_EMPTY);
        if (count($numeros) === 1) {
            $numeros = self::separarUnificado($regras, $numeros[0]) ?? $numeros;
        }
        foreach ($numeros as $n) {
            foreach ($this->doNumero($regras, NumeroDoLote::normalizar($n)) as $r) {
                $k = $r->zona . '|' . $r->condicao . '|' . $r->lei_id;
                $zonas[$k] ??= ['zona' => $r->zona, 'fonte' => $r->nome, 'condicao' => $r->condicao,
                    'lotes' => [], 'ressalva' => $r->ressalva];
                if (count($numeros) > 1) {
                    $zonas[$k]['lotes'][] = $n;
                }
            }
        }

        return array_values($zonas);
    }

    /**
     * As regras da quadra e as do bairro inteiro ("TODAS" na lei, quadra "*").
     *
     * O cadastro escreve a letra da quadra como algarismo: a 39A da lei é a 391,
     * a 24B é a 242, e a 46/1 é a 461. O desenho às vezes traz a letra: "34/A" é a
     * 34A, e "46A" é a 46/1. A letra nunca é largada: a 109-A não é a 109. Só vale quando a lei não tem a quadra com
     * o número pedido; conferido com o cadastro inteiro em 24/12/2026.
     * Quadra que na lei é só a letra vira 50 + a ordem dela: no Buritis V, a A é
     * a 501 e a J é a 510.
     */
    private function regrasDaQuadra(int $bairro, string $quadra): \Illuminate\Support\Collection
    {
        $grafias = [$quadra];
        if (preg_match('/^(\d+)([1-9])$/', $quadra, $m)) {
            array_push($grafias, $m[1] . chr(64 + (int) $m[2]), $m[1] . '/' . $m[2]);
        } elseif (preg_match('#^(\d+)[/-]?([A-I])$#', $quadra, $m)) {
            array_push($grafias, $m[1] . $m[2], $m[1] . '/' . (ord($m[2]) - 64));
        }
        if (preg_match('/^5(0[1-9]|10)$/', $quadra, $m)) {
            $grafias[] = chr(64 + (int) $m[1]);
        }
        $ler = fn (string $q) => $this->base
            ? ($this->base['regras'][$bairro . '|' . $q] ?? collect())
            : $this->consultaDasRegras()->where('r.codigo_bairro', $bairro)->where('r.quadra', $q)->get();
        foreach ($grafias as $g) {
            if (($daQuadra = $ler($g))->isNotEmpty()) {
                break;
            }
        }

        return $daQuadra->concat($ler('*'))->values();
    }

    /**
     * "1011" é o 10 unido ao 11, na grafia do cadastro. Só quando a lei não cita
     * o número, cita os dois, e a quadra não passa do lote 99: no Parque
     * Industrial o 119 é um lote, não o 1 com o 19.
     *
     * @return list<string>|null
     */
    private static function separarUnificado(array $regras, string $numero): ?array
    {
        if (! preg_match('/^(\d{1,2})(\d{2})[A-Z]*$/', $numero, $m)) {
            return null;
        }
        $citados = [];
        foreach ($regras as $daLei) {
            unset($daLei['quadra'], $daLei['bairro']);
            array_push($citados, ...array_map(strval(...), array_keys($daLei)));
        }
        if (! $citados || max(array_map('intval', $citados)) > 99) {
            return null;
        }
        $dois = [(string) (int) $m[1], (string) (int) $m[2]];

        return $dois[0] !== $dois[1] && ! array_diff($dois, $citados) ? $dois : null;
    }

    /** O número como está na lei; sem ele, o número sem a letra ("9B" é parte do 9). */
    private function doNumero(array $regras, string $numero): array
    {
        $base = preg_match('/^(\d+)[A-Z]+$/', $numero, $m) ? $m[1] : null;
        foreach ($regras as $daLei) {       // da mais nova para a mais velha
            // A regra da quadra vem antes da do bairro inteiro.
            foreach ([$numero, $base ?? $numero, 'quadra', 'bairro'] as $n) {
                if (isset($daLei[$n])) {
                    return $daLei[$n];
                }
            }
        }

        return [];
    }

    /**
     * Grava a zona informada à mão; lista vazia devolve o lote ao que diz a lei.
     *
     * @param  list<string>  $zonas
     */
    public function informar(Lote $lote, array $zonas, ?string $fundamento, ?int $usuario): void
    {
        $zonas = array_values(array_unique(array_map(fn ($z) => mb_strtoupper(trim($z)), $zonas)));
        DB::transaction(function () use ($lote, $zonas, $fundamento, $usuario) {
            $antes = $this->siglas($lote);
            DB::table('lote_zoneamentos')->where('lote_id', $lote->id)->delete();
            foreach ($zonas as $z) {
                DB::table('lote_zoneamentos')->insert(['lote_id' => $lote->id, 'zona' => $z, 'fundamento' => $fundamento,
                    'user_id' => $usuario, 'created_at' => now(), 'updated_at' => now()]);
            }
            $lote->registrarAuditoria('alterou zoneamento', ['zoneamento' => implode(', ', $antes)],
                ['zoneamento' => implode(', ', $this->siglas($lote)), 'fundamento' => $zonas ? $fundamento : 'Volta ao que diz a lei']);
        });
    }

    /**
     * Quem recebe a zona, entre os lotes marcados. `$volta` é devolver à lei: só
     * alcança quem tem zona informada à mão.
     *
     * @param  list<int>  $ids
     * @return array{recebem:Collection<int,object>,antes:array<int,list<string>>}
     */
    public function alcancar(array $ids, bool $soSemZona, bool $volta): array
    {
        $lotes = $this->lotesAtivos()->whereIn('id', $ids)->get();
        $this->lerBase();
        try {
            $antes = $lotes->mapWithKeys(fn ($l) => [$l->id => $this->siglas($l)])->all();
            $manuais = $this->base['manuais'];
        } finally {
            $this->base = null;
        }
        $recebem = $lotes->filter(fn ($l) => $volta ? isset($manuais[$l->id]) : (! $soSemZona || ! $antes[$l->id]))->values();

        return ['recebem' => $recebem, 'antes' => $antes];
    }

    private function lotesAtivos(): \Illuminate\Database\Query\Builder
    {
        return DB::table('lotes')->where('situacao', 'ativo')
            ->select('id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'terreno_id', 'inscricao_imobiliaria', 'inscricao_montada')->orderBy('id');
    }

    /**
     * Os lotes do bairro para marcar no mapa: o contorno e a zona de hoje. `lei`
     * só vem em quem tem zona informada à mão: é a zona a que ele voltaria. A
     * unidade de fração ideal não entra: a zona fica no terreno.
     *
     * @return list<array{id:int,quadra:string,lote:string,zonas:list<string>,lei?:list<string>,aneis:list<list<array{float,float}>>}>
     */
    public function lotesDoBairro(string $bairro): array
    {
        $lotes = $this->lotesAtivos()->where('bairro', $bairro)->whereNull('terreno_id')->selectRaw('ST_AsGeoJSON(geom, 7) AS geojson')->get();
        $this->lerBase();
        try {
            return $lotes->map(function ($l) {
                $geo = json_decode((string) $l->geojson, true);

                return ['id' => (int) $l->id, 'quadra' => (string) $l->quadra, 'lote' => (string) $l->numero_lote, 'zonas' => $this->siglas($l)]
                    + (isset($this->base['manuais'][$l->id]) ? ['lei' => array_values(array_unique(array_column($this->calculadas($l), 'zona')))] : [])
                    + ['aneis' => match ($geo['type'] ?? null) {
                        'Polygon' => $geo['coordinates'], 'MultiPolygon' => array_merge(...$geo['coordinates']), default => [],
                    }];
            })->all();
        } finally {
            $this->base = null;
        }
    }

    /**
     * Os bairros com lote no retângulo (o ponto tocado é um retângulo sem
     * tamanho). Pode sobrar um vizinho: a comparação é pelo envelope do lote.
     *
     * @return list<string>
     */
    public function bairrosNaArea(float $oeste, float $sul, float $leste, float $norte): array
    {
        // Um tico de folga (1 cm): retângulo sem área não é polígono válido.
        [$o, $s, $l, $n] = array_map(fn ($v) => sprintf('%.8F', $v), [$oeste - 1e-7, $sul - 1e-7, $leste + 1e-7, $norte + 1e-7]);

        return DB::table('lotes')->where('situacao', 'ativo')->whereNull('terreno_id')->where('bairro', '<>', '')
            ->whereRaw("MBRIntersects(geom, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))", ["POLYGON(({$o} {$s},{$l} {$s},{$l} {$n},{$o} {$n},{$o} {$s}))"])
            ->distinct()->orderBy('bairro')->pluck('bairro')->map(fn ($b) => (string) $b)->all();
    }

    /** Os bairros com desenho, para escolher onde aplicar. @return list<array{bairro:string,lotes:int,em_revisao:bool}> */
    public function bairrosComLotes(): array
    {
        return DB::table('lotes')->where('situacao', 'ativo')->whereNull('terreno_id')->where('bairro', '<>', '')
            ->groupBy('bairro')->orderBy('bairro')->get(['bairro', DB::raw('COUNT(*) n'), DB::raw('MAX(em_revisao) r')])
            ->map(fn ($b) => ['bairro' => (string) $b->bairro, 'lotes' => (int) $b->n, 'em_revisao' => (bool) $b->r])->all();
    }

    /** Grava a mesma zona em todos, com a trilha de cada um. Zonas em branco devolvem à lei. */
    public function informarVarios(array $alcancados, array $zonas, ?string $fundamento, ?int $usuario): int
    {
        $zonas = array_values(array_unique(array_map(fn ($z) => mb_strtoupper(trim($z)), $zonas)));
        $ids = $alcancados['recebem']->pluck('id');
        DB::transaction(function () use ($alcancados, $zonas, $fundamento, $usuario, $ids) {
            foreach ($ids->chunk(500) as $parte) {
                DB::table('lote_zoneamentos')->whereIn('lote_id', $parte->all())->delete();
                $linhas = [];
                foreach ($parte as $id) {
                    foreach ($zonas as $z) {
                        $linhas[] = ['lote_id' => $id, 'zona' => $z, 'fundamento' => $fundamento, 'user_id' => $usuario, 'created_at' => now(), 'updated_at' => now()];
                    }
                }
                DB::table('lote_zoneamentos')->insert($linhas);
            }
            $this->lerBase();
            try {
                foreach ($ids->chunk(500) as $parte) {
                    foreach (Lote::whereIn('id', $parte->all())->get() as $l) {
                        $l->registrarAuditoria('alterou zoneamento', ['zoneamento' => implode(', ', $alcancados['antes'][$l->id])],
                            ['zoneamento' => implode(', ', $this->siglas($l)), 'fundamento' => $zonas ? $fundamento : 'Volta ao que diz a lei', 'em_conjunto' => $ids->count()]);
                    }
                }
            } finally {
                $this->base = null;
            }
        });

        return $ids->count();
    }

    /** As siglas que nenhuma lei lançada traz: erro de digitação aparece aqui. @return list<string> */
    public function desconhecidas(array $zonas): array
    {
        $zonas = array_unique(array_map(fn ($z) => mb_strtoupper(trim($z)), $zonas));

        return array_values(array_diff($zonas, DB::table('zoneamento_regras')->whereIn('zona', $zonas)->distinct()->pluck('zona')->all()));
    }

    /**
     * Carrega (ou recarrega) uma lei a partir do CSV de database/data. Tudo ou
     * nada: linha que não se entende recusa o arquivo, com o número dela.
     *
     * @return int regras gravadas
     */
    public function carregarLei(string $arquivo, string $nome, string $data, ?string $ressalva = null): int
    {
        $f = @fopen($arquivo, 'r');
        if (! $f) {
            throw new RuntimeException("Não foi possível abrir {$arquivo}.");
        }
        $cab = fgetcsv($f, 0, ';', '"', '');
        $esperado = ['codigo_bairro', 'loteamento', 'quadras', 'lotes', 'paridade', 'zona', 'condicao'];
        if ($cab !== $esperado) {
            throw new RuntimeException('O cabeçalho do CSV precisa ser: ' . implode(';', $esperado));
        }
        $regras = [];
        for ($n = 2; ($l = fgetcsv($f, 0, ';', '"', '')) !== false; $n++) {
            if ($l === [null]) {
                continue;
            }
            [$bairro, , $quadras, $lotes, $paridade, $zona, $condicao] = array_pad($l, 7, '');
            $qs = $quadras === 'TODAS' ? ['*'] : self::expandir($quadras, true);
            $ls = $lotes === 'TODOS' ? [null] : self::expandir($lotes);
            if (! ctype_digit($bairro) || ! $qs || ! $ls || trim($zona) === '' || ! in_array($paridade, ['', 'I', 'P'], true)) {
                throw new RuntimeException("Linha {$n} do CSV não foi entendida: " . implode(';', $l));
            }
            if ($paridade !== '') {
                $ls = array_filter($ls, fn ($x) => ((int) $x % 2 === 1) === ($paridade === 'I'));
            }
            foreach ($qs as $q) {
                foreach ($ls as $lt) {
                    $regras[] = ['codigo_bairro' => (int) $bairro, 'quadra' => $q, 'lote' => $lt,
                        'zona' => trim($zona), 'condicao' => $condicao === '' ? null : $condicao];
                }
            }
        }
        fclose($f);

        return DB::transaction(function () use ($nome, $data, $ressalva, $regras) {
            DB::table('zoneamento_leis')->updateOrInsert(['nome' => $nome],
                ['data' => $data, 'ressalva' => $ressalva, 'created_at' => now(), 'updated_at' => now()]);
            $lei = DB::table('zoneamento_leis')->where('nome', $nome)->value('id');
            DB::table('zoneamento_regras')->where('lei_id', $lei)->delete();
            foreach (array_chunk($regras, 1000) as $parte) {
                DB::table('zoneamento_regras')->insert(array_map(fn ($r) => ['lei_id' => $lei] + $r, $parte));
            }

            return count($regras);
        });
    }

    /**
     * "1, 8 a 11 e 20" → 1, 8, 9, 10, 11, 20; "1 a 12A" → 1…12 e 12A.
     * Texto que sobra sem ser entendido devolve lista vazia. Quadra também pode
     * ser só letra ("A") ou ter divisão ("46/1", "97-1").
     *
     * @return list<string>
     */
    public static function expandir(string $texto, bool $quadra = false): array
    {
        $lista = [];
        foreach (preg_split('/\s*,\s*|\s+e\s+/u', trim($texto)) as $p) {
            if ($quadra && preg_match('#^([A-Z]|\d+[/-]\d+)$#', $p)) {
                $lista[] = $p;
                continue;
            }
            if (! preg_match('/^(\d+) ?([A-Z]?)(?: a (\d+) ?([A-Z]?))?$/', $p, $m)) {
                return [];
            }
            if (($m[3] ?? '') === '') {
                $lista[] = (int) $m[1] . $m[2];
                continue;
            }
            if ((int) $m[3] < (int) $m[1] || (int) $m[3] - (int) $m[1] > 500) {
                return [];
            }
            for ($i = (int) $m[1]; $i <= (int) $m[3]; $i++) {
                $lista[] = (string) $i;
            }
            if ($m[4] !== '') {
                $lista[] = (int) $m[3] . $m[4];
            }
        }

        return array_values(array_unique($lista));
    }

    /** "046 a" → "46A": a grafia das regras. */
    private static function chave(string $v): string
    {
        return NumeroDoLote::normalizar(mb_strtoupper(preg_replace('/\s+/', '', $v)));
    }
}
