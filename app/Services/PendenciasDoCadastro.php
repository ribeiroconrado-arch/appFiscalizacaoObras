<?php

namespace App\Services;

use App\Cadastro\AreaComum;
use App\Cadastro\ErrosDoCadastro;
use App\Http\Controllers\ConferenciaBairroController;
use App\Support\InscricaoImobiliaria;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use RuntimeException;

/**
 * OS ERROS DO CADASTRO, com o andamento de cada um (tabela cadastro_pendencias)
 * — a segunda aba da conferência do bairro.
 *
 * As suspeitas saem de App\Cadastro\ErrosDoCadastro e são refeitas sozinhas a
 * cada conferência de bairro (só aquele bairro) e a cada carga do cadastro
 * (a cidade). O andamento é de quem confere:
 *
 *   aberta      a conferir;
 *   enviada     já foi ao tributário;
 *   certa       conferida, e o cadastro está certo assim (com o motivo) — volta
 *               para a lista se o tributário mudar os dados do imóvel;
 *   corrigida   o sistema fecha: deixou de ser apontada. Nunca é apagada.
 *
 * origem 'curador' é a pendência do mapa que alguém disse ser erro do cadastro:
 * sai da fila de correção do desenho e fica aqui até o cadastro mudar.
 */
class PendenciasDoCadastro
{
    public const SITUACOES = ['aberta', 'enviada', 'certa', 'corrigida'];

    /** Refaz as suspeitas de um bairro (código do cadastro) ou, sem código, da cidade. @return int quantas em aberto */
    public function atualizar(?string $codigo = null): int
    {
        $prefixos = $codigo !== null
            ? [self::prefixo($codigo)]
            : DB::table('cadastro_externo_imoveis')->whereRaw('CHAR_LENGTH(insc_digitos) = 15')
                ->selectRaw('DISTINCT LEFT(insc_digitos, 5) p')->pluck('p')
                ->merge(DB::table('cadastro_pendencias')->selectRaw('DISTINCT LEFT(inscricao, 5) p')->pluck('p'))
                ->unique()->all();
        $conferencias = $this->conferencias();
        foreach ($prefixos as $p) {
            $this->atualizarBairro((string) $p, $conferencias[(string) $p] ?? null);
        }

        return DB::table('cadastro_pendencias')->whereIn('situacao', ['aberta', 'enviada'])
            ->when($codigo !== null, fn ($q) => $q->where('inscricao', 'like', self::prefixo($codigo) . '%'))->count();
    }

    /** O mesmo, sem derrubar quem chamou: a conferência e a carga valem mesmo se isto falhar. */
    public static function atualizarSemFalhar(?string $codigo = null): void
    {
        try {
            app(self::class)->atualizar($codigo);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param array{areas:array, sem_lote:array}|null $conf */
    private function atualizarBairro(string $prefixo, ?array $conf): void
    {
        $imoveis = [];
        foreach (DB::table('cadastro_externo_imoveis')->where('insc_digitos', 'like', $prefixo . '%')
            ->whereRaw('CHAR_LENGTH(insc_digitos) = 15')->whereNull('ausente_desde_carga_id')
            ->get(['insc_digitos', 'lote', 'nome_bairro', 'isencao', 'area_terreno_m2', 'testada_m', 'medida_fundo',
                'medida_lado_direito', 'medida_lado_esquerdo', 'logradouro', 'numero_predial']) as $c) {
            $imoveis[$c->insc_digitos] = [
                'inscricao' => (string) $c->insc_digitos, 'nome_bairro' => $c->nome_bairro, 'isencao' => $c->isencao,
                'area' => $c->area_terreno_m2, 'testada' => $c->testada_m, 'fundo' => $c->medida_fundo,
                'direito' => $c->medida_lado_direito, 'esquerdo' => $c->medida_lado_esquerdo,
                'logradouro' => $c->logradouro, 'numero' => $c->numero_predial, 'lote' => $c->lote,
            ];
        }
        // Condomínio: suspeita-se da área PRÓPRIA do lote, que é a que cabe nas
        // medidas; a lançada traz junto a parte comum (App\Cadastro\AreaComum).
        $proporcao = $conf['proporcao'] ?? null;
        $proprias = $imoveis;
        if ($proporcao !== null) {
            foreach ($proprias as $i => $x) {
                if ((float) $x['area'] > 0 && ! AreaComum::inteira($x['isencao'])) {
                    $proprias[$i]['area'] = round((float) $x['area'] * $proporcao, 2);
                }
            }
        }
        $achados = ErrosDoCadastro::doBairro(array_values($proprias), $conf['areas'] ?? [], $conf['sem_lote'] ?? [], $conf !== null);

        $familias = [];
        foreach ($imoveis as $i => $x) {
            $familias[substr((string) $i, 0, 12)][] = ErrosDoCadastro::assinatura($x);
        }
        $assinatura = function (string $insc, string $tipo) use ($imoveis, $familias) {
            return in_array($tipo, ErrosDoCadastro::DA_FAMILIA, true)
                ? sha1(implode('|', $familias[substr($insc, 0, 12)] ?? []))
                : ErrosDoCadastro::assinatura($imoveis[$insc] ?? null);
        };
        $nome = collect($imoveis)->pluck('nome_bairro')->filter()->first();

        DB::transaction(function () use ($prefixo, $achados, $imoveis, $proprias, $assinatura, $nome, $conf) {
            $guardadas = DB::table('cadastro_pendencias')->where('inscricao', 'like', $prefixo . '%')
                ->lockForUpdate()->get()->keyBy('inscricao');
            // O apontado guarda o campo "lote" de quando foi apontado; o que é
            // anterior a isto (24/12/2026) passa a guardar o de agora.
            foreach ($guardadas as $insc => $g) {
                $d = json_decode($g->dados ?? '[]', true) ?: [];
                if ($g->origem === 'curador' && isset($imoveis[$insc]) && ! array_key_exists('lote', $d)) {
                    $g->dados = json_encode($d + ['lote' => $imoveis[$insc]['lote']], JSON_UNESCAPED_UNICODE);
                    DB::table('cadastro_pendencias')->where('id', $g->id)->update(['dados' => $g->dados]);
                }
            }
            $novas = [];

            foreach ($achados as $insc => $a) {
                $insc = (string) $insc;
                $x = $imoveis[$insc] ?? null;
                if ($x && (float) $x['area'] !== (float) $proprias[$insc]['area']) {
                    $a['motivo'] .= '. Áreas já sem a parte comum do condomínio; com ela, o cadastro traz '
                        . number_format((float) $x['area'], 2, ',', '.') . ' m²';
                }
                $campos = [
                    'nome_bairro' => $x['nome_bairro'] ?? $nome,
                    'tipo' => $a['tipo'], 'prioridade' => $a['prioridade'],
                    'motivo' => mb_substr($a['motivo'], 0, 400), 'conferir' => mb_substr($a['conferir'], 0, 200),
                    'dados' => json_encode($this->dados($insc, $x, $conf), JSON_UNESCAPED_UNICODE),
                    'assinatura' => $assinatura($insc, $a['tipo']),
                ];
                $g = $guardadas[$insc] ?? null;
                if (! $g) {
                    $novas[] = $campos + ['inscricao' => $insc, 'created_at' => now(), 'updated_at' => now()];
                    continue;
                }
                $mudou = $g->assinatura !== $assinatura($insc, $g->tipo) || self::loteCorrigido($g, $x);
                if ($g->origem === 'curador' && ! $mudou && $g->situacao !== 'corrigida') {
                    continue;                                        // vale o que o curador apontou
                }
                if ($g->situacao === 'corrigida' || ($mudou && $g->situacao === 'certa')) {
                    $this->mudar($g, 'aberta', $g->situacao === 'certa'
                        ? 'O cadastro mudou depois de conferido' : 'Voltou a ser apontada', $campos + ['origem' => 'regra']);
                } elseif ($mudou || $g->tipo !== $a['tipo'] || $g->motivo !== $campos['motivo'] || (int) $g->prioridade !== $a['prioridade']) {
                    DB::table('cadastro_pendencias')->where('id', $g->id)->update($campos
                        + ($mudou ? ['origem' => 'regra'] : []) + ['updated_at' => now()]);
                }
            }
            foreach (array_chunk($novas, 500) as $parte) {
                DB::table('cadastro_pendencias')->insertOrIgnore($parte);
            }

            // O que deixou de ser apontado: fecha, e diz por quê.
            foreach ($guardadas as $insc => $g) {
                $insc = (string) $insc;
                if (isset($achados[$insc]) || ! in_array($g->situacao, ['aberta', 'enviada'], true)) {
                    continue;
                }
                $mudou = $g->assinatura !== $assinatura($insc, $g->tipo) || self::loteCorrigido($g, $imoveis[$insc] ?? null);
                if ($g->origem === 'curador' && ! $mudou) {
                    continue;
                }
                $this->mudar($g, 'corrigida', $mudou ? 'O cadastro foi alterado'
                    : (in_array($g->tipo, ErrosDoCadastro::DO_MAPA, true) ? 'Resolvida no mapa' : 'Deixou de ser apontada'));
            }
        }, 3);   // duas conferências ao mesmo tempo podem se travar: o banco desfaz uma, e ela tenta de novo
    }

    /**
     * O campo "lote" do cadastro não batia com a inscrição quando o caso foi
     * apontado, e agora bate. Fica fora da assinatura de propósito: entrar nela
     * mudaria a de todos os casos já guardados. Trocado por outro número errado,
     * o caso continua aberto.
     */
    private static function loteCorrigido(object $g, ?array $x): bool
    {
        if ($g->origem !== 'curador' || ! $x) {
            return false;
        }
        $certo = ltrim(substr((string) $g->inscricao, 8, 4), '0');
        $antes = json_decode($g->dados ?? '[]', true)['lote'] ?? null;

        return $antes !== null && ltrim((string) $antes, '0') !== $certo && ltrim((string) $x['lote'], '0') === $certo;
    }

    /** As conferências guardadas, por prefixo de inscrição: áreas que divergem e inscrições sem lote. */
    private function conferencias(): array
    {
        $r = [];
        foreach (DB::table('conferencias_bairro')->get(['codigo_bairro', 'resultado', 'conferido_em']) as $linha) {
            $res = ConferenciaBairroController::resultadoGuardado($linha);
            if (! $res) {
                continue;
            }
            $p = self::prefixo((string) $linha->codigo_bairro);
            $r[$p] ??= ['areas' => [], 'sem_lote' => [], 'proporcao' => null];
            $r[$p]['proporcao'] ??= $res['area_comum']['proporcao'] ?? null;
            foreach ($res['area_diferente'] ?? [] as $l) {
                $insc = InscricaoImobiliaria::normalizar($l['inscricao'] ?? null);
                if ($insc && empty($l['fracao']) && empty($l['soma_fracoes'])) {
                    $r[$p]['areas'][$insc] = ['desenho' => $l['area_desenho'] ?? null, 'cadastro' => (float) $l['area_cadastro']];
                }
            }
            foreach ($res['sem_lote'] ?? [] as $l) {
                if ($insc = InscricaoImobiliaria::normalizar($l['inscricao'] ?? null)) {
                    $r[$p]['sem_lote'][$insc] = true;
                }
            }
        }

        return $r;
    }

    private function dados(string $insc, ?array $x, ?array $conf): array
    {
        $n = fn ($v) => $v === null ? null : round((float) $v, 2);

        return [
            'mapa' => $n($conf['areas'][$insc]['desenho'] ?? null), 'area' => $n($x['area'] ?? null),
            'testada' => $n($x['testada'] ?? null), 'fundo' => $n($x['fundo'] ?? null),
            'direito' => $n($x['direito'] ?? null), 'esquerdo' => $n($x['esquerdo'] ?? null),
            'medidas' => $x ? (ErrosDoCadastro::pelasMedidas($x) ?: null) : null,
            'logradouro' => $x['logradouro'] ?? null, 'numero' => $x['numero'] ?? null,
            'lote' => $x['lote'] ?? null,
        ];
    }

    private function mudar(object $g, string $para, ?string $motivo, array $mais = []): void
    {
        $h = json_decode($g->historico ?? '[]', true) ?: [];
        $h[] = ['de' => $g->situacao, 'para' => $para, 'motivo' => $motivo,
            'por' => auth()->user()?->name ?? 'sistema', 'em' => now()->format('d/m/Y H:i')];
        DB::table('cadastro_pendencias')->where('id', $g->id)->update([
            'situacao' => $para, 'situacao_motivo' => $motivo, 'user_id' => auth()->id(), 'situacao_em' => now(),
            'historico' => json_encode($h, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ] + $mais);
    }

    // ── o que a tela e a planilha leem ──────────────────────────

    /**
     * As pendências do filtro. `cartao`: 1, 2 ou 3 (prioridade, das abertas),
     * 'enviada', 'certa', 'corrigida' ou nulo (todas as abertas).
     *
     * @param  array{origem?:?string, tipo?:?string, de?:?string, ate?:?string}  $mais  o botão de filtros
     */
    public function consulta(?string $codigo, ?string $cartao = null, ?string $busca = null, array $mais = []): Builder
    {
        $q = $this->filtrada($codigo, $busca, $mais);
        in_array($cartao, ['enviada', 'certa', 'corrigida'], true)
            ? $q->where('situacao', $cartao)
            : $q->where('situacao', 'aberta')->when($cartao, fn ($q) => $q->where('prioridade', (int) $cartao));

        return $q->orderBy('prioridade')->orderBy('inscricao');
    }

    /** Tudo do filtro menos o cartão. As datas são os dias de Mato Grosso; o banco guarda em UTC. */
    private function filtrada(?string $codigo, ?string $busca, array $mais): Builder
    {
        $dia = fn (string $d, int $soma) => \Illuminate\Support\Carbon::parse($d, 'America/Cuiaba')->startOfDay()->addDays($soma)->utc();
        $q = DB::table('cadastro_pendencias')
            ->when($codigo !== null, fn ($q) => $q->where('inscricao', 'like', self::prefixo((string) $codigo) . '%'))
            ->when($mais['origem'] ?? null, fn ($q, $o) => $q->where('origem', $o))
            ->when($mais['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->when($mais['de'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $dia($d, 0)))
            ->when($mais['ate'] ?? null, fn ($q, $d) => $q->where('created_at', '<', $dia($d, 1)));
        foreach (preg_split('/\s+/', trim((string) $busca), -1, PREG_SPLIT_NO_EMPTY) as $t) {
            $t = addcslashes($t, '%_\\');
            $dig = preg_replace('/\D/', '', $t);
            $q->where(fn ($s) => $s->where('motivo', 'like', "%{$t}%")->orWhere('nome_bairro', 'like', "%{$t}%")
                ->orWhere('dados->logradouro', 'like', "%{$t}%")
                ->when($dig !== '' && preg_match('/^[\d.\-]+$/', $t), fn ($s) => $s->orWhere('inscricao', 'like', "%{$dig}%")));
        }

        return $q;
    }

    /**
     * Quantos casos cada escolha do filtro traria, com o resto do filtro valendo.
     *
     * @return array{total:int, origem:array<string,int>, tipo:array<string,int>}
     */
    public function opcoes(?string $codigo, ?string $cartao, ?string $busca, array $mais): array
    {
        $conta = fn (string $campo) => $this->consulta($codigo, $cartao, $busca, [$campo => null] + $mais)->reorder()
            ->selectRaw("{$campo} k, COUNT(*) n")->groupBy($campo)->pluck('n', 'k')->map(fn ($n) => (int) $n)->all();

        return ['total' => $this->consulta($codigo, $cartao, $busca, $mais)->count(),
            'origem' => $conta('origem'), 'tipo' => $conta('tipo')];
    }

    /** @return array{1:int,2:int,3:int,enviada:int,certa:int,corrigida:int} */
    public function contagens(?string $codigo, ?string $busca = null, array $mais = []): array
    {
        $r = ['1' => 0, '2' => 0, '3' => 0, 'enviada' => 0, 'certa' => 0, 'corrigida' => 0];
        foreach ($this->filtrada($codigo, $busca, $mais)
            ->selectRaw("IF(situacao = 'aberta', prioridade, situacao) k, COUNT(*) n")->groupBy('k')->pluck('n', 'k') as $k => $n) {
            $r[(string) $k] = (int) $n;
        }

        return $r;
    }

    /**
     * Muda o andamento das pendências. Devolve quantas mudaram.
     *
     * @param  list<int>  $ids
     */
    public function marcar(array $ids, string $situacao, ?string $motivo): int
    {
        return DB::transaction(function () use ($ids, $situacao, $motivo) {
            $n = 0;
            $ultima = null;
            foreach (array_chunk($ids, 1000) as $parte) {
                foreach (DB::table('cadastro_pendencias')->whereIn('id', $parte)->where('situacao', '<>', $situacao)
                    ->where('situacao', '<>', 'corrigida')->lockForUpdate()->get() as $g) {
                    $this->mudar($g, $situacao, $motivo);
                    $n++;
                    $ultima = $g;
                }
            }
            if ($n) {
                $rotulo = ['aberta' => 'a conferir', 'enviada' => 'enviada ao tributário', 'certa' => 'está certo assim'][$situacao];
                $this->auditar($n === 1 ? (int) $ultima->id : null, ($n === 1
                    ? 'Erro do cadastro ' . InscricaoImobiliaria::formatar($ultima->inscricao) : "{$n} erros do cadastro") . ": {$rotulo}",
                    ['situacao' => $situacao, 'motivo' => $motivo]);
            }

            return $n;
        });
    }

    /** A pendência do mapa que é erro do cadastro: sai da fila do desenho e entra aqui. */
    public function apontar(string $inscricao, string $motivo): void
    {
        $insc = InscricaoImobiliaria::normalizar($inscricao)
            ?? throw new RuntimeException('Sem inscrição não há o que o tributário corrigir.');
        $c = DB::table('cadastro_externo_imoveis')->where('insc_digitos', $insc)->whereNull('ausente_desde_carga_id')->first();
        $x = $c ? ['isencao' => $c->isencao, 'area' => $c->area_terreno_m2, 'testada' => $c->testada_m, 'fundo' => $c->medida_fundo,
            'direito' => $c->medida_lado_direito, 'esquerdo' => $c->medida_lado_esquerdo, 'logradouro' => $c->logradouro,
            'numero' => $c->numero_predial, 'lote' => $c->lote] : null;
        $conf = $this->conferencias()[substr($insc, 0, 5)] ?? null;

        DB::transaction(function () use ($insc, $motivo, $c, $x, $conf) {
            $campos = [
                'origem' => 'curador', 'assinatura' => ErrosDoCadastro::assinatura($x),
                'dados' => json_encode($this->dados($insc, $x, $conf), JSON_UNESCAPED_UNICODE),
            ];
            $g = DB::table('cadastro_pendencias')->where('inscricao', $insc)->lockForUpdate()->first();
            if (! $g) {
                $id = DB::table('cadastro_pendencias')->insertGetId($campos + [
                    'inscricao' => $insc, 'nome_bairro' => $c->nome_bairro ?? null, 'tipo' => 'curador', 'prioridade' => 1,
                    'motivo' => mb_substr($motivo, 0, 400), 'conferir' => 'O mapa foi conferido: corrigir no cadastro',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $id = $g->id;
                // Passa a ser "do curador" também no tipo: a assinatura é da própria linha.
                $campos += ['tipo' => 'curador', 'prioridade' => 1, 'motivo' => mb_substr($motivo, 0, 400),
                    'conferir' => 'O mapa foi conferido: corrigir no cadastro'];
                $g->situacao === 'enviada'
                    ? DB::table('cadastro_pendencias')->where('id', $id)->update($campos + ['updated_at' => now()])
                    : $this->mudar($g, 'aberta', 'Apontada na conferência', $campos);
            }
            $this->auditar((int) $id, 'Conferência: ' . InscricaoImobiliaria::formatar($insc) . ' é erro do cadastro', ['motivo' => $motivo]);
        });
    }

    /** Desfaz o apontamento: a pendência volta para a fila do mapa, e a regra decide se ela continua aqui. */
    public function devolver(string $inscricao): void
    {
        $insc = InscricaoImobiliaria::normalizar($inscricao);
        $g = DB::table('cadastro_pendencias')->where('inscricao', $insc)->where('origem', 'curador')->first()
            ?? throw new RuntimeException('Esta inscrição não está apontada como erro do cadastro.');
        DB::table('cadastro_pendencias')->where('id', $g->id)->update(['origem' => 'regra', 'updated_at' => now()]);
        $this->auditar((int) $g->id, 'Conferência: ' . InscricaoImobiliaria::formatar($insc) . ' voltou para a fila do mapa', []);
        $this->atualizar(substr((string) $insc, 2, 3));
    }

    /** @return list<string> inscrições (15 dígitos) fora da fila do mapa, do bairro ou de todos */
    public function apontadas(?string $codigo = null): array
    {
        return DB::table('cadastro_pendencias')->where('origem', 'curador')->whereIn('situacao', ['aberta', 'enviada'])
            ->when($codigo !== null, fn ($q) => $q->where('inscricao', 'like', self::prefixo((string) $codigo) . '%'))
            ->pluck('inscricao')->map(fn ($i) => (string) $i)->all();
    }

    /** @return array<string,string> inscrição (15 dígitos) => a observação do apontamento, do que está com o tributário */
    public function motivos(?string $codigo): array
    {
        return (string) $codigo === '' ? [] : DB::table('cadastro_pendencias')->where('origem', 'curador')
            ->whereIn('situacao', ['aberta', 'enviada'])->where('inscricao', 'like', self::prefixo((string) $codigo) . '%')
            ->pluck('motivo', 'inscricao')->map(fn ($m) => (string) $m)->all();
    }

    public static function prefixo(string $codigo): string
    {
        return '01' . str_pad(ltrim($codigo, '0'), 3, '0', STR_PAD_LEFT);
    }

    private function auditar(?int $id, string $descricao, array $novos): void
    {
        $u = auth()->user();
        DB::table('auditoria')->insert([
            'user_id' => $u?->id, 'usuario_nome' => $u?->name ?? 'sistema', 'matricula' => $u?->matricula,
            'acao' => 'conferiu cadastro', 'tabela' => 'cadastro_pendencias', 'registro_id' => $id,
            'descricao' => mb_substr($descricao, 0, 200),
            'dados_novos' => $novos ? json_encode($novos, JSON_UNESCAPED_UNICODE) : null,
            'ip' => Request::ip(), 'dispositivo' => substr((string) Request::userAgent(), 0, 255), 'created_at' => now(),
        ]);
    }
}
