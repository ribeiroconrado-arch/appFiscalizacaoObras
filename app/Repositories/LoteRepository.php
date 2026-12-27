<?php

namespace App\Repositories;

use App\Services\PerimetrosUrbanos;
use App\Support\GeometriaPlana;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Todo o SQL espacial do sistema vive AQUI, e só aqui.
 *
 * O motivo é concreto: a escolha do MySQL sobre o PostGIS foi tomada com
 * critério registrado (docs/ADR-001-banco-espacial.md) e pode um dia ser
 * revista. Concentrando as consultas espaciais num arquivo, trocar de banco
 * significa reescrever esta classe e as migrations — não a aplicação inteira.
 *
 * ⚠ ORDEM DOS EIXOS ⚠
 * Em SRID 4326 o MySQL usa a ordem lat/long. Todo WKT construído aqui declara
 * 'axis-order=long-lat'. Sem isso a consulta não falha: ela devolve vazio, ou
 * pior, devolve o lote errado — o erro mais caro de diagnosticar deste módulo.
 */
class LoteRepository
{
    /**
     * Colunas devolvidas nas consultas de identificação (sem a geometria).
     *
     * `desmembramento` entra porque é a ÚLTIMA parte da inscrição imobiliária,
     * derivada a partir daqui (ver App\Cadastro\BairrosDoDesenho). Hoje é 0 em
     * todos os lotes, então a falta não aparecia; apareceria na primeira parte
     * de desmembramento desenhada, com a variação saindo 000 em vez de 001.
     */
    private const CAMPOS = 'id, bairro, quadra, numero_lote, desmembramento, chave, area_gis_m2, inscricao_imobiliaria, inscricao_montada, origem, importacao_id, em_revisao, frente_m, fundos_m, terreno_id, fracao_ideal_m2, unidade_desenhada, condominio, endereco_logradouro, endereco_numero, endereco_bairro, endereco_inscricao';

    /**
     * FRAÇÃO IDEAL: a unidade SEM área desenhada (apartamento) guarda na
     * geometria o próprio terreno, porque a coluna é NOT NULL. Ela não é um
     * lugar no chão, e fica fora de toda consulta espacial do mapa e do GPS.
     */
    private const SEM_UNIDADE_SEM_DESENHO = '(terreno_id IS NULL OR unidade_desenhada = 1)';

    /**
     * Recorte padrão de TODA consulta de mapa, GPS e busca.
     *
     * Lote inativo — o que foi unificado ou desmembrado — continua na base
     * para o histórico do imóvel responder por si, mas não é mais um imóvel
     * que existe: não pode ser pintado no mapa, encontrado pelo GPS do fiscal
     * em campo nem devolvido numa busca de balcão.
     *
     * É constante, e não um método, porque entra por concatenação em SQL cru.
     * Fica a um lugar só para a próxima consulta espacial não esquecer dela —
     * esquecer é silencioso: devolve dado a mais, nunca erro.
     */
    private const SO_ATIVOS = "situacao = 'ativo'";

    /**
     * Ativo E liberado a todos: o recorte das leituras de quem não revisa.
     *
     * Lote de importação em revisão (`em_revisao`) só aparece para o curador,
     * que é quem o confere antes de o administrador publicar. Mapa, GPS, busca
     * e contagem usam ESTE; as consultas das ferramentas de desenho continuam
     * com SO_ATIVOS, porque desenhar por cima de um lote em revisão também é
     * sobreposição.
     */
    private const SO_PUBLICADOS = "situacao = 'ativo' AND em_revisao = 0";

    /**
     * Retângulo de uma importação — para a tela de revisão levar o mapa até ela.
     *
     * @return array{sul:float,oeste:float,norte:float,leste:float}|null
     */
    public function extensaoDaImportacao(int $importacaoId): ?array
    {
        $r = DB::selectOne('SELECT MIN(ST_X(p)) AS sul, MAX(ST_X(p)) AS norte,
                                   MIN(ST_Y(p)) AS oeste, MAX(ST_Y(p)) AS leste
                              FROM (SELECT ST_PointN(ST_ExteriorRing(geom), 1) AS p
                                      FROM lotes WHERE importacao_id = ?) t', [$importacaoId]);

        return $r && $r->sul !== null
            ? ['sul' => (float) $r->sul, 'norte' => (float) $r->norte,
               'oeste' => (float) $r->oeste, 'leste' => (float) $r->leste]
            : null;
    }

    /**
     * O "centro" de cada quadra de um bairro — a média do primeiro vértice dos
     * lotes dela. É onde a conferência com o cadastro põe o selo "N sem lote":
     * o imóvel do cadastro sem desenho não tem lugar no mapa, mas a quadra
     * dele tem. Mesma aproximação de extensaoDaImportacao (ST_Centroid não
     * vale em SRID geográfico): para pôr um selo, sobra.
     *
     * Chave: a quadra SEM zero à esquerda ("05" e "5" são a mesma).
     *
     * @param  list<string>  $nomes  os nomes de desenho do bairro
     * @return array<string, array{0: float, 1: float}>  quadra => [lat, lon]
     */
    public function centrosDasQuadras(array $nomes): array
    {
        if (! $nomes) {
            return [];
        }
        $marcas = implode(',', array_fill(0, count($nomes), '?'));
        $linhas = DB::select("SELECT quadra, AVG(ST_X(p)) AS lat, AVG(ST_Y(p)) AS lon
                                FROM (SELECT quadra, ST_PointN(ST_ExteriorRing(geom), 1) AS p
                                        FROM lotes
                                       WHERE situacao = 'ativo' AND quadra IS NOT NULL AND bairro IN ({$marcas})) t
                               GROUP BY quadra", $nomes);

        $centros = [];
        foreach ($linhas as $l) {
            $k = ltrim((string) $l->quadra, '0') ?: '0';
            $centros[$k] = [round((float) $l->lat, 7), round((float) $l->lon, 7)];
        }

        return $centros;
    }

    /**
     * Lote que CONTÉM a coordenada. É o caminho feliz do fluxo de GPS.
     * Usa o índice espacial via ST_Contains.
     */
    public function contendo(float $lat, float $lon): ?object
    {
        $sql = 'SELECT ' . self::CAMPOS . '
                  FROM lotes
                 WHERE ' . self::SO_PUBLICADOS . ' AND ' . self::SEM_UNIDADE_SEM_DESENHO . '
                   AND ST_Contains(geom, ST_GeomFromText(?, 4326, \'axis-order=long-lat\'))
                 -- Dentro da área de uma unidade, é a unidade que se achou.
                 ORDER BY terreno_id IS NULL
                 LIMIT 1';

        return DB::selectOne($sql, [$this->ponto($lat, $lon)]);
    }

    /**
     * Lotes próximos, ordenados por distância. Chamado quando o ponto não caiu
     * dentro de nenhum lote — tipicamente porque o fiscal está na rua.
     *
     * O MySQL não tem `ST_DWithin`, e `ST_Buffer` não aceita SRID geográfico.
     * Por isso a busca é em dois tempos:
     *
     *   1. um envelope em volta do ponto reduz o universo usando o ÍNDICE
     *      espacial (`MBRIntersects`);
     *   2. `ST_Distance` mede e ordena de verdade, já sobre poucas linhas.
     *
     * Fazer só o passo 2 seria igualmente correto e inaceitavelmente lento:
     * `ST_Distance` não usa índice, então seria varredura da tabela toda a cada
     * toque no botão de GPS.
     *
     * Sobre a função de distância: em SRS geográfico, `ST_Distance(polígono,
     * ponto)` devolve METROS até a divisa do lote — e é essa a medida que
     * interessa ("a que distância estou do lote"), não a distância até o
     * centroide. Vale registrar por que não é o óbvio: `ST_Distance_Sphere` só
     * aceita Point/MultiPoint, e `ST_Centroid`, `ST_Envelope` e `ST_Buffer`
     * simplesmente NÃO são implementados para SRS geográfico no MySQL 8 —
     * levantam `ERROR 3618` em tempo de execução, não em tempo de escrita.
     *
     * @return array<int,object> cada item traz `dist_m`
     */
    public function proximos(float $lat, float $lon, float $toleranciaM, int $limite = 6): array
    {
        // Graus por metro. A conversão da longitude depende da latitude, porque
        // os meridianos convergem em direção aos polos.
        $dLat = $toleranciaM / 111320;
        $dLon = $toleranciaM / (111320 * max(cos(deg2rad($lat)), 0.01));

        $envelope = $this->envelope($lat, $lon, $dLat, $dLon);

        $sql = 'SELECT ' . self::CAMPOS . ',
                       ST_Distance(geom,
                           ST_GeomFromText(?, 4326, \'axis-order=long-lat\')) AS dist_m
                  FROM lotes
                 WHERE ' . self::SO_PUBLICADOS . ' AND ' . self::SEM_UNIDADE_SEM_DESENHO . '
                   AND MBRIntersects(geom, ST_GeomFromText(?, 4326, \'axis-order=long-lat\'))
                HAVING dist_m <= ?
              ORDER BY dist_m
                 LIMIT ' . (int) $limite;

        return DB::select($sql, [$this->ponto($lat, $lon), $envelope, $toleranciaM]);
    }

    /**
     * Lotes dentro de um retângulo do mapa, já como GeoJSON.
     *
     * A API nunca devolve a cidade inteira: são 23.662 lotes no município, e
     * despejar isso de uma vez trava o aparelho do fiscal. O `$limite` é a rede
     * de segurança para um bbox absurdamente grande — quem controla o volume de
     * verdade é o zoom mínimo aplicado no cliente.
     *
     * @return array<int,object> cada item traz `geojson` (string)
     */
    /**
     * @param  int|null  $rascunhosDe  com revisão: além dos lotes em revisão,
     *         só os RASCUNHOS deste usuário (null = de todos, o administrador).
     */
    public function porBbox(float $oeste, float $sul, float $leste, float $norte, int $limite,
                            bool $incluirRevisao = false, ?int $rascunhosDe = null): array
    {
        $params = [$this->retangulo($oeste, $sul, $leste, $norte)];
        $alheios = '';
        if ($incluirRevisao && $rascunhosDe !== null) {
            $alheios = " AND (em_revisao = 0 OR importacao_id NOT IN (
                            SELECT id FROM importacoes_lotes WHERE status = 'rascunho' AND user_id <> ?))";
            $params[] = $rascunhosDe;
        }

        // PRECISÃO CHEIA, de propósito (03/11/2026). Com 8 casas (~1 mm) cada
        // vértice saía arredondado, e um lado de 20,0000 m no desenho virava
        // 20,0004 ou 19,9993 na tela — as medidas têm 4 casas. Pior: este
        // desenho é o que a prancheta usa de vizinho e o Mover lotes grava,
        // então o arredondamento ia para o banco e abria frestas entre lotes
        // que encostavam. Custa ~35% a mais na geometria da resposta.
        $sql = 'SELECT ' . self::CAMPOS . ', ST_AsGeoJSON(geom) AS geojson
                  FROM lotes
                 WHERE ' . ($incluirRevisao ? self::SO_ATIVOS : self::SO_PUBLICADOS) . ' AND ' . self::SEM_UNIDADE_SEM_DESENHO . '
                   AND MBRIntersects(geom, ST_GeomFromText(?, 4326, \'axis-order=long-lat\'))' . $alheios . '
                 -- As unidades DEPOIS dos terrenos: desenhadas por cima, são
                 -- elas que o clique acha dentro da área exclusiva.
                 ORDER BY terreno_id IS NOT NULL
                 LIMIT ' . (int) $limite;

        return DB::select($sql, $params);
    }

    /** Total de lotes carregados. Usado pelo cabeçalho do mapa e pela conferência. */
    public function total(): int
    {
        // Em cache: a rota do mapa (/) mostra o total a cada abertura, e
        // contar 50 mil linhas a cada página aberta é custo sem leitura — o
        // número é informativo, alguns minutos de atraso não mudam nada.
        return (int) Cache::remember('mapa:total-lotes', 600,
            fn () => DB::scalar('SELECT COUNT(*) FROM lotes WHERE ' . self::SO_PUBLICADOS));
    }

    /**
     * Retângulo que contém toda a base — para o mapa abrir enquadrando o que
     * existe, em vez de uma coordenada fixa no código.
     *
     * Só os lotes da zona urbana PRINCIPAL: os de uma zona deslocada (a Vila
     * União, a 37 km) esticariam o retângulo e a cidade abriria minúscula. O
     * recorte é o retângulo do perímetro vigente, o mesmo do "ver tudo".
     *
     * Usa o PRIMEIRO VÉRTICE do anel externo de cada lote, e não o envelope da
     * geometria, porque `ST_Envelope` não é implementado para SRS geográfico
     * no MySQL. Para enquadrar o mapa a aproximação é irrelevante: erra por
     * alguns metros na borda de um lote de 12 m.
     *
     * Atenção à ordem dos eixos: em SRID 4326 o MySQL guarda lat/long, então
     * `ST_X` devolve a LATITUDE e `ST_Y` a longitude.
     *
     * @return array{sul:float,oeste:float,norte:float,leste:float}|null
     */
    public function extensao(?string $bairro = null): ?array
    {
        // A extensão da base inteira percorre todos os lotes e só muda quando
        // entra um bairro novo: guardada por 10 minutos. A de um bairro (usada
        // pelo contorno) é pequena e vem sempre fresca.
        if ($bairro === null) {
            return Cache::remember('mapa:extensao', 600,
                fn () => $this->calcularExtensao(null, PerimetrosUrbanos::retanguloParaOMapa()) ?? $this->calcularExtensao(null));
        }

        return $this->calcularExtensao($bairro);
    }

    /**
     * @param  array{0:float,1:float,2:float,3:float}|null  $recorte  oeste, sul, leste, norte
     * @return array{sul:float,oeste:float,norte:float,leste:float}|null
     */
    private function calcularExtensao(?string $bairro, ?array $recorte = null): ?array
    {
        $sql = 'SELECT MIN(ST_X(p)) AS sul, MAX(ST_X(p)) AS norte,
                       MIN(ST_Y(p)) AS oeste, MAX(ST_Y(p)) AS leste
                  FROM (SELECT ST_PointN(ST_ExteriorRing(geom), 1) AS p
                          FROM lotes
                         WHERE ' . self::SO_ATIVOS
                            . ($bairro ? ' AND bairro = ?' : '') . ') t'
             . ($recorte ? ' WHERE ST_Y(p) BETWEEN ? AND ? AND ST_X(p) BETWEEN ? AND ?' : '');

        $r = DB::selectOne($sql, array_merge($bairro ? [$bairro] : [],
            $recorte ? [$recorte[0], $recorte[2], $recorte[1], $recorte[3]] : []));

        return $r && $r->sul !== null
            ? ['sul' => (float) $r->sul, 'norte' => (float) $r->norte,
               'oeste' => (float) $r->oeste, 'leste' => (float) $r->leste]
            : null;
    }

    /**
     * Conferência pós-importação. Um SRID errado não lança erro — dá mapa vazio,
     * que é bem pior de diagnosticar. Por isso a verificação é explícita.
     *
     * É a ÚNICA consulta deste repositório que não filtra por lote ativo, e de
     * propósito: geometria inválida ou SRID errado num lote inativo é defeito
     * do mesmo jeito, e escondê-lo da conferência derrotaria o objetivo dela.
     * Os inativos aparecem contados à parte.
     */
    public function diagnostico(): object
    {
        return DB::selectOne("SELECT COUNT(*)                    AS total,
                                     SUM(situacao = 'inativo')   AS inativos,
                                     SUM(ST_SRID(geom) <> 4326)  AS srid_errado,
                                     SUM(NOT ST_IsValid(geom))   AS geometria_invalida,
                                     COUNT(DISTINCT chave)       AS chaves_distintas,
                                     COUNT(DISTINCT bairro)      AS bairros
                                FROM lotes");
    }

    // ── construção de WKT ────────────────────────────────────────
    // Sempre na ordem (longitude latitude), casando com 'axis-order=long-lat'.

    private function ponto(float $lat, float $lon): string
    {
        return sprintf('POINT(%.10F %.10F)', $lon, $lat);
    }

    private function envelope(float $lat, float $lon, float $dLat, float $dLon): string
    {
        return $this->retangulo($lon - $dLon, $lat - $dLat, $lon + $dLon, $lat + $dLat);
    }

    private function retangulo(float $oeste, float $sul, float $leste, float $norte): string
    {
        return sprintf(
            'POLYGON((%1$.10F %2$.10F, %3$.10F %2$.10F, %3$.10F %4$.10F, %1$.10F %4$.10F, %1$.10F %2$.10F))',
            $oeste, $sul, $leste, $norte
        );
    }

    // ── ESCRITA E MEDIDA DE GEOMETRIA ────────────────────────────
    //
    // Tudo abaixo serve às correções cadastrais feitas pelo mapa: desenhar
    // lote faltante, desmembrar, unificar.
    //
    // Uma divisão de trabalho vale a pena registrar, porque não é arbitrária:
    // o BANCO responde o que sabe responder — se a geometria é válida, qual a
    // área de UM polígono, quais lotes um retângulo alcança (índice espacial) —
    // e o PHP mede o que o banco erra. Em SRID 4326 o `ST_Intersection` do
    // MySQL devolveu 215,5 m² de área comum entre dois lotes de 214,47 m² que
    // na verdade não se sobrepõem; a medida certa sai de
    // App\Support\GeometriaPlana, conferida contra o shapely com divergência
    // máxima de 0,00005 m² em 60 lotes reais.

    /**
     * Anel externo de um lote, em [[lon,lat],…] — a forma que GeometriaPlana
     * e o GeoJSON usam.
     *
     * @return list<array{0:float,1:float}>|null
     */
    public function anel(int $id): ?array
    {
        $gj = DB::scalar('SELECT ST_AsGeoJSON(geom) FROM lotes WHERE id = ?', [$id]);

        return $gj ? (json_decode($gj, true)['coordinates'][0] ?? null) : null;
    }

    /**
     * Área de um polígono GeoJSON, em m² de GRADE (UTM). É a medida que vai
     * para `area_gis_m2` de todo lote novo.
     *
     * SAIU DO BANCO de propósito. O `ST_Area` em SRID 4326 devolve área
     * GEODÉSICA, que é área de terreno: ficava 0,126% abaixo da área de grade
     * com que os 2.235 lotes importados foram gravados — o pipeline de
     * extração os mediu em UTM, antes de reprojetar. O lote desenhado nascia
     * assim numa régua diferente da do vizinho, e a conta de desmembramento
     * (partes contra o pai) comparava as duas.
     *
     * Num lote de 360 m² a diferença é de 0,45 m² — quase toda a tolerância de
     * sobreposição, gasta sem nada ter acontecido. Ver App\Support\GeometriaPlana.
     */
    public function areaDoGeoJson(string $geojson): float
    {
        // Anel externo do Polygon. Quem chama já recusou MultiPolygon —
        // ver `tipoDoGeoJson`, que é conferido antes de gravar.
        $anel = json_decode($geojson, true)['coordinates'][0] ?? [];

        return GeometriaPlana::area(GeometriaPlana::projetar($anel));
    }

    /** O polígono fecha, não se cruza e é aceito pelo MySQL? */
    public function ehValido(string $geojson): bool
    {
        return (bool) DB::scalar(
            'SELECT ST_IsValid(ST_GeomFromGeoJSON(?, 1, 4326))', [$geojson]
        );
    }

    /** Tipo devolvido pelo MySQL ao ler o documento — recusa MultiPolygon. */
    public function tipoDoGeoJson(string $geojson): string
    {
        return (string) DB::scalar(
            'SELECT ST_GeometryType(ST_GeomFromGeoJSON(?, 1, 4326))', [$geojson]
        );
    }

    /**
     * Lotes ATIVOS cujo retângulo envolvente alcança este polígono.
     *
     * É só o primeiro filtro, de propósito: `MBRIntersects` compara retângulos,
     * usa o índice espacial e não erra — mas responde "talvez", não "sim".
     * Quem decide se há sobreposição de verdade é GeometriaPlana, sobre os
     * anéis devolvidos aqui.
     *
     * @return array<int,object> com id, quadra, numero_lote e `anel`
     */
    public function candidatosASobrepor(string $geojson, string $bairro, array $ignorar = []): array
    {
        $linhas = DB::select(
            'SELECT id, quadra, numero_lote, ST_AsGeoJSON(geom) AS geojson
               FROM lotes
              WHERE ' . self::SO_ATIVOS . '
                AND terreno_id IS NULL AND bairro = ?
                AND MBRIntersects(geom, ST_GeomFromGeoJSON(?, 1, 4326))'
            . ($ignorar ? ' AND id NOT IN (' . implode(',', array_map('intval', $ignorar)) . ')' : ''),
            [$bairro, $geojson]
        );

        foreach ($linhas as $l) {
            $l->anel = json_decode($l->geojson, true)['coordinates'][0] ?? [];
            unset($l->geojson);
        }

        return $linhas;
    }

    /**
     * Distância em metros até o lote ativo mais próximo do bairro.
     *
     * Serve para recusar desenho no lugar errado. Não há polígono de limite
     * municipal no banco — o contorno do mapa vem de um GeoJSON no front —,
     * então "está perto de outro lote do mesmo bairro" é a prova possível.
     *
     * `ST_Distance` é uma das funções que o MySQL implementa corretamente em
     * SRS geográfico, e devolve metros até a DIVISA, que é a medida certa aqui.
     */
    public function distanciaAoBairro(string $geojson, string $bairro): ?float
    {
        // PRIMEIRO, SÓ OS DE PERTO (24/11/2026): medir até todos os lotes do
        // bairro custava ~0,5 s por desenho num bairro de 1.400 lotes — mover
        // uma quadra de 45 lotes levava 20 s só aqui. O retângulo do desenho,
        // folgado em F metros, usa o índice espacial: todo lote a até F metros
        // está dentro dele, então o mínimo achado ali, se for ≤ F, é o mínimo
        // do bairro. Primeiro com 2 m (os vizinhos que encostam: poucos, e é
        // o caso de quase todo desenho), depois com 120 m. Nada ali: a conta
        // inteira, como antes (o desenho longe, e a mensagem diz quanto).
        $anel = json_decode($geojson, true)['coordinates'][0] ?? [];
        if ($anel) {
            $lons = array_column($anel, 0);
            $lats = array_column($anel, 1);
            foreach ([2, 120] as $folga) {
                $dLat = $folga / 110574;
                $dLon = $folga / (111320 * max(cos(deg2rad($lats[0])), 0.01));
                $perto = DB::scalar(
                    'SELECT MIN(ST_Distance(geom, ST_GeomFromGeoJSON(?, 1, 4326)))
                       FROM lotes WHERE ' . self::SO_ATIVOS . ' AND bairro = ?
                        AND MBRIntersects(geom, ST_GeomFromText(?, 4326, \'axis-order=long-lat\'))',
                    [$geojson, $bairro, $this->retangulo(min($lons) - $dLon, min($lats) - $dLat, max($lons) + $dLon, max($lats) + $dLat)]
                );
                if ($perto !== null && (float) $perto <= $folga) {
                    return (float) $perto;
                }
            }
        }

        $d = DB::scalar(
            'SELECT MIN(ST_Distance(geom, ST_GeomFromGeoJSON(?, 1, 4326)))
               FROM lotes WHERE ' . self::SO_ATIVOS . ' AND bairro = ?',
            [$geojson, $bairro]
        );

        return $d === null ? null : (float) $d;
    }

    /**
     * União de vários lotes, encadeada.
     *
     * O `ST_Union` do MySQL é binário — não existe versão agregada —, então a
     * acumulação acontece aqui, id a id, em GeoJSON.
     *
     * O que se devolve é matéria-prima, não veredito: o TIPO importa tanto
     * quanto a geometria. Lotes que não se encostam produzem `MULTIPOLYGON`,
     * que a coluna `geom POLYGON` recusaria no INSERT — melhor devolver o tipo
     * e deixar o serviço dar a mensagem do que colher uma exceção de banco.
     *
     * A ÁREA daqui é a de GeometriaPlana (a mesma do lote gravado). A do MySQL
     * não serve: em SRID 4326 as operações booleanas do MySQL já se
     * mostraram erradas (o `ST_Intersection` reportou 215,5 m² entre dois lotes
     * de 214,47 m² que não se sobrepõem).
     *
     * @param  list<int>  $ids
     * @return array{geojson:string, tipo:string, area_m2:float, furos:int}|null
     */
    public function uniao(array $ids): ?array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) < 2) {
            return null;
        }

        // NO PLANO (SRID 0) e COM FOLGA: cada lote cresce 5 cm (cantos em
        // esquadro), une, e a união encolhe os mesmos 5 cm no fim.
        //
        // Em SRID 4326 o ST_Union perde pedaços e o resultado muda com a ORDEM
        // dos lotes: na Q28 do Buritis I (24 lotes, 5.880 m²) deu 5.640, 5.400
        // ou 1.200 m² conforme a ordem — sempre "um polígono só", sem aviso. E
        // os lotes do desenho não se encostam com exatidão: frestas de
        // milímetros (que `desencostado` aceita até 10 cm) partiam a união.
        // A folga fecha frestas menores que 10 cm e não mexe no contorno de
        // fora; sobreposição de verdade continua aparecendo na conta de área.
        // Conferido nas 1.866 quadras de produção em 06/11/2026.
        $folga = self::FOLGA_GRAUS;
        $esquadro = "ST_Buffer_Strategy('join_miter', 10)";
        $acumulado = DB::scalar(
            "SELECT ST_AsWKB(ST_Buffer(ST_GeomFromGeoJSON(ST_AsGeoJSON(geom), 1, 0), {$folga}, {$esquadro})) FROM lotes WHERE id = ?",
            [array_shift($ids)]
        );
        if (! $acumulado) {
            return null;
        }

        foreach ($ids as $id) {
            $acumulado = DB::scalar(
                "SELECT ST_AsWKB(ST_Union(ST_GeomFromWKB(?, 0),
                        ST_Buffer(ST_GeomFromGeoJSON(ST_AsGeoJSON(geom), 1, 0), {$folga}, {$esquadro})))
                   FROM lotes WHERE id = ?",
                [$acumulado, $id]
            );
            if (! $acumulado) {
                return null;
            }
        }
        $acumulado = DB::scalar("SELECT ST_AsGeoJSON(ST_Buffer(ST_GeomFromWKB(?, 0), -{$folga}, {$esquadro}))", [$acumulado]);
        if (! $acumulado) {
            return null;
        }
        $acumulado = self::semLascas($acumulado);

        $r = DB::selectOne(
            'SELECT ST_GeometryType(g) tipo, ST_Area(g) area,
                    IF(ST_GeometryType(g) = "POLYGON", ST_NumInteriorRing(g), 0) furos
               FROM (SELECT ST_GeomFromGeoJSON(?, 1, 4326) g) t',
            [$acumulado]
        );

        return [
            'geojson' => $acumulado,
            'tipo'    => (string) $r->tipo,
            // Na régua de GRADE, a mesma de todo lote gravado (areaDoGeoJson).
            // O ST_Area é geodésico e dá ~0,13% a menos: o lote unificado
            // nascia com área divergente do cadastro, e só um "Salvar" na
            // edição — que remede na grade — a acertava (06/11/2026).
            'area_m2' => (string) $r->tipo === 'POLYGON' ? $this->areaDoGeoJson($acumulado) : (float) $r->area,
            'furos'   => (int) $r->furos,
        ];
    }

    /** 5 cm em graus: a folga da união (metade dos 10 cm de `desencostado`). */
    private const FOLGA_GRAUS = 0.05 / 111320;

    /** Abaixo disto (m²) uma parte ou um furo da união é resíduo de arredondamento. */
    private const LASCA_M2 = 0.01;

    /**
     * Tira da união as LASCAS: partes e furos de área desprezível.
     *
     * O `ST_Union` em SRID 4326 devolve, às vezes, um polígono de área zero
     * (4 vértices quase alinhados) onde dois lotes dividem um lado. Foi o que
     * acontecia na Q06 do Lot Belvedere (06/11/2026): dez lotes encostados
     * davam "MULTIPOLYGON" com uma parte de 6.064 m² e outra de 0 m², e a
     * unificação não aparecia. A lasca não é terreno; o que decide se os lotes
     * se encostam continua sendo `desencostado`, com a folga de 10 cm.
     */
    private static function semLascas(string $geojson): string
    {
        $g = json_decode($geojson, true);
        $poligonos = match ($g['type'] ?? null) {
            'Polygon' => [$g['coordinates']],
            'MultiPolygon' => $g['coordinates'],
            default => null,
        };
        if ($poligonos === null) {
            return $geojson;
        }
        $area = function (array $anel): float {
            $pts = array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $anel);
            return abs(GeometriaPlana::area(GeometriaPlana::projetar($pts)));
        };
        $limpos = [];
        foreach ($poligonos as $aneis) {
            if (! $aneis || $area($aneis[0]) < self::LASCA_M2) {
                continue;
            }
            $furos = array_values(array_filter(array_slice($aneis, 1), fn ($a) => $area($a) >= self::LASCA_M2));
            $limpos[] = array_map([self::class, 'semVerticeAlinhado'], [$aneis[0], ...$furos]);
        }
        if (! $limpos || $limpos == $poligonos) {
            return $geojson;
        }

        return json_encode(count($limpos) === 1
            ? ['type' => 'Polygon', 'coordinates' => $limpos[0]]
            : ['type' => 'MultiPolygon', 'coordinates' => $limpos]);
    }

    /** Até quanto (m) um vértice pode sair da reta dos vizinhos e ainda ser "alinhado". */
    private const ALINHADO_M = 0.001;

    /**
     * Tira do anel os vértices ALINHADOS: o canto que sobrou de dois lotes
     * unificados, no meio de uma face reta (06/11/2026, pedido dele). A face
     * 16,50 + 18,00 vira uma só, de 34,50 m, no mapa, na prancheta e na ficha.
     *
     * Só sai o vértice que está a até 1 mm da reta entre o anterior e o
     * seguinte, e no caminho entre eles (não um bico que volta): a área muda
     * menos que o arredondamento, e o vizinho, que tem aquele ponto, continua
     * encostado na face.
     *
     * @param  list<array{0:float,1:float}>  $anel  lon/lat, fechado
     * @return list<array{0:float,1:float}>
     */
    private static function semVerticeAlinhado(array $anel): array
    {
        $pts = array_slice($anel, 0, -1);
        $plano = GeometriaPlana::projetar(array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $pts));
        $mudou = true;
        while ($mudou && count($pts) > 3) {
            $mudou = false;
            $n = count($pts);
            for ($i = 0; $i < $n; $i++) {
                [$a, $b, $c] = [$plano[($i - 1 + $n) % $n], $plano[$i], $plano[($i + 1) % $n]];
                $ac = [$c[0] - $a[0], $c[1] - $a[1]];
                $ab = [$b[0] - $a[0], $b[1] - $a[1]];
                $bc = [$c[0] - $b[0], $c[1] - $b[1]];
                $comp = hypot($ac[0], $ac[1]);
                if ($comp < 1e-6 || $ab[0] * $bc[0] + $ab[1] * $bc[1] <= 0) {
                    continue;
                }
                if (abs($ac[0] * $ab[1] - $ac[1] * $ab[0]) / $comp <= self::ALINHADO_M) {
                    array_splice($pts, $i, 1);
                    array_splice($plano, $i, 1);
                    $mudou = true;
                    break;
                }
            }
        }
        $pts[] = $pts[0];

        return $pts;
    }

    /**
     * O que sobra de um lote depois de tirar dele os polígonos informados.
     *
     * É como a ÚLTIMA parte de um desmembramento é obtida: em vez de exigir
     * que o operador desenhe N partes perfeitamente encaixadas, ele desenha
     * N−1 e a última é o resto — e aí `∪ partes = pai` por construção, exato,
     * sem depender de tolerância nenhuma.
     *
     * O tipo do resultado importa: `MULTIPOLYGON` significa que as partes
     * desenhadas partiram o resto em ilhas separadas, e isso não é um lote.
     *
     * A ÁREA devolvida é a do MySQL e serve de referência cruzada apenas —
     * quem mede é GeometriaPlana, pelo anel devolvido aqui.
     *
     * @param  list<string>  $geojsons  partes a subtrair
     * @return array{geojson:string, tipo:string, area_m2:float, furos:int}|null
     */
    public function diferenca(int $paiId, array $geojsons): ?array
    {
        $acumulado = DB::scalar('SELECT ST_AsGeoJSON(geom) FROM lotes WHERE id = ?', [$paiId]);
        if (! $acumulado) {
            return null;
        }

        foreach ($geojsons as $g) {
            // Em SRID 4326 o MySQL devolve uma GEOMETRYCOLLECTION VAZIA (não NULL)
            // até para uma diferença válida. Por isso checa ST_IsEmpty: vazio é
            // "não deu para calcular o resto", e quem chama recusa com mensagem clara.
            $dif = DB::selectOne(
                'SELECT ST_IsEmpty(d) vazio, ST_AsGeoJSON(d) g FROM (
                    SELECT ST_Difference(ST_GeomFromGeoJSON(?, 1, 4326), ST_GeomFromGeoJSON(?, 1, 4326)) d
                ) t',
                [$acumulado, $g]
            );
            if (! $dif || ! $dif->g || $dif->vazio) {
                return null;
            }
            $acumulado = $dif->g;
        }

        $r = DB::selectOne(
            'SELECT ST_GeometryType(g) tipo, ST_Area(g) area,
                    IF(ST_GeometryType(g) = "POLYGON", ST_NumInteriorRing(g), 0) furos
               FROM (SELECT ST_GeomFromGeoJSON(?, 1, 4326) g) t',
            [$acumulado]
        );

        return [
            'geojson' => $acumulado,
            'tipo'    => (string) $r->tipo,
            'area_m2' => (float) $r->area,
            'furos'   => (int) $r->furos,
        ];
    }

    /**
     * Cria um lote com geometria e devolve o id.
     *
     * O INSERT é cru porque `geom` é NOT NULL e só se escreve por expressão
     * SQL — `Lote::create()` não dá conta. A auditoria fica por conta de quem
     * chama (`registrarAuditoria`, que é público justamente para isto), e o
     * SQL espacial continua morando só aqui, como manda a ADR-001.
     *
     * `ST_GeomFromGeoJSON` e não WKT: com GeoJSON o MySQL aplica a RFC 7946
     * (longitude, latitude) sozinho, e a ordem dos eixos — o erro mais caro de
     * diagnosticar deste módulo — nunca precisa ser pensada de novo.
     *
     * @param  array<string,mixed>  $atributos
     */
    // ── CONTORNO DOS BAIRROS ─────────────────────────────────────
    //
    // O contorno é CALCULADO no navegador do curador (união + fechamento, com
    // JSTS): o ST_Buffer negativo do MySQL corrompe multipolígono grande — no
    // Buritis V a área caiu de 37 ha para 1,6 ha. Aqui só se lê, confere e grava.

    /**
     * Os lotes ativos de um bairro, em GeoJSON, para o cálculo do contorno do
     * bairro, das quadras e dos nomes de rua.
     *
     * Com o código do bairro no cadastro, cada lote vem com o LOGRADOURO do
     * seu endereço — a mesma ligação de CadastroCarregado::linhasDoLote: a
     * INSCRIÇÃO do lote (a informada, ou a gravada), feita de uma vez para o
     * bairro inteiro (17/11/2026; antes, quadra e número, e o desmembrado
     * "9B" ficava sem rua). Imóvel ausente da última carga não conta.
     *
     * @return array<int,object> id, quadra, geojson, logradouro
     */
    public function lotesDoBairro(string $bairro, ?string $codigoCadastro = null): array
    {
        $lotes = DB::select('SELECT id, quadra, ST_AsGeoJSON(geom) AS geojson,
                                    inscricao_imobiliaria, inscricao_montada
                               FROM lotes WHERE ' . self::SO_ATIVOS . ' AND bairro = ?', [$bairro]);

        // O ENDEREÇO é amarrado aqui, em PHP, e não por JOIN.
        //
        // O JOIN com a subconsulta do cadastro parecia barato — ela filtra um
        // bairro só —, mas o MySQL FUNDE a derivada na consulta de fora em vez
        // de materializá-la, e aí varre o cadastro inteiro a cada lote: no
        // Buritis V eram 1.527 lotes × 990 linhas, 4,7 s para uma leitura que
        // sozinha leva 48 ms. Com as duas listas em memória o custo é o de
        // montar um array. Medido em 22/11/2026.
        $ruas = $codigoCadastro === null ? [] : $this->logradourosPorInscricao($codigoCadastro);
        foreach ($lotes as $l) {
            $l->logradouro = $ruas[self::inscricaoDoLote($l)] ?? null;
            unset($l->inscricao_imobiliaria, $l->inscricao_montada);
        }

        return $lotes;
    }

    /**
     * A inscrição que identifica o lote no cadastro: a INFORMADA quando existe,
     * senão a montada, sempre só com os dígitos. Mesma regra do SQL que isto
     * substituiu, para o vínculo não mudar de resultado.
     */
    private static function inscricaoDoLote(object $l): string
    {
        $informada = str_replace(['.', ' '], '', (string) ($l->inscricao_imobiliaria ?? ''));

        return $informada !== '' ? $informada : (string) ($l->inscricao_montada ?? '');
    }

    /**
     * logradouro de cada imóvel do bairro no cadastro, pela inscrição só com
     * os dígitos. Imóvel ausente da última carga não entra.
     *
     * @return array<string,string>
     */
    private function logradourosPorInscricao(string $codigoCadastro): array
    {
        $mapa = [];
        foreach (DB::select("SELECT inscricao, logradouro FROM cadastro_externo_imoveis
                              WHERE TRIM(LEADING '0' FROM codigo_bairro) = ?
                                AND ausente_desde_carga_id IS NULL
                                AND logradouro IS NOT NULL AND logradouro <> ''",
            [ltrim($codigoCadastro, '0')]) as $c) {
            $mapa[str_replace('.', '', (string) $c->inscricao)] = $c->logradouro;
        }

        return $mapa;
    }

    /**
     * Os logradouros do cadastro num bairro — a lista oficial de onde o
     * curador escolhe o nome de um trecho de rua. Com o tipo completado, como
     * o nome dos trechos (ruasDoBairro): o combo acha o nome atual do trecho.
     *
     * @return list<string>
     */
    public function logradourosDoBairro(string $codigoCadastro): array
    {
        return DB::table('cadastro_externo_imoveis')
            ->whereRaw("TRIM(LEADING '0' FROM codigo_bairro) = ?", [ltrim($codigoCadastro, '0')])
            ->whereNull('ausente_desde_carga_id')
            ->whereNotNull('logradouro')->where('logradouro', '<>', '')
            ->distinct()->get(['logradouro', 'nome_bairro', 'codigo_bairro'])
            ->map(fn ($l) => \App\Cadastro\TipoDoLogradouro::completar($l->logradouro, $l->nome_bairro, $l->codigo_bairro))
            ->unique()->sort()->values()->all();
    }

    /**
     * Os logradouros da CIDADE TODA no cadastro imobiliário, com o tipo
     * completado como em logradourosDoBairro (24/11/2026: a rua da divisa e a
     * avenida só com fundos não têm imóvel no bairro, e faltavam na lista de
     * Nomes de rua). Guardado em cache por carga do cadastro: são milhares de
     * linhas, e a lista só muda quando a planilha é carregada de novo.
     *
     * @return list<string>
     */
    public function logradourosDaCidade(): array
    {
        $carga = (int) DB::table('cadastro_cargas')->max('id');

        return Cache::remember("ruas:logradouros-cidade:{$carga}", now()->addHours(6), fn () => DB::table('cadastro_externo_imoveis')
            ->whereNull('ausente_desde_carga_id')
            ->whereNotNull('logradouro')->where('logradouro', '<>', '')
            ->distinct()->get(['logradouro', 'nome_bairro', 'codigo_bairro'])
            ->map(fn ($l) => \App\Cadastro\TipoDoLogradouro::completar($l->logradouro, $l->nome_bairro, $l->codigo_bairro))
            ->unique()->sort()->values()->all());
    }

    /**
     * Lotes de OUTROS bairros em volta deste — o que a fusão do contorno não
     * pode engolir, com folga de ~300 m.
     *
     * O recorte é por GRUPO de lotes, e não a extensão do bairro inteiro: os
     * poucos lotes do Parque Industrial a 4 km do corpo esticavam a extensão
     * até cobrir a cidade, e o navegador recebia 30 mil lotes (27/12/2026).
     *
     * @return array<int,object> geojson
     */
    public function lotesVizinhos(string $bairro): array
    {
        // Uma consulta por retângulo: juntas num OR, o MySQL larga o índice
        // espacial e lê a tabela inteira (18 s contra 4 s em produção).
        $vizinhos = [];
        foreach ($this->caixasDosLotes($bairro, 0.003) as $c) {   // ~300 m
            foreach (DB::select('SELECT id, ST_AsGeoJSON(geom) AS geojson FROM lotes
                                  WHERE ' . self::SO_ATIVOS . ' AND terreno_id IS NULL AND bairro <> ?
                                    AND MBRIntersects(geom, ST_GeomFromText(?, 4326, \'axis-order=long-lat\'))',
                [$bairro, $this->retangulo(...$c)]) as $l) {
                $vizinhos[$l->id] = $l;   // o lote que toca dois retângulos vem uma vez só
            }
        }

        return array_values($vizinhos);
    }

    /**
     * Os retângulos que cobrem os lotes ativos do bairro, cada lote com a folga
     * em volta. Os que se tocam viram um só: bairro compacto dá um retângulo,
     * bairro espalhado dá um por grupo de lotes.
     *
     * @return list<array{0:float,1:float,2:float,3:float}>  oeste, sul, leste, norte
     */
    private function caixasDosLotes(string $bairro, float $folga): array
    {
        $caixas = [];
        foreach (DB::select('SELECT ST_AsGeoJSON(geom) AS geojson FROM lotes
                              WHERE ' . self::SO_ATIVOS . ' AND bairro = ?', [$bairro]) as $l) {
            $anel = json_decode($l->geojson, true)['coordinates'][0];
            $x = array_column($anel, 0);
            $y = array_column($anel, 1);
            $c = [min($x) - $folga, min($y) - $folga, max($x) + $folga, max($y) + $folga];
            // Junta com as que ela toca; a caixa cresce e pode alcançar outras.
            do {
                $juntou = false;
                foreach ($caixas as $i => $o) {
                    if ($c[0] <= $o[2] && $o[0] <= $c[2] && $c[1] <= $o[3] && $o[1] <= $c[3]) {
                        $c = [min($c[0], $o[0]), min($c[1], $o[1]), max($c[2], $o[2]), max($c[3], $o[3])];
                        unset($caixas[$i]);
                        $juntou = true;
                    }
                }
            } while ($juntou);
            $caixas[] = $c;
        }

        return array_values($caixas);
    }

    /**
     * Os contornos gravados, já em GeoJSON, com a área medida pelo banco.
     *
     * @return array<int,object>
     */
    public function contornosDosBairros(): array
    {
        return DB::select('SELECT nome, codigo, raio_m, lotes_contados, contorno_em, isolados, editado_manual, editado_em,
                                  ST_Area(geom) AS area_m2, ST_AsGeoJSON(geom) AS geojson
                             FROM bairros');
    }

    /**
     * Situação dos lotes de cada bairro hoje: quantos ativos, quantos publicados
     * e a alteração mais recente — o que diz se o contorno ainda vale.
     *
     * @return array<string,object> por nome do bairro
     */
    public function situacaoDosBairros(): array
    {
        $r = DB::select("SELECT bairro, COUNT(*) AS ativos, SUM(em_revisao = 0) AS publicados,
                                MAX(updated_at) AS alterado_em
                           FROM lotes WHERE situacao = 'ativo' AND bairro IS NOT NULL GROUP BY bairro");

        return collect($r)->keyBy('bairro')->all();
    }

    /**
     * "O lote toca o contorno?" — conferido NO PLANO (SRID 0), e não em
     * coordenada geográfica.
     *
     * O `ST_Intersects` geográfico do MySQL 8.0 (SRID 4326) ERRA com polígono
     * grande: em 04/10/2026, no Jd. Esperança, ele respondeu "não toca" para 6
     * lotes inteiramente dentro do contorno — os mesmos para os quais o
     * `ST_Distance` devolvia 0 m. O contorno era recusado ("deixa de fora 6
     * dos 362"), os lotes apontados estavam no lugar certo, e não havia raio
     * que resolvesse. Aconteceu em seis bairros.
     *
     * Tirar o SRID dos DOIS lados compara longitude e latitude como x e y.
     * Para saber se uma figura está dentro da outra isso é exato na escala de
     * um bairro (a distorção do grau afeta medida, não inclusão), e é o mesmo
     * cálculo que o navegador faz ao gerar o contorno (JSTS).
     *
     * O parâmetro é o GeoJSON do contorno.
     */
    private const TOCA_O_CONTORNO = 'ST_Intersects(ST_SRID(geom, 0), ST_SRID(ST_GeomFromGeoJSON(?, 1, 4326), 0))';

    /**
     * Confere um contorno antes de gravar: válido, multipolígono em 4326, e
     * quantos lotes ativos do bairro ele NÃO toca.
     *
     * @return array{valido:bool, tipo:string, area_m2:float, fora:int, total:int}
     */
    public function conferirContorno(string $bairro, string $geojson): array
    {
        $g = DB::selectOne('SELECT ST_IsValid(g) AS valido, ST_GeometryType(g) AS tipo, ST_Area(g) AS area
                              FROM (SELECT ST_GeomFromGeoJSON(?, 1, 4326) g) t', [$geojson]);
        $c = DB::selectOne('SELECT COUNT(*) AS total,
                                   SUM(NOT ' . self::TOCA_O_CONTORNO . ') AS fora
                              FROM lotes WHERE ' . self::SO_ATIVOS . ' AND bairro = ?', [$geojson, $bairro]);

        return [
            'valido'  => (bool) $g->valido,
            'tipo'    => (string) $g->tipo,
            'area_m2' => (float) $g->area,
            'fora'    => (int) $c->fora,
            'total'   => (int) $c->total,
        ];
    }

    /**
     * QUAIS lotes ativos do bairro o contorno não toca. "Deixa de fora 14" sem
     * dizer quais manda o curador caçar no mapa um lote que pode estar a
     * quilômetros dali — é justamente o que ele não está vendo.
     *
     * @return list<array{id:int, quadra:?string, lote:?string}>
     */
    public function lotesForaDoContorno(string $bairro, string $geojson, int $limite = 60): array
    {
        return array_map(fn ($l) => ['id' => (int) $l->id, 'quadra' => $l->quadra, 'lote' => $l->numero_lote],
            DB::select('SELECT id, quadra, numero_lote FROM lotes
                         WHERE ' . self::SO_ATIVOS . ' AND bairro = ?
                           AND NOT ' . self::TOCA_O_CONTORNO . '
                         ORDER BY ' . \App\Support\NumeroDoLote::ORDEM . ' LIMIT ' . max(1, $limite), [$bairro, $geojson]));
    }

    /**
     * Grava (ou substitui) o contorno de um bairro.
     *
     * A hora vem da APLICAÇÃO, e não do NOW() do MySQL: é com o `updated_at`
     * dos lotes — escrito pela aplicação — que ela é comparada para dizer se o
     * contorno ficou desatualizado, e os dois relógios podem estar em fusos
     * diferentes.
     */
    public function gravarContorno(string $bairro, ?string $codigo, string $geojson, float $raio, int $lotes, array $isolados, ?int $usuario): void
    {
        $agora = now()->toDateTimeString();
        DB::statement('INSERT INTO bairros (nome, codigo, geom, raio_m, lotes_contados, contorno_em, gerado_por, isolados, created_at, updated_at)
                       VALUES (?, ?, ST_GeomFromGeoJSON(?, 1, 4326), ?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE codigo = VALUES(codigo), geom = VALUES(geom), raio_m = VALUES(raio_m),
                              lotes_contados = VALUES(lotes_contados), contorno_em = VALUES(contorno_em),
                              gerado_por = VALUES(gerado_por), isolados = VALUES(isolados), updated_at = VALUES(updated_at)',
            [$bairro, $codigo, $geojson, $raio, $lotes, $agora, $usuario, json_encode($isolados), $agora, $agora]);
    }

    /**
     * Substitui as quadras de um bairro pelas recém-calculadas. Quadra que
     * sumiu (unificada, renumerada) sai junto: o bairro inteiro é regravado.
     *
     * Cada quadra passa pelo ST_IsValid antes de entrar. A inválida (ou que o
     * banco nem consegue ler) fica de fora e é contada — uma quadra ruim não pode impedir o contorno do
     * bairro, que é o que o mapa afastado mais precisa.
     *
     * @param  list<array{numero:string, geojson:string, lat:float, lon:float, lotes:int}>  $quadras
     * @return array{gravadas:int, invalidas:list<string>}
     */
    public function gravarQuadras(string $bairro, array $quadras): array
    {
        $agora = now()->toDateTimeString();
        $bairroId = DB::table('bairros')->where('nome', $bairro)->value('id');
        DB::table('quadras')->where('bairro', $bairro)->delete();

        $invalidas = [];
        foreach ($quadras as $q) {
            try {
                $valida = DB::selectOne('SELECT ST_IsValid(ST_GeomFromGeoJSON(?, 1, 4326)) AS v', [$q['geojson']])->v ?? 0;
            } catch (\Illuminate\Database\QueryException) {
                $valida = 0;   // coordenada fora de faixa ou documento malformado
            }
            if (! $valida) {
                $invalidas[] = $q['numero'];
                continue;
            }
            DB::insert('INSERT INTO quadras (bairro_id, bairro, numero, geom, rotulo_lat, rotulo_lon, lotes_contados, created_at, updated_at)
                        VALUES (?, ?, ?, ST_GeomFromGeoJSON(?, 1, 4326), ?, ?, ?, ?, ?)',
                [$bairroId, $bairro, \App\Support\NumeroDoLote::normalizar((string) $q['numero']), $q['geojson'], $q['lat'], $q['lon'], $q['lotes'], $agora, $agora]);
        }

        return ['gravadas' => count($quadras) - count($invalidas), 'invalidas' => $invalidas];
    }

    /**
     * As quadras de um bairro, para o mapa na escala do bairro. Precisão de
     * 7 casas (~1 cm): o desenho é de contorno, e cada casa a mais é peso.
     *
     * @return array<int,object> numero, lat, lon, geojson
     */
    public function quadrasDoBairro(string $bairro): array
    {
        return DB::select('SELECT numero, rotulo_lat AS lat, rotulo_lon AS lon, ST_AsGeoJSON(geom, 7) AS geojson
                             FROM quadras WHERE bairro = ? ORDER BY CAST(numero AS UNSIGNED), numero', [$bairro]);
    }

    /**
     * O desenho de todas as quadras, 6 casas (10 cm): a silhueta do mapa afastado.
     *
     * @return array<int,object> bairro, geojson
     */
    public function silhuetaDasQuadras(): array
    {
        return DB::select('SELECT bairro, ST_AsGeoJSON(geom, 6) AS geojson FROM quadras ORDER BY bairro');
    }

    /**
     * Substitui os trechos de rua GERADOS de um bairro. Os manuais
     * (`ruas_manuais`) valem por cima, na leitura; aqui só passam para o
     * desenho dos trechos novos (TrechosDeRua::reconciliar).
     *
     * @param  list<array{nome:?string, de:array{0:float,1:float}, ate:array{0:float,1:float}}>  $trechos
     */
    public function gravarRuas(string $bairro, array $trechos): array
    {
        // Cada trecho perde o que passa por dentro de lote (ver trechoForaDeLotes).
        $partes = [];
        $descartados = $recortados = 0;
        // Na casa do banco (7 decimais): o manual que copia o gerado tem de
        // ser IGUAL a ele na próxima reconciliação.
        $r7 = fn (array $p) => [round((float) $p[0], 7), round((float) $p[1], 7)];
        foreach ($trechos as $t) {
            $p = $this->trechoForaDeLotes($t['de'], $t['ate']);
            if (! $p) {
                $descartados++;
            } elseif (count($p) > 1 || $p[0] !== [$t['de'], $t['ate']]) {
                $recortados++;
            }
            foreach ($p as [$de, $ate]) {
                $partes[] = ['nome' => $t['nome'], 'de' => $r7($de), 'ate' => $r7($ate)];
            }
        }
        $trechos = $partes;
        $agora = now()->toDateTimeString();
        DB::table('ruas_trechos')->where('bairro', $bairro)->delete();
        foreach (array_chunk($trechos, 500) as $bloco) {
            DB::table('ruas_trechos')->insert(array_map(fn ($t) => [
                'bairro' => $bairro, 'nome' => $t['nome'],
                'de_lat' => $t['de'][0], 'de_lon' => $t['de'][1], 'ate_lat' => $t['ate'][0], 'ate_lon' => $t['ate'][1],
                'created_at' => $agora, 'updated_at' => $agora,
            ], $bloco));
        }

        // Os manuais passam para o desenho novo.
        $ponto = fn ($l, $p) => [(float) $l->{$p . '_lat'}, (float) $l->{$p . '_lon'}];
        $manuais = DB::table('ruas_manuais')->where('bairro', $bairro)->get()
            ->map(fn ($l) => ['id' => (int) $l->id, 'nome' => $l->nome, 'oculto' => (bool) $l->oculto,
                'excluido' => (bool) ($l->excluido ?? false), 'ajustado' => (bool) ($l->ajustado ?? false), 'user_id' => $l->user_id,
                'de' => $ponto($l, 'de'), 'ate' => $ponto($l, 'ate')])->all();
        $rec =\App\Cadastro\TrechosDeRua::reconciliar($trechos, $manuais);
        foreach (array_chunk($rec['apagar'], 500) as $ids) {
            DB::table('ruas_manuais')->whereIn('id', $ids)->delete();
        }
        foreach (array_chunk($rec['novos'], 500) as $bloco) {
            DB::table('ruas_manuais')->insert(array_map(fn ($m) => [
                'bairro' => $bairro, 'nome' => $m['nome'], 'oculto' => $m['oculto'], 'excluido' => $m['excluido'],
                'de_lat' => $m['de'][0], 'de_lon' => $m['de'][1], 'ate_lat' => $m['ate'][0], 'ate_lon' => $m['ate'][1],
                'user_id' => $m['user_id'], 'created_at' => $agora, 'updated_at' => $agora,
            ], $bloco));
        }

        return ['gravados' => count($trechos), 'descartados' => $descartados, 'recortados' => $recortados,
            'manuais_passados' => $rec['passados'], 'manuais_descartados' => $rec['descartados']];
    }

    /** Recuo para dentro do lote: a linha que só encosta na divisa não conta. */
    private const RECUO_LOTE_GRAUS = 0.000015; // ~1,6 m

    /** Pedaço fora de lote menor que isto não é rua (sobra de esquina). */
    private const PEDACO_MINIMO_M = 6.0;

    /**
     * O TRECHO MENOS O QUE PASSA POR DENTRO DE LOTE (22/11/2026). O trecho
     * gerado é uma reta por lado de quadra; onde a quadra encosta direto em
     * outra (sem rua no meio), a reta seguia por cima dos lotes da vizinha —
     * a R. Rio de Janeiro do Jardim Maringá passava 40 m dentro dos lotes nas
     * duas pontas. Aqui o trecho é cortado em cada lote ativo que ele atravessa
     * (de qualquer bairro) e ficam só os pedaços na rua, de pelo menos 6 m.
     * Vazio = o trecho inteiro está em lote (dois loteamentos encostados pelos
     * fundos). Devolve o próprio trecho, intacto, quando não toca lote — o
     * manual que o cobre continua achando-o (TrechosDeRua::cobre).
     *
     * O lote entra com recuo de ~1,6 m: o trecho que corre pela divisa (o
     * gerado no lado da quadra, antes da autocuradoria) não é cortado.
     *
     * @return list<array{0:array{0:float,1:float},1:array{0:float,1:float}}>  [de, ate] em [lat, lon]
     */
    public function trechoForaDeLotes(array $de, array $ate): array
    {
        $linha = sprintf('LINESTRING(%.7F %.7F, %.7F %.7F)', $de[1], $de[0], $ate[1], $ate[0]);
        $cortes = DB::select(
            "SELECT ST_AsText(ST_Intersection(ST_Buffer(ST_SRID(geom, 0), ?), ST_GeomFromText(?, 0))) AS x
               FROM lotes
              WHERE situacao = 'ativo'
                AND ST_Intersects(geom, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))
                AND ST_IsValid(geom)",
            [-self::RECUO_LOTE_GRAUS, $linha, $linha]
        );
        if (! $cortes) {
            return [[$de, $ate]];
        }

        // Em metros, no plano local: o parâmetro u (0..1) de cada ponto ao longo do trecho.
        $kx = 111320 * cos(deg2rad($de[0]));
        $vx = ($ate[1] - $de[1]) * $kx;
        $vy = ($ate[0] - $de[0]) * 110574;
        $len = hypot($vx, $vy);
        if ($len < 0.5) {
            return [];
        }
        $u = fn (float $lon, float $lat) => ((($lon - $de[1]) * $kx) * $vx + (($lat - $de[0]) * 110574) * $vy) / ($len * $len);

        $dentro = [];
        foreach ($cortes as $c) {
            // Cada linha do resultado (LINESTRING ou partes de MULTILINESTRING/
            // GEOMETRYCOLLECTION); ponto solto é só toque, não conta.
            preg_match_all('/\(([-\d. ,]+)\)/', (string) $c->x, $grupos);
            foreach ($grupos[1] as $g) {
                $us = array_map(fn ($par) => $u(...array_map('floatval', preg_split('/\s+/', trim($par)))), explode(',', $g));
                if (count($us) > 1 && (max($us) - min($us)) * $len >= 1.0) {
                    $dentro[] = [max(0.0, min($us)), min(1.0, max($us))];
                }
            }
        }
        if (! $dentro) {
            return [[$de, $ate]];
        }

        // O que sobra de [0, 1] tirando os intervalos dentro de lote.
        usort($dentro, fn ($a, $b) => $a[0] <=> $b[0]);
        $livres = [];
        $cursor = 0.0;
        foreach ($dentro as [$a, $b]) {
            if ($a > $cursor) {
                $livres[] = [$cursor, $a];
            }
            $cursor = max($cursor, $b);
        }
        if ($cursor < 1.0) {
            $livres[] = [$cursor, 1.0];
        }
        $ponto = fn (float $f) => [round($de[0] + ($ate[0] - $de[0]) * $f, 7), round($de[1] + ($ate[1] - $de[1]) * $f, 7)];

        return array_values(array_map(
            fn ($l) => [$l[0] == 0.0 ? $de : $ponto($l[0]), $l[1] == 1.0 ? $ate : $ponto($l[1])],
            array_filter($livres, fn ($l) => ($l[1] - $l[0]) * $len >= self::PEDACO_MINIMO_M)
        ));
    }

    /**
     * Os trechos de rua de um bairro, os gerados com os manuais por cima (ver
     * App\Cadastro\TrechosDeRua). O nome sai com o tipo (R., AV.…), que o
     * cadastro às vezes não traz — o gravado continua como veio.
     *
     * @return list<array{id:?int, nome:?string, de:array, ate:array, origem:string}>
     */
    public function ruasDoBairro(string $bairro): array
    {
        $ponto = fn ($l, $p) => [(float) $l->{$p . '_lat'}, (float) $l->{$p . '_lon'}];

        $gerados = DB::table('ruas_trechos')->where('bairro', $bairro)->orderBy('id')->get()
            ->map(fn ($l) => ['nome' => $l->nome, 'de' => $ponto($l, 'de'), 'ate' => $ponto($l, 'ate')])->all();
        $manuais = DB::table('ruas_manuais')->where('bairro', $bairro)->orderBy('id')->get()
            ->map(fn ($l) => ['id' => (int) $l->id, 'nome' => $l->nome, 'oculto' => (bool) $l->oculto, 'excluido' => (bool) ($l->excluido ?? false),
                'de' => $ponto($l, 'de'), 'ate' => $ponto($l, 'ate')])->all();

        return array_map(fn ($t) => ['nome' => \App\Cadastro\TipoDoLogradouro::completar($t['nome'], $bairro)] + $t,
            \App\Cadastro\TrechosDeRua::combinar($gerados, $manuais));
    }

    /** Quantas quadras cada bairro tem gravadas. @return array<string,int> */
    public function quadrasPorBairro(): array
    {
        return collect(DB::select('SELECT bairro, COUNT(*) AS n FROM quadras GROUP BY bairro'))
            ->mapWithKeys(fn ($l) => [$l->bairro => (int) $l->n])->all();
    }

    public function criarComGeometria(array $atributos, string $geojson): int
    {
        // "4" e "04" são o mesmo lote: grava numa grafia só (NumeroDoLote).
        if (array_key_exists('quadra', $atributos)) {
            $atributos['quadra'] = \App\Support\NumeroDoLote::normalizar($atributos['quadra']);
        }
        if (array_key_exists('numero_lote', $atributos)) {
            $atributos['numero_lote'] = \App\Support\NumeroDoLote::normalizar($atributos['numero_lote']);
        }
        if (array_key_exists('chave', $atributos)) {
            $atributos['chave'] = \App\Support\NumeroDoLote::naChave($atributos['chave']);
        }
        $colunas = array_keys($atributos);
        $marcas  = array_fill(0, count($colunas), '?');

        DB::insert(
            'INSERT INTO lotes (' . implode(', ', $colunas) . ', geom, created_at, updated_at)
             VALUES (' . implode(', ', $marcas) . ', ST_GeomFromGeoJSON(?, 1, 4326), ?, ?)',
            [...array_values($atributos), $geojson, now(), now()]
        );

        return (int) DB::getPdo()->lastInsertId();
    }

    /**
     * Troca o desenho de um lote, com a área de grade dele, SEM auditoria —
     * quem chama responde por isso. Hoje é só a correção da carga inicial pelo
     * levantamento de 2022 (gis:desmembramentos-levantamento --redesenhar).
     *
     * @return float a área nova, em m² de grade
     */
    public function trocarGeometriaSemTrilha(int $id, string $geojson): float
    {
        $area = round($this->areaDoGeoJson($geojson), 2);
        DB::update('UPDATE lotes SET geom = ST_GeomFromGeoJSON(?, 1, 4326), area_gis_m2 = ?, updated_at = ? WHERE id = ?',
            [$geojson, $area, now(), $id]);

        return $area;
    }
}
