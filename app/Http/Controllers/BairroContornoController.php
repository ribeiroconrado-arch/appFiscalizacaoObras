<?php

namespace App\Http\Controllers;

use App\Cadastro\BairrosDoDesenho;
use App\Repositories\LoteRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * O contorno de cada bairro — a linha tracejada que o mapa mostra sempre, e que
 * vira o desenho principal quando o mapa está afastado demais para os lotes —
 * e, gerado junto, o contorno de cada QUADRA do bairro, que o mapa mostra na
 * escala do bairro no lugar das linhas de lote.
 *
 * O CÁLCULO acontece no navegador do curador (public/js/bairros-contorno.js):
 * união dos lotes e fechamento de R metros com JSTS. Aqui fica o que o
 * servidor faz bem — servir, conferir e gravar —, porque o ST_Buffer negativo
 * do MySQL corrompe multipolígono grande (ver LoteRepository).
 */
class BairroContornoController extends Controller
{
    /** Fração mínima dos lotes do bairro que o contorno precisa tocar. */
    private const COBERTURA_MINIMA = 0.99;

    /** Teto de quadras num envio — o maior loteamento da base tem pouco mais de 100. */
    private const MAX_QUADRAS = 2000;

    /** Teto de trechos de rua num envio: ~4 lados por quadra, com folga. */
    private const MAX_TRECHOS = 8000;

    /** O código do bairro no cadastro municipal, pelo nome do desenho. */
    private function codigoNoCadastro(string $bairro): ?string
    {
        return (new BairrosDoDesenho())->codigos()[BairrosDoDesenho::chave($bairro)] ?? null;
    }

    public function __construct(private LoteRepository $lotes) {}

    /** Quem gera: o curador, ou o administrador (é ele quem publica a importação). */
    private function podeGerar(Request $r): bool
    {
        return $r->user()->podeCurarCadastro() || $r->user()->isAdmin();
    }

    /**
     * GET /api/mapa/bairros — os contornos, para o mapa de todos.
     *
     * "Desatualizado" é calculado aqui, comparando o que o contorno contou com
     * os lotes de hoje: nenhuma ferramenta da curadoria precisa avisar.
     */
    public function index(Request $r): JsonResponse
    {
        $nomes = new BairrosDoDesenho();
        $situacao = $this->lotes->situacaoDosBairros();
        $quadras = $this->lotes->quadrasPorBairro();
        $curador = $this->podeGerar($r);

        $feicoes = [];
        $comContorno = [];
        foreach ($this->lotes->contornosDosBairros() as $b) {
            $s = $situacao[$b->nome] ?? null;
            $comContorno[$b->nome] = true;
            // Contorno de bairro que ficou SEM LOTE NENHUM (a importação dele
            // foi excluída ou descartada) não vai ao mapa de ninguém: a linha
            // e o nome ficariam desenhados em volta do vazio.
            if (! $s) {
                continue;
            }
            // Bairro só com lotes em revisão ainda não existe para quem não revisa.
            if (! $curador && (! $s || (int) $s->publicados === 0)) {
                continue;
            }
            $desatualizado = ! $s || (int) $s->ativos !== (int) $b->lotes_contados
                || ($s->alterado_em && $b->contorno_em && strtotime($s->alterado_em) > strtotime($b->contorno_em));

            $feicoes[] = [
                'type'       => 'Feature',
                'geometry'   => json_decode($b->geojson),
                'properties' => [
                    'nome'          => $b->nome,
                    'nome_oficial'  => $nomes->oficial($b->nome),
                    // Só rótulo do mapa; `nome` continua sendo a chave.
                    'apelido'       => $nomes->apelido($b->nome),
                    'abreviacao'    => $nomes->abreviacao($b->nome),
                    // Para o balão do bairro: o código do cadastro e o ato que o aprovou.
                    'codigo'        => $nomes->codigos()[BairrosDoDesenho::chave($b->nome)] ?? null,
                    'ato_aprovacao' => $nomes->aprovacao($b->nome)['ato'],
                    'data_aprovacao' => $nomes->aprovacao($b->nome)['data'],
                    // Os demais atos (ampliações, etapas…), para o "+ 3 ampliações" do balão.
                    'outros_atos'   => $nomes->aprovacao($b->nome)['outros'],
                    'area_ha'       => round((float) $b->area_m2 / 10000, 2),
                    'desatualizado' => $desatualizado,
                    'contorno_em'   => $b->contorno_em ? date('d/m/Y H:i', strtotime($b->contorno_em)) : null,
                    'raio_m'        => (float) $b->raio_m,
                    'isolados'      => json_decode($b->isolados ?? '[]', true) ?: [],
                    // O mapa só pede /api/mapa/quadras de bairro que as tem.
                    'quadras'       => $quadras[$b->nome] ?? 0,
                    // Editado à mão (EdicaoDeContorno): gerar de novo pede confirmação.
                    'editado_manual' => (bool) ($b->editado_manual ?? false),
                    'editado_em'    => ! empty($b->editado_em) ? date('d/m/Y H:i', strtotime($b->editado_em)) : null,
                ],
            ];
        }

        return response()->json([
            'type'     => 'FeatureCollection',
            'features' => $feicoes,
            // Para a lista da curadoria: bairros com lote e ainda sem contorno.
            'sem_contorno' => $curador
                ? array_values(array_filter(array_keys($situacao), fn ($n) => ! isset($comContorno[$n])))
                : [],
        ]);
    }

    /** GET /api/bairros/lotes?bairro= — os lotes do bairro, para o cálculo no navegador. */
    // ── EDIÇÃO À MÃO (vértices) ─────────────────────────────────

    /** POST /api/bairros/contorno/conferir-edicao — as três regras, sem gravar. */
    public function conferirEdicao(Request $r, \App\Services\EdicaoDeContorno $svc): JsonResponse
    {
        if (! $this->podeGerar($r)) {
            return response()->json(['message' => 'Editar o contorno do bairro é do curador do cadastro.'], 403);
        }
        $d = $this->validarEdicao($r);
        try {
            $c = $svc->conferir($d['bairro'], $d['geometry']);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'O banco não aceitou o contorno: coordenada fora de faixa ou documento inválido.'], 422);
        }

        return response()->json($c + ['motivo' => $c['pode'] ? null : $svc->motivo($c)]);
    }

    /** PUT /api/bairros/contorno/edicao — grava, se as três regras fecham. */
    public function gravarEdicao(Request $r, \App\Services\EdicaoDeContorno $svc): JsonResponse
    {
        if (! $this->podeGerar($r)) {
            return response()->json(['message' => 'Editar o contorno do bairro é do curador do cadastro.'], 403);
        }
        $d = $this->validarEdicao($r);
        try {
            $c = $svc->gravar($d['bairro'], $d['geometry'], $r->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => sprintf('Contorno de %s gravado: %s ha. O anterior fica guardado para desfazer.',
            $d['bairro'], number_format($c['area_m2'] / 10000, 2, ',', '.'))]);
    }

    /** POST /api/bairros/contorno/desfazer-edicao — volta o contorno de antes. */
    public function desfazerEdicao(Request $r, \App\Services\EdicaoDeContorno $svc): JsonResponse
    {
        if (! $this->podeGerar($r)) {
            return response()->json(['message' => 'Editar o contorno do bairro é do curador do cadastro.'], 403);
        }
        $d = $r->validate(['bairro' => ['required', 'string', 'max:120']]);
        try {
            $svc->desfazer($d['bairro']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Contorno de {$d['bairro']} voltou ao anterior."]);
    }

    /** @return array{bairro:string, geometry:array<string,mixed>} */
    private function validarEdicao(Request $r): array
    {
        return $r->validate([
            'bairro'               => ['required', 'string', 'max:120', 'exists:bairros,nome'],
            'geometry'             => ['required', 'array'],
            'geometry.type'        => ['required', 'in:Polygon,MultiPolygon'],
            'geometry.coordinates' => ['required', 'array'],
        ]);
    }

    public function lotes(Request $r): JsonResponse
    {
        if (! $this->podeGerar($r)) {
            return response()->json(['message' => 'Gerar o contorno do bairro é do curador do cadastro.'], 403);
        }
        $d = $r->validate(['bairro' => ['required', 'string', 'max:120']]);

        $codigo = $this->codigoNoCadastro($d['bairro']);

        return response()->json([
            'bairro' => $d['bairro'],
            // Sem cadastro amarrado não há logradouro: o contorno e as quadras
            // saem do mesmo jeito, os nomes de rua não.
            'cadastro' => $codigo !== null,
            'lotes'  => array_map(fn ($l) => ['id' => (int) $l->id, 'quadra' => $l->quadra,
                'logradouro' => $l->logradouro, 'geometry' => json_decode($l->geojson)],
                $this->lotes->lotesDoBairro($d['bairro'], $codigo)),
            // O que a fusão não pode engolir: lotes de outros bairros em volta.
            'vizinhos' => array_map(fn ($l) => json_decode($l->geojson), $this->lotes->lotesVizinhos($d['bairro'])),
        ]);
    }

    /** POST /api/bairros/contorno — confere e grava o contorno calculado no navegador. */
    public function gravar(Request $r): JsonResponse
    {
        if (! $this->podeGerar($r)) {
            return response()->json(['message' => 'Gerar o contorno do bairro é do curador do cadastro.'], 403);
        }
        if ($r->boolean('so_ruas')) {
            return $this->gravarSoRuas($r);
        }
        $d = $r->validate([
            'bairro'               => ['required', 'string', 'max:120', 'exists:lotes,bairro'],
            'geometry'             => ['required', 'array'],
            'geometry.type'        => ['required', 'in:MultiPolygon'],
            'geometry.coordinates' => ['required', 'array'],
            'raio_m'               => ['required', 'numeric', 'min:0', 'max:200'],
            'lotes_contados'       => ['required', 'integer', 'min:1'],
            'isolados'             => ['nullable', 'array'],
            'isolados.*'           => ['integer'],
            // As quadras vêm no mesmo envio: são do mesmo cálculo, sobre os
            // mesmos lotes, e gravadas juntas nunca ficam de idades diferentes.
            'quadras'                        => ['nullable', 'array', 'max:' . self::MAX_QUADRAS],
            'quadras.*.numero'               => ['required', 'string', 'max:20'],
            'quadras.*.geometry'             => ['required', 'array'],
            'quadras.*.geometry.type'        => ['required', 'in:MultiPolygon'],
            'quadras.*.geometry.coordinates' => ['required', 'array'],
            'quadras.*.rotulo'               => ['required', 'array', 'size:2'],
            'quadras.*.rotulo.*'             => ['numeric', 'between:-180,180'],
            'quadras.*.lotes'                => ['required', 'integer', 'min:1'],
            // Os trechos de rua, do mesmo cálculo. `nome` nulo é trecho em que
            // o voto dos lotes não decidiu — a ferramenta mostra em vermelho.
            'ruas'          => ['nullable', 'array', 'max:' . self::MAX_TRECHOS],
            'ruas.*.nome'   => ['nullable', 'string', 'max:180'],
            'ruas.*.de'     => ['required', 'array', 'size:2'],
            'ruas.*.de.*'   => ['numeric', 'between:-180,180'],
            'ruas.*.ate'    => ['required', 'array', 'size:2'],
            'ruas.*.ate.*'  => ['numeric', 'between:-180,180'],
        ]);

        // CONTORNO EDITADO À MÃO: gerar pelo raio apagaria a edição. Só com
        // a confirmação de quem gera — e o editado vai para o histórico,
        // de onde o "Desfazer" o devolve.
        $editado = (bool) DB::table('bairros')->where('nome', $d['bairro'])->value('editado_manual');
        if ($editado && ! $r->boolean('sobrescrever_edicao')) {
            return response()->json(['codigo' => 'editado_manual',
                'message' => "O contorno de {$d['bairro']} foi editado à mão. Gerar de novo pelo raio substitui a edição."], 409);
        }

        $geojson = json_encode($d['geometry']);
        try {
            $c = $this->lotes->conferirContorno($d['bairro'], $geojson);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'O banco não aceitou o contorno: coordenada fora de faixa ou documento inválido.'], 422);
        }

        if (! $c['valido']) {
            return response()->json(['message' => 'O contorno calculado é inválido (linhas se cruzando). Tente outro raio.'], 422);
        }
        if ($c['total'] > 0 && ($c['total'] - $c['fora']) / $c['total'] < self::COBERTURA_MINIMA) {
            return response()->json(['message' => sprintf(
                'O contorno deixa de fora %d dos %d lotes do bairro. Eles estão listados na linha do bairro: '
                . 'veja cada um no mapa, e aumente o raio ou corrija os que estiverem fora do lugar.',
                $c['fora'], $c['total']),
                // QUAIS são — a tela os lista com link para o mapa.
                'fora' => $this->lotes->lotesForaDoContorno($d['bairro'], $geojson)], 422);
        }

        $codigo = $this->codigoNoCadastro($d['bairro']);
        $ruasGravadas = null;
        $q = DB::transaction(function () use ($d, $codigo, $geojson, $r, $editado, &$ruasGravadas) {
            if (array_key_exists('ruas', $d)) {
                $ruasGravadas = $this->lotes->gravarRuas($d['bairro'], array_map(fn ($t) => [
                    'nome' => isset($t['nome']) && trim($t['nome']) !== '' ? trim($t['nome']) : null,
                    'de'   => [(float) $t['de'][0], (float) $t['de'][1]],
                    'ate'  => [(float) $t['ate'][0], (float) $t['ate'][1]],
                ], $d['ruas'] ?? []));
            }

            if ($editado) {
                app(\App\Services\EdicaoDeContorno::class)->guardarAntesDeGerar($d['bairro'], $r->user()->id);
            }
            $this->lotes->gravarContorno($d['bairro'], $codigo, $geojson, (float) $d['raio_m'],
                (int) $d['lotes_contados'], $d['isolados'] ?? [], $r->user()->id);
            DB::table('bairros')->where('nome', $d['bairro'])->update(['editado_manual' => false]);

            // Sem `quadras` no envio (cliente antigo em cache), as gravadas ficam.
            return array_key_exists('quadras', $d)
                ? $this->lotes->gravarQuadras($d['bairro'], array_map(fn ($q) => [
                    'numero'  => $q['numero'],
                    'geojson' => json_encode($q['geometry']),
                    'lat'     => (float) $q['rotulo'][0],
                    'lon'     => (float) $q['rotulo'][1],
                    'lotes'   => (int) $q['lotes'],
                ], $d['quadras'] ?? []))
                : null;
        });

        $msg = sprintf('Contorno de %s gravado: %s ha', $d['bairro'], number_format($c['area_m2'] / 10000, 2, ',', '.'));
        if ($q) {
            $msg .= $q['gravadas'] === 1 ? ', com 1 quadra' : sprintf(', com %d quadras', $q['gravadas']);
            if ($q['invalidas']) {
                $msg .= sprintf('. %d quadra(s) com desenho inválido ficaram sem contorno: %s',
                    count($q['invalidas']), implode(', ', $q['invalidas']));
            }
        }
        if (array_key_exists('ruas', $d)) {
            $msg .= $this->mensagemDasRuas($codigo, $d['ruas'] ?? [], $ruasGravadas);
        }

        return response()->json([
            'message' => $msg . '.',
            'area_ha' => round($c['area_m2'] / 10000, 2),
            'fora'    => $c['fora'],
            'quadras' => $q['gravadas'] ?? null,
            'quadras_invalidas' => $q['invalidas'] ?? [],
        ]);
    }

    /**
     * "Refazer nomes de rua" (todos os bairros): grava só os trechos de rua,
     * sem tocar no contorno nem nas quadras — o contorno editado à mão fica
     * como está. Os informados à mão passam para o desenho novo como no "Gerar".
     */
    private function gravarSoRuas(Request $r): JsonResponse
    {
        $d = $r->validate([
            'bairro'        => ['required', 'string', 'max:120', 'exists:lotes,bairro'],
            'ruas'          => ['present', 'array', 'max:' . self::MAX_TRECHOS],
            'ruas.*.nome'   => ['nullable', 'string', 'max:180'],
            'ruas.*.de'     => ['required', 'array', 'size:2'],
            'ruas.*.de.*'   => ['numeric', 'between:-180,180'],
            'ruas.*.ate'    => ['required', 'array', 'size:2'],
            'ruas.*.ate.*'  => ['numeric', 'between:-180,180'],
        ]);
        $codigo = $this->codigoNoCadastro($d['bairro']);
        $g = DB::transaction(fn () => $this->lotes->gravarRuas($d['bairro'], array_map(fn ($t) => [
            'nome' => isset($t['nome']) && trim($t['nome']) !== '' ? trim($t['nome']) : null,
            'de'   => [(float) $t['de'][0], (float) $t['de'][1]],
            'ate'  => [(float) $t['ate'][0], (float) $t['ate'][1]],
        ], $d['ruas'])));

        return response()->json([
            'message' => 'Nomes de rua de ' . $d['bairro'] . ' refeitos' . $this->mensagemDasRuas($codigo, $d['ruas'], $g) . '.',
            // Sem cadastro amarrado, sem nome é o esperado: não conta como pendência.
            'sem_nome' => $codigo === null ? 0 : count(array_filter($d['ruas'], fn ($t) => empty($t['nome']))),
            'manuais_passados' => $g['manuais_passados'] ?? 0,
            'manuais_descartados' => $g['manuais_descartados'] ?? 0,
        ]);
    }

    /** O pedaço da mensagem sobre os trechos de rua gravados (começa com ". "). */
    private function mensagemDasRuas(?string $codigo, array $ruas, ?array $ruasGravadas): string
    {
        $msg = '';
        if ($codigo === null) {
            $msg .= '. Bairro sem cadastro amarrado: nomes de rua automáticos não gerados (dá para informar à mão em Nomes de rua)';
        } else {
            $semNome = count(array_filter($ruas, fn ($t) => empty($t['nome'])));
            $rg = $ruasGravadas ?? ['gravados' => 0, 'descartados' => 0, 'recortados' => 0];
            $avisos = array_filter([
                $rg['descartados'] ? sprintf('%d dentro de lotes, descartados', $rg['descartados']) : null,
                $rg['recortados'] ? sprintf('%d cortados onde passavam por lote', $rg['recortados']) : null,
            ]);
            $msg .= sprintf('. %d trecho(s) de rua', $rg['gravados'])
                . ($avisos ? ' (' . implode('; ', $avisos) . ')' : '')
                . ($semNome ? sprintf(', %d sem nome — veja em Nomes de rua', $semNome) : '');
        }
        // Os informados à mão passam para o desenho novo (TrechosDeRua::reconciliar).
        $mp = $ruasGravadas['manuais_passados'] ?? 0;
        $md = $ruasGravadas['manuais_descartados'] ?? 0;
        if ($mp || $md) {
            $msg .= '. Nomes de rua informados à mão: ' . implode('; ', array_filter([
                $mp ? sprintf('%d passado(s) para o desenho novo', $mp) : null,
                $md ? sprintf('%d exclusão(ões) da linha antiga, que não existe mais, removida(s)', $md) : null,
            ]));
        }

        return $msg;
    }

    /**
     * GET /api/mapa/quadras?bairro= — contorno e número das quadras de um
     * bairro, para o mapa na escala do bairro. Pedido por bairro (e não por
     * área) porque é assim que o mapa os guarda: um bairro já lido não volta
     * a ser pedido.
     */
    public function quadras(Request $r): JsonResponse
    {
        $d = $r->validate(['bairro' => ['required', 'string', 'max:120']]);

        // Bairro só com lotes em revisão ainda não existe para quem não revisa.
        if (! $this->podeGerar($r)) {
            $s = $this->lotes->situacaoDosBairros()[$d['bairro']] ?? null;
            if (! $s || (int) $s->publicados === 0) {
                return response()->json(['type' => 'FeatureCollection', 'features' => []]);
            }
        }

        return response()->json([
            'type'     => 'FeatureCollection',
            'features' => array_map(fn ($q) => [
                'type'       => 'Feature',
                'geometry'   => json_decode($q->geojson),
                'properties' => ['numero' => $q->numero, 'rotulo' => [(float) $q->lat, (float) $q->lon]],
            ], $this->lotes->quadrasDoBairro($d['bairro'])),
            // Os trechos de rua vêm no mesmo pedido: o mapa já guarda por bairro.
            'ruas' => $this->lotes->ruasDoBairro($d['bairro']),
        ]);
    }

    /**
     * GET /api/mapa/quadras-silhueta — o desenho de TODAS as quadras da cidade,
     * um MultiPolygon por bairro, sem número nem rua: a silhueta do mapa
     * afastado, onde a rua é o branco entre as quadras. Um pedido só, ~100 KB
     * comprimido para ~1.500 quadras; 6 casas (10 cm) bastam de longe.
     */
    public function silhuetaDasQuadras(Request $r): JsonResponse
    {
        $curador = $this->podeGerar($r);
        $situacao = $this->lotes->situacaoDosBairros();
        $porBairro = [];
        foreach ($this->lotes->silhuetaDasQuadras() as $q) {
            // As mesmas regras do contorno (index): bairro sem lote não vai ao
            // mapa; só com lotes em revisão, só para quem revisa.
            $s = $situacao[$q->bairro] ?? null;
            if (! $s || (! $curador && (int) $s->publicados === 0)) {
                continue;
            }
            $g = json_decode($q->geojson, true);
            $polis = ($g['type'] ?? null) === 'Polygon' ? [$g['coordinates']] : ($g['coordinates'] ?? []);
            $porBairro[$q->bairro] ??= [];
            array_push($porBairro[$q->bairro], ...$polis);
        }

        return response()->json([
            'type'     => 'FeatureCollection',
            'features' => array_map(fn ($nome, $polis) => [
                'type'       => 'Feature',
                'geometry'   => ['type' => 'MultiPolygon', 'coordinates' => $polis],
                'properties' => ['bairro' => $nome],
            ], array_keys($porBairro), $porBairro),
        ]);
    }
}
