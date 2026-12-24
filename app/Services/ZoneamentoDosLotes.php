<?php

namespace App\Services;

use App\Cadastro\BairrosDoDesenho;
use App\Models\Lote;
use App\Support\InscricaoImobiliaria;
use App\Support\NumeroDoLote;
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
     * @return array{type:string,zonas:array<string,?string>,ressalvas:list<string>,features:list<array<string,mixed>>}
     */
    public function daCidade(bool $comRevisao): array
    {
        $this->base = [
            'regras'     => $this->consultaDasRegras()->get()->groupBy(fn ($r) => $r->codigo_bairro . '|' . $r->quadra)->all(),
            'manuais'    => DB::table('lote_zoneamentos')->orderBy('zona')->get()->groupBy('lote_id')->map->all()->all(),
            'com_origem' => array_fill_keys(DB::table('lote_ato_lotes')->where('papel', 'posterior')->pluck('lote_id')->all(), true),
        ];
        try {
            $grupos = $zonas = $ressalvas = [];
            $lotes = DB::table('lotes')->where('situacao', 'ativo')->whereNull('terreno_id')->whereNotNull('geom')
                ->when(! $comRevisao, fn ($q) => $q->where('em_revisao', false))
                ->select('id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'terreno_id', 'inscricao_imobiliaria', 'inscricao_montada')
                ->selectRaw('ST_AsGeoJSON(geom, 6) AS geojson');
            foreach ($lotes->cursor() as $l) {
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
                $k = implode('|', [$l->bairro, $l->quadra, ...$siglas]);
                $grupos[$k] ??= ['zonas' => $siglas, 'n' => 0, 'partes' => [], 'centros' => []];
                $grupos[$k]['n']++;
                array_push($grupos[$k]['partes'], ...$partes);
                $anel = $partes[0][0];
                $grupos[$k]['centros'][] = [array_sum(array_column($anel, 1)) / count($anel), array_sum(array_column($anel, 0)) / count($anel)];
            }
        } finally {
            $this->base = null;
        }

        return [
            'type'      => 'FeatureCollection',
            'zonas'     => $zonas,
            'ressalvas' => array_keys($ressalvas),
            'features'  => array_map(fn ($g) => [
                'type'       => 'Feature',
                'geometry'   => ['type' => 'MultiPolygon', 'coordinates' => $g['partes']],
                'properties' => ['zonas' => $g['zonas'], 'n' => $g['n'], 'rotulo' => self::rotulo($g['centros'])],
            ], array_values($grupos)),
        ];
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
    public function siglas(Lote $lote): array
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
        $ids = DB::table('lote_ato_lotes as eu')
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

    /** @return list<Lote> */
    private function lotes(array $ids): array
    {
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
        $regras = $this->regrasDaQuadra((int) $bairro, self::chave($lote->quadra));
        if ($regras->isEmpty()) {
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
     * a 24B é a 242, e a 46/1 é a 461. Só vale quando a lei não tem a quadra com
     * o número pedido; conferido com o cadastro inteiro em 24/12/2026.
     */
    private function regrasDaQuadra(int $bairro, string $quadra): \Illuminate\Support\Collection
    {
        $grafias = [$quadra];
        if (preg_match('/^(\d+)([1-9])$/', $quadra, $m)) {
            array_push($grafias, $m[1] . chr(64 + (int) $m[2]), $m[1] . '/' . $m[2]);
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
    private static function separarUnificado(\Illuminate\Support\Collection $regras, string $numero): ?array
    {
        $citados = $regras->pluck('lote')->filter()->all();
        if (! $citados || ! preg_match('/^(\d{1,2})(\d{2})[A-Z]*$/', $numero, $m) || max(array_map('intval', $citados)) > 99) {
            return null;
        }
        $dois = [(string) (int) $m[1], (string) (int) $m[2]];

        return $dois[0] !== $dois[1] && ! array_diff($dois, $citados) ? $dois : null;
    }

    /** O número como está na lei; sem ele, o número sem a letra ("9B" é parte do 9). */
    private function doNumero(\Illuminate\Support\Collection $regras, string $numero): array
    {
        $base = preg_match('/^(\d+)[A-Z]+$/', $numero, $m) ? $m[1] : null;
        foreach ($regras->groupBy('lei_id') as $daLei) {       // da mais nova para a mais velha
            foreach (array_filter([$numero, $base], fn ($n) => $n !== null) as $n) {
                $achadas = $daLei->filter(fn ($r) => $r->lote === $n);
                if ($achadas->isNotEmpty()) {
                    return $achadas->all();
                }
            }
            // A regra da quadra vem antes da do bairro inteiro.
            foreach ([$daLei->where('quadra', '!=', '*'), $daLei->where('quadra', '*')] as $parte) {
                if (($inteira = $parte->whereNull('lote'))->isNotEmpty()) {
                    return $inteira->all();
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
