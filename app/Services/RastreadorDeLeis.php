<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * O RASTREADOR DE LEIS (24/12/2026).
 *
 * Lê a consulta pública da Câmara (SAPL) e separa as leis e os projetos cuja
 * ementa fala de zoneamento, mexe numa lei da aba Legislação ou trata de
 * assunto de Obras ou Posturas (LeisAcompanhadas). Só AVISA, no sino: nem zona
 * nem artigo mudam sozinhos, porque a ementa não traz o texto novo.
 *
 * Pergunta pelo que foi EDITADO desde a última vez, não pelo que tem data nova:
 * assim aparece também a lei antiga que a Câmara corrigiu. Quando muda o que
 * está cadastrado em Legislação, relê a Câmara inteira: o que já mexeu na lei
 * antes aparece na aba dela, e só o recente vai para o sino.
 *
 * A Câmara não tem os decretos do prefeito, e é neles que está a zona dos
 * loteamentos novos: esses vêm do diário oficial, pelo RastreadorDoDioprima.
 *
 * Roda uma vez por dia, depois da resposta, quando alguém usa o sistema
 * (PainelController::notificacoes), ou por `cadastro:rastrear-leis`.
 */
final class RastreadorDeLeis
{
    private const SITE = 'https://sapl.primaveradoleste.mt.leg.br';

    /** Até quando vai o texto da Lei 497/1998 que está no sistema. */
    public const TEXTO_ATE = '2026-10-26';

    /** Quanto tempo o aviso fica no sino. */
    private const DIAS_DE_AVISO = 90;

    private const ULTIMA = 'rastreador-leis:ultima';

    /** As leis cadastradas na última consulta (LeisAcompanhadas::digital). */
    private const DIGITAL = 'rastreador-leis:legislacao';

    private const ULTIMA_DO_DIARIO = 'rastreador-leis:ultima-dioprima';

    /** Edições do Dioprima por vez quando roda atrás de uma tela; o resto fica para a hora seguinte. */
    private const EDICOES_POR_VEZ = 6;

    /** Tempo de leitura das páginas em imagem quando roda atrás de uma tela: umas 12 páginas por hora. */
    private const SEGUNDOS_POR_VEZ = 180;

    /** Tipos no SAPL: leis, lei orgânica e emendas a ela; projetos de lei e suas emendas. */
    private const FONTES = [
        'norma'   => ['caminho' => 'norma/normajuridica', 'tipos' => '1,2,4,8', 'data' => 'data'],
        'projeto' => ['caminho' => 'materia/materialegislativa', 'tipos' => '19,23,25,29,31,35,36,39', 'data' => 'data_apresentacao'],
    ];

    public function __construct(private RastreadorDoDioprima $diario, private LeisAcompanhadas $acompanhadas)
    {
    }

    /** O motivo do aviso de zoneamento, ou null quando a ementa não fala dele. */
    public static function motivo(string $ementa): ?string
    {
        $t = Str::lower(Str::ascii($ementa));

        return match (true) {
            (bool) preg_match('/zoneament|ocupacao do solo|uso do solo|(?<![\d.])497(?!\d)/', $t) => 'Trata de zoneamento ou da Lei 497/1998',
            (bool) preg_match('/plano diretor|loteamento|perimetro urbano|parcelamento do solo|(unificacao|remembramento) d[eao]s? (lote|quadra)|(?<![\d.])498(?!\d)/', $t)
                => 'Pode afetar o zoneamento',
            default => null,
        };
    }

    /** Cada fonte uma vez por dia; a que não responder tenta de novo em uma hora, sem segurar a outra. */
    public function seVencido(): void
    {
        foreach ([self::ULTIMA => fn () => $this->rastrear(),
            self::ULTIMA_DO_DIARIO => fn () => $this->rastrearDiario(self::EDICOES_POR_VEZ, self::SEGUNDOS_POR_VEZ)] as $chave => $rodar) {
            $ultima = Cache::get($chave);
            $leiMudou = $chave === self::ULTIMA && Cache::get(self::DIGITAL) !== $this->acompanhadas->digital();
            if (($ultima && ! $leiMudou && Carbon::parse($ultima)->gt(now()->subDay())) || ! Cache::add($chave . ':vez', 1, 3600)) {
                continue;
            }
            try {
                $rodar();
            } catch (\Throwable $e) {
                Log::warning('Rastreador de leis: ' . $e->getMessage());
            }
        }
    }

    /** Mudou o critério: consulta já, sem esperar a próxima hora. */
    public function consultarJa(): void
    {
        Cache::forget(self::ULTIMA . ':vez');
        $this->seVencido();
    }

    /** @return array{avisos:int,faltam:int} */
    public function rastrearDiario(int $maximo, int $segundos = 3600): array
    {
        @set_time_limit(600);
        $r = $this->diario->rastrear($maximo, $segundos);
        if ($r['faltam'] === 0) {
            Cache::forever(self::ULTIMA_DO_DIARIO, now()->toIso8601String());
        }

        return $r;
    }

    /** @return int quantas leis e projetos passaram a ter aviso */
    public function rastrear(): int
    {
        $ultima = Cache::get(self::ULTIMA);
        $digital = $this->acompanhadas->digital();
        $varredura = ! $ultima || Cache::get(self::DIGITAL) !== $digital;
        // Dois dias de folga: repetir não avisa de novo.
        $desde = $varredura ? null : Carbon::parse($ultima)->subDays(2)->toDateString();
        $inicio = now();

        $achadas = [];
        foreach (self::FONTES as $fonte => $f) {
            // Na varredura, todas as leis (as antigas não têm data de edição) e os projetos mexidos no último semestre.
            $de = $desde ?? ($fonte === 'norma' ? null : now()->subMonths(6)->toDateString());
            foreach ($this->ler($f, $de) as $x) {
                $ementa = (string) ($x['ementa'] ?? '');
                $motivo = self::motivo($ementa);
                if ($motivo || $this->acompanhadas->interesse($ementa)) {
                    $achadas[] = [$fonte, $x, $motivo, $x[$f['data']] ?? null];
                }
            }
        }

        $avisos = 0;
        DB::transaction(function () use ($achadas, $varredura, &$avisos) {
            foreach ($achadas as [$fonte, $x, $motivo, $data]) {
                $avisos += (int) $this->guardar($fonte, $x, $motivo, $data, $varredura);
            }
        });
        Cache::forever(self::ULTIMA, $inicio->toIso8601String());
        Cache::forever(self::DIGITAL, $digital);

        return $avisos;
    }

    /** @return list<array<string,mixed>> */
    private function ler(array $fonte, ?string $desde): array
    {
        $tudo = [];
        for ($pagina = 1; $pagina <= 20; $pagina++) {
            $r = Http::connectTimeout(6)->timeout(25)->acceptJson()->get(self::SITE . '/api/' . $fonte['caminho'] . '/', ($desde ? ['ultima_edicao__gte' => $desde] : []) + [
                'tipo__in' => $fonte['tipos'], 'o' => 'id', 'page_size' => 100, 'page' => $pagina,
            ]);
            $d = $r->json();
            if (! $r->successful() || ! is_array($d['results'] ?? null)) {
                throw new RuntimeException("a Câmara respondeu {$r->status()} em {$fonte['caminho']}.");
            }
            array_push($tudo, ...$d['results']);
            if (empty($d['pagination']['next_page'])) {
                return $tudo;
            }
        }
        // Parar no meio calado faria uma lei sumir.
        throw new RuntimeException("mais de 20 páginas em {$fonte['caminho']}.");
    }

    /** Grava o registro; true quando ele passa a ter aviso. */
    private function guardar(string $fonte, array $x, ?string $motivo, ?string $data, bool $varredura): bool
    {
        $ementa = trim(preg_replace('/\s+/u', ' ', $x['ementa']));
        $arquivo = (string) ($x['texto_integral'] ?? $x['texto_original'] ?? '');
        $chave = ['fonte' => $fonte, 'sapl_id' => (int) $x['id']];
        // O que muda quando a Câmara corrige a lei; a data de edição sozinha muda por qualquer clique.
        $assinatura = sha1($ementa . '|' . $data . '|' . basename($arquivo));
        $antes = DB::table('leis_rastreadas')->where($chave)->first();
        if ($antes && $antes->assinatura === $assinatura) {
            return false;
        }
        // Lei que não é novidade: a do zoneamento que já está no texto, ou a de antes do prazo do aviso.
        $antiga = $fonte === 'norma' && $data !== null
            && ($data < now()->subDays(self::DIAS_DE_AVISO)->toDateString() || ($motivo !== null && $data <= self::TEXTO_ATE));
        $situacao = match (true) {
            // Projeto encerrado: se virou lei, ela aparece como lei.
            $fonte === 'projeto' && ! ($x['em_tramitacao'] ?? false) => 'historico',
            (bool) $antes, $antiga && ! $varredura => 'corrigida',
            $antiga                                => 'historico',
            default                                => 'nova',
        };
        DB::table('leis_rastreadas')->updateOrInsert($chave, [
            'titulo' => Str::limit((string) ($x['__str__'] ?? ''), 190), 'data' => $data, 'ementa' => $ementa, 'motivo' => $motivo,
            'assinatura' => $assinatura, 'situacao' => $situacao, 'avisada_em' => $situacao === 'historico' ? null : now(),
            'created_at' => $antes->created_at ?? now(), 'updated_at' => now(),
        ]);

        return $situacao !== 'historico';
    }

    /** As que têm aviso valendo, da mais nova para a mais velha. */
    public function comAviso(): Collection
    {
        return DB::table('leis_rastreadas')->where('avisada_em', '>=', now()->subDays(self::DIAS_DE_AVISO))
            ->orderByDesc('data')->orderByDesc('id')->get();
    }

    /**
     * O que mexeu em cada lei cadastrada, da mais nova para a mais velha: a
     * aba Legislação mostra. Projeto, só o que ainda anda.
     *
     * @return array<int,list<array<string,mixed>>> id da legislação => atos
     */
    public function mudancasPorLei(): array
    {
        $porLei = [];
        foreach (DB::table('leis_rastreadas')->where(fn ($q) => $q->where('fonte', '!=', 'projeto')->orWhere('situacao', '!=', 'historico'))
            ->orderByDesc('data')->orderByDesc('id')->get() as $l) {
            foreach (collect($this->acompanhadas->citadas($l->ementa))->groupBy('id') as $id => $c) {
                $porLei[$id][] = ['titulo' => $l->titulo, 'data' => $l->data ? Carbon::parse($l->data)->format('d/m/Y') : null,
                    'ementa' => $l->ementa, 'url' => self::endereco($l), 'projeto' => $l->fonte === 'projeto', 'altera' => $c->contains('altera', true)];
            }
        }

        return $porLei;
    }

    /**
     * Por que este registro interessa a quem está olhando; null quando não interessa.
     * O zoneamento é do curador, em Obras; o resto, de quem trabalha no módulo.
     */
    private function motivoPara(object $l, string $modulo, bool $curador): ?string
    {
        $motivos = array_filter([
            $modulo === 'obras' && $curador ? $l->motivo : null,
            $this->acompanhadas->interesse($l->ementa)[$modulo] ?? null,
        ]);

        return $motivos ? implode('. ', $motivos) : null;
    }

    /**
     * Os avisos do sino.
     *
     * @param  bool  $curador  recebe o que é só de zoneamento
     * @param  bool  $cuida    recebe também as falhas do rastreador
     * @return list<array<string,mixed>> `falha`: não é lei, é o rastreador pedindo ajuda (fica fora do aviso de abertura)
     */
    public function avisos(string $modulo = 'obras', bool $curador = true, bool $cuida = true): array
    {
        $avisos = $this->comAviso()->each(fn ($l) => $l->porque = $this->motivoPara($l, $modulo, $curador))
            ->filter(fn ($l) => $l->porque !== null)->values()->map(fn ($l) => [
            'leitura_id' => "lei-{$l->fonte}-{$l->sapl_id}-" . substr($l->assinatura, 0, 8),
            'tipo'   => 'lei',
            'titulo' => match (true) {
                $l->fonte === 'decreto'      => $l->situacao === 'corrigida' ? 'Decreto publicado de novo, com mudança: ' : 'Decreto novo: ',
                $l->situacao === 'corrigida' => 'Registro corrigido na Câmara: ',
                $l->fonte === 'projeto'      => 'Projeto na Câmara: ',
                default                      => 'Lei nova: ',
            } . $l->titulo,
            'texto'  => $l->porque . '. ' . Str::limit($l->ementa, 260),
            'quando' => $l->data ? Carbon::parse($l->data)->format('d/m/Y') : '',
            'url'    => self::endereco($l),
            'onde'   => $l->fonte === 'decreto' ? 'Abrir a edição do Dioprima' : 'Abrir no site da Câmara',
        ])->all();

        if (! $cuida) {
            return $avisos;
        }

        // Edição que não deu para ler pode esconder um decreto: alguém precisa abrir.
        foreach ($this->edicoesIlegiveis() as $e) {
            $avisos[] = ['leitura_id' => 'dioprima-' . $e->codigo, 'tipo' => 'lei', 'falha' => true, 'titulo' => 'Dioprima não lido: ' . $e->titulo,
                'texto' => "O rastreador não conseguiu ler esta edição: {$e->erro}. Confira se ela traz decreto de zoneamento, de loteamento ou das leis cadastradas.",
                'quando' => Carbon::parse($e->lida_em)->format('d/m/Y'), 'url' => $e->url, 'onde' => 'Abrir a edição do Dioprima'];
        }

        // Silêncio por falha não pode parecer "nada mudou".
        $ultima = Cache::get(self::ULTIMA);
        if ($ultima && Carbon::parse($ultima)->lt(now()->subDays(7))) {
            $dia = Carbon::parse($ultima);
            array_unshift($avisos, ['leitura_id' => 'lei-parado-' . $dia->format('Ymd'), 'tipo' => 'lei', 'falha' => true, 'onde' => 'Abrir no site da Câmara',
                'titulo' => 'O rastreador de leis está parado', 'quando' => $dia->diffForHumans(), 'url' => self::SITE . '/norma/pesquisar',
                'texto' => 'A última consulta à Câmara que deu certo foi em ' . $dia->format('d/m/Y') . '. Leis publicadas depois disso podem não ter aviso.']);
        }
        if ($dia = $this->diarioParadoDesde()) {
            array_unshift($avisos, ['leitura_id' => 'dioprima-parado-' . $dia->format('Ymd'), 'tipo' => 'lei', 'falha' => true, 'onde' => 'Abrir o Dioprima',
                'titulo' => 'O rastreador do Dioprima está parado', 'quando' => $dia->diffForHumans(), 'url' => RastreadorDoDioprima::PAGINA,
                'texto' => 'As edições estão sem leitura completa desde ' . $dia->format('d/m/Y') . '. Decretos publicados depois disso podem não ter aviso.']);
        }

        return $avisos;
    }

    public function edicoesIlegiveis(): Collection
    {
        return DB::table('dioprima_edicoes')->whereNotNull('erro')->where('lida_em', '>=', now()->subDays(self::DIAS_DE_AVISO))
            ->orderByDesc('codigo')->get();
    }

    /**
     * Sete dias sem uma leitura completa. A primeira espera conta de quando ela
     * começou, para avisar também se nunca funcionar (falta um programa no servidor).
     */
    private function diarioParadoDesde(): ?Carbon
    {
        $desde = Cache::get(self::ULTIMA_DO_DIARIO) ?? Cache::rememberForever(self::ULTIMA_DO_DIARIO . ':espera', fn () => now()->toIso8601String());
        $dia = Carbon::parse($desde);

        return $dia->lt(now()->subDays(7)) ? $dia : null;
    }

    public static function endereco(object $l): string
    {
        return $l->url ?? self::SITE . ($l->fonte === 'norma' ? '/norma/' : '/materia/') . (int) $l->sapl_id;
    }
}
