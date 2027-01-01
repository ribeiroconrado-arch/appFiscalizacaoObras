<?php

namespace App\Services;

use App\Support\InscricaoImobiliaria;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A AUDITORIA, para a aba de Parâmetros: quem fez o quê, e quando.
 *
 * Lê a tabela `auditoria`, que os modelos (RegistraAuditoria) e os acessos
 * (RegistroDeAcesso) escrevem. Só leitura: daqui nada se altera nem se apaga.
 *
 * "POR PROGRAMA": comando rodado no servidor com o usuário de alguém entra com
 * o aparelho "Symfony" e o endereço da própria máquina. Aparece separado da
 * pessoa, para não parecer que ela fez tudo à mão.
 */
class Auditoria
{
    private const FUSO = 'America/Cuiaba';
    private const PROGRAMA = "(COALESCE(dispositivo, '') = 'Symfony' AND COALESCE(ip, '') = '127.0.0.1')";
    private const LOTES = ['lotes', 'lotes_em_revisao'];
    /** Registros lidos por vez, e ações mostradas por página. */
    private const LER = 3000;
    private const NA_TELA = 60;
    /** Intervalo, em segundos, que separa uma ação da seguinte. */
    private const PAUSA = 600;

    /** tabela => [nome no filtro, um, vários] */
    public const ONDE = [
        'acesso' => ['Entrada no sistema', 'acesso', 'acessos'], 'arquivo' => ['Downloads', 'arquivo', 'arquivos'],
        'lotes' => ['Lotes no mapa', 'lote', 'lotes'], 'lotes_em_revisao' => ['Lotes em importação', 'lote em importação', 'lotes em importação'],
        'importacoes_lotes' => ['Importações', 'importação', 'importações'], 'cadastro_pendencias' => ['Erros do cadastro', 'caso de Erros do cadastro', 'casos de Erros do cadastro'],
        'edificacoes' => ['Edificações', 'edificação', 'edificações'], 'ruas_manuais' => ['Nomes de rua no mapa', 'nome de rua', 'nomes de rua'],
        'cadastro_bairros' => ['Bairros', 'bairro', 'bairros'], 'bairro_atos' => ['Atos dos bairros', 'ato de bairro', 'atos de bairro'],
        'bairro_ato_quadras' => ['Quadras dos atos', 'quadra de ato', 'quadras de atos'], 'perimetros_urbanos' => ['Perímetro urbano', 'perímetro urbano', 'perímetros urbanos'],
        'artigos' => ['Artigos de lei', 'artigo', 'artigos'], 'legislacoes' => ['Legislação', 'lei', 'leis'],
        'documentos' => ['Documentos', 'documento', 'documentos'], 'documento_anexos' => ['Anexos', 'anexo', 'anexos'],
        'vistorias' => ['Vistorias', 'vistoria', 'vistorias'], 'evidencias' => ['Fotos de vistoria', 'foto', 'fotos'],
        'denuncias' => ['Denúncias', 'denúncia', 'denúncias'], 'protocolos' => ['Protocolos', 'protocolo', 'protocolos'],
        'ordens_servico' => ['Ordens de serviço', 'ordem de serviço', 'ordens de serviço'], 'users' => ['Usuários', 'usuário', 'usuários'],
        'usuarios' => ['Usuários (importação)', 'usuário', 'usuários'], 'contribuintes' => ['Contribuintes', 'contribuinte', 'contribuintes'],
        'decibelimetros' => ['Decibelímetros', 'decibelímetro', 'decibelímetros'], 'logradouros' => ['Ruas', 'rua', 'ruas'],
        'logradouro_bairros' => ['Ruas e bairros', 'ligação de rua', 'ligações de rua'], 'upfs' => ['UPF', 'valor da UPF', 'valores da UPF'],
        'bairros_endereco' => ['Bairros do endereço', 'bairro', 'bairros'],
    ];

    /** Campos que aparecem com o valor; de qualquer outro a tela diz só o nome (pode ser CPF, telefone). */
    private const CAMPOS = [
        'quadra' => 'Quadra', 'numero_lote' => 'Número do lote', 'area_gis_m2' => 'Área no mapa', 'area_terreno_m2' => 'Área do terreno',
        'testada_m' => 'Testada', 'situacao' => 'Situação', 'status' => 'Situação', 'nome' => 'Nome', 'bairro' => 'Bairro', 'abreviacao' => 'Abreviação',
        'apelido' => 'Apelido', 'fonte' => 'Origem', 'partes' => 'Partes', 'numeros' => 'Números', 'etapa' => 'Etapa', 'ativo' => 'Ativo',
        'perfil' => 'Perfil', 'tipo_usuario' => 'Tipo de usuário', 'prazo_ate' => 'Prazo', 'defesa_ate' => 'Prazo da defesa', 'prazo_dias' => 'Prazo em dias',
        've_auditoria' => 'Acesso à Auditoria', 'inscricao_imobiliaria' => 'Inscrição', 'filtro' => 'Filtro',
    ];

    private const RUIDO = ['id', 'updated_at', 'created_at', 'deleted_at', 'chave', 'chave_identidade'];

    /**
     * @param  array<string,?string>  $f  quem, onde, acao, inscricao, de, ate_dia, busca
     * @param  string|null  $menos  o campo a ignorar (para contar as opções dele)
     */
    public function consulta(array $f, ?string $menos = null): Builder
    {
        $v = fn (string $k) => $k === $menos || ($f[$k] ?? '') === '' ? null : (string) $f[$k];
        $q = DB::table('auditoria');
        if ($quem = $v('quem')) {
            [$tipo, $id] = explode(':', $quem) + [1 => null];
            match ($tipo) {
                'u' => $q->where('user_id', (int) $id)->whereRaw('NOT ' . self::PROGRAMA),
                'p' => $q->where('user_id', (int) $id)->whereRaw(self::PROGRAMA),
                'excluido' => $q->whereNull('user_id')->whereNotNull('matricula'),
                'fora' => $q->whereNull('user_id')->whereNull('matricula')->where('tabela', 'acesso'),
                default => $q->whereNull('user_id')->whereNull('matricula')->where('tabela', '<>', 'acesso'),
            };
        }
        $dia = fn (string $d, int $soma) => Carbon::parse($d, self::FUSO)->startOfDay()->addDays($soma)->utc();
        $q->when($v('onde'), fn ($q, $x) => $q->where('tabela', $x))
            ->when($v('acao'), fn ($q, $x) => $q->where('acao', $x))
            ->when($v('de'), fn ($q, $x) => $q->where('created_at', '>=', $dia($x, 0)))
            ->when($v('ate_dia'), fn ($q, $x) => $q->where('created_at', '<', $dia($x, 1)));
        if ($i = $v('inscricao')) {
            $this->daInscricao($q, $i);
        }
        if ($b = trim((string) $v('busca'))) {
            if (preg_match('/^[\d.\s-]{5,}$/', $b)) {
                $this->daInscricao($q, $b);
            } else {
                foreach (preg_split('/\s+/', $b) as $t) {
                    $t = '%' . addcslashes($t, '\\%_') . '%';
                    $q->where(fn ($q) => $q->where('descricao', 'like', $t)->orWhere('usuario_nome', 'like', $t)->orWhere('matricula', 'like', $t));
                }
            }
        }

        return $q;
    }

    /** A inscrição, inteira ou só o começo: no lote ligado ao registro, no texto e no lote já apagado. */
    private function daInscricao(Builder $q, string $inscricao): void
    {
        $d = substr((string) preg_replace('/\D/', '', $inscricao), 0, 15);
        if ($d === '') {
            $q->whereRaw('0 = 1');

            return;
        }
        $p = [];
        foreach ([[0, 2], [2, 3], [5, 3], [8, 4], [12, 3]] as [$i, $n]) {
            if (strlen($d) > $i) {
                $p[] = substr($d, $i, $n);
            }
        }
        $fmt = implode('.', $p);
        $q->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereIn('tabela', self::LOTES)->whereIn('registro_id', fn ($s) => $s->select('id')->from('lotes')
                ->where('inscricao_montada', 'like', $d . '%')->orWhere('inscricao_montada', 'like', $fmt . '%')
                ->orWhere('inscricao_imobiliaria', 'like', $d . '%')->orWhere('inscricao_imobiliaria', 'like', $fmt . '%')))
            ->orWhere(fn ($q) => $q->where('tabela', 'cadastro_pendencias')->where('descricao', 'like', '%' . $fmt . '%'))
            ->orWhere(fn ($q) => $q->where('acao', 'excluiu')->whereIn('tabela', self::LOTES)
                ->where(fn ($q) => $q->where('dados_anteriores', 'like', '%"' . $d . '%')->orWhere('dados_anteriores', 'like', '%"' . $fmt . '%'))));
    }

    /** As escolhas de cada campo, com a quantidade e o resto do filtro valendo. */
    public function opcoes(array $f): array
    {
        $conta = fn (string $menos, string $campo) => $this->consulta($f, $menos)->selectRaw("{$campo} k, COUNT(*) n")->groupBy('k')->orderByDesc('n')->get();
        $chave = "CASE WHEN user_id IS NULL THEN IF(matricula IS NOT NULL, 'excluido', IF(tabela = 'acesso', 'fora', 'sistema')) WHEN " . self::PROGRAMA . " THEN CONCAT('p:', user_id) ELSE CONCAT('u:', user_id) END";
        $pessoas = $conta('quem', $chave);
        $nomes = DB::table('users')->whereIn('id', $pessoas->pluck('k')->map(fn ($k) => (int) substr((string) $k, 2)))->pluck('name', 'id');

        return [
            'total' => $this->consulta($f)->count(),
            'quem' => $pessoas->map(fn ($p) => ['v' => $p->k, 'n' => (int) $p->n, 'rotulo' => match ($p->k) {
                'fora' => 'Não identificado', 'sistema' => 'Sistema', 'excluido' => 'Usuários excluídos',
                default => ($nomes[(int) substr($p->k, 2)] ?? 'Usuário ' . substr($p->k, 2)) . ($p->k[0] === 'p' ? ', por programa' : ''),
            }])->all(),
            'onde' => $conta('onde', 'tabela')->map(fn ($p) => ['v' => $p->k, 'n' => (int) $p->n, 'rotulo' => self::ONDE[$p->k][0] ?? $p->k])->all(),
            'acao' => $conta('acao', 'acao')->map(fn ($p) => ['v' => $p->k, 'n' => (int) $p->n, 'rotulo' => self::acao($p->k)])->all(),
        ];
    }

    /**
     * As ações, da mais nova para a mais antiga. Com $juntar, o que a mesma
     * pessoa fez de uma vez (mesma ação, mesmo lugar, mesmo dia, sem pausa de
     * dez minutos) é uma linha.
     *
     * @return array{linhas:list<array>, antes:?int} antes: de onde continua, ou nulo no fim
     */
    public function acoes(array $f, ?int $antes, bool $juntar): array
    {
        $regs = $this->consulta($f)->when($antes, fn ($q, $i) => $q->where('id', '<', $i))->orderByDesc('id')->limit(self::LER)
            ->get(['id', 'user_id', 'usuario_nome', 'matricula', 'acao', 'tabela', 'registro_id', 'importacao_id', 'descricao', 'created_at', DB::raw(self::PROGRAMA . ' programa')]);
        $grupos = [];
        $u = null;
        foreach ($regs as $r) {
            $r->quando = Carbon::parse($r->created_at, 'UTC')->setTimezone(self::FUSO);
            if ($juntar && $u && $r->tabela !== 'acesso' && $this->chave($r) === $this->chave($u)
                && $u->quando->getTimestamp() - $r->quando->getTimestamp() < self::PAUSA && $u->quando->isSameDay($r->quando)) {
                $grupos[count($grupos) - 1][] = $r;
            } else {
                if (count($grupos) === self::NA_TELA) {
                    break;
                }
                $grupos[] = [$r];
            }
            $u = $r;
        }
        $lidoTudo = $regs->count() < self::LER;
        // O último pode continuar além do que foi lido: fica para a página seguinte, inteiro.
        if (! $lidoTudo && count($grupos) > 1 && end($grupos)[count(end($grupos)) - 1]->id === $regs->last()->id) {
            array_pop($grupos);
        }
        $ultimo = $grupos ? end($grupos)[count(end($grupos)) - 1]->id : null;
        $inscricoes = $this->inscricoes(collect($grupos)->filter(fn ($g) => count($g) === 1)->map(fn ($g) => $g[0]));

        return ['linhas' => array_map(fn ($g) => $this->linha($g, $inscricoes), $grupos),
            'antes' => $ultimo !== null && (! $lidoTudo || $ultimo !== $regs->last()->id) ? $ultimo : null];
    }

    private function chave(object $r): string
    {
        return implode('|', [$r->user_id ?? 'x' . $r->usuario_nome, $r->programa, $r->acao, $r->tabela, $r->importacao_id]);
    }

    /** @param list<object> $g do mais novo ao mais antigo */
    private function linha(array $g, array $inscricoes): array
    {
        $r = $g[0];
        $fim = $g[count($g) - 1];
        $n = count($g);
        $onde = self::ONDE[$r->tabela] ?? [$r->tabela, 'registro', 'registros'];
        $acao = self::acao($r->acao);
        if (in_array($r->tabela, ['acesso', 'arquivo'], true) && $n === 1) {
            [$titulo, $sub] = $r->tabela === 'acesso' ? [(string) $r->descricao, ''] : [$acao . ': ' . $r->descricao, ''];
        } elseif ($n === 1) {
            $titulo = $acao . ': ' . $this->alvo($r);
            $sub = implode(' · ', array_filter([$onde[0], $inscricoes[$r->registro_id] ?? null, $r->importacao_id ? 'Importação nº ' . $r->importacao_id : null]));
        } else {
            $bairros = in_array($r->tabela, self::LOTES, true)
                ? collect($g)->map(fn ($x) => explode('|', (string) $x->descricao)[0])->filter()->unique()->values() : collect();
            $titulo = $acao . ' ' . number_format($n, 0, ',', '.') . ' ' . $onde[2];
            $sub = implode(' · ', array_filter([
                $bairros->take(2)->implode(', ') . ($bairros->count() > 2 ? ' e mais ' . ($bairros->count() - 2) : ''),
                $r->importacao_id ? 'Importação nº ' . $r->importacao_id : null,
                $fim->quando->format('H:i') !== $r->quando->format('H:i') ? 'das ' . $fim->quando->format('H:i') . ' às ' . $r->quando->format('H:i') : null,
            ]));
        }

        return ['de' => (int) $fim->id, 'ate' => (int) $r->id, 'n' => $n, 'dia' => $r->quando->format('Y-m-d'), 'hora' => $r->quando->format('H:i'),
            'quem' => $this->quem($r), 'titulo' => $titulo, 'sub' => $sub];
    }

    /** Os registros de uma ação da lista, com o que mudou. */
    public function detalhe(array $f, int $de, int $ate): array
    {
        $r = $this->consulta($f)->where('id', $ate)->select('*')->selectRaw(self::PROGRAMA . ' programa')->first();
        if (! $r) {
            return ['linhas' => [], 'total' => 0];
        }
        $q = $this->consulta($f)->whereBetween('id', [$de, $ate])->where('acao', $r->acao)->where('tabela', $r->tabela)
            ->whereRaw('user_id <=> ?', [$r->user_id])->whereRaw('importacao_id <=> ?', [$r->importacao_id])
            ->whereRaw(self::PROGRAMA . ' = ?', [(int) $r->programa])
            ->when($r->user_id === null, fn ($q) => $q->whereRaw('usuario_nome <=> ?', [$r->usuario_nome]));
        $total = (clone $q)->count();
        $regs = $q->orderByDesc('id')->limit(100)->get();
        $insc = $this->inscricoes($regs);

        return ['total' => $total, 'aparelho' => $r->programa ? 'Programa no servidor' : self::aparelho((string) $r->dispositivo),
            'ip' => $r->programa ? null : $r->ip,
            'linhas' => $regs->map(fn ($x) => ['inscricao' => $this->inscricaoDe($x, $insc), 'alvo' => $this->alvo($x), 'mudou' => $this->mudou($x)])->all()];
    }

    /** @return list<list<string|int|null>> as linhas da planilha */
    public function planilha(array $f, int $teto): array
    {
        $saida = [];
        $antes = null;
        while (count($saida) < $teto) {
            $regs = $this->consulta($f)->when($antes, fn ($q, $i) => $q->where('id', '<', $i))->orderByDesc('id')
                ->limit(min(1000, $teto - count($saida)))->select('*')->selectRaw(self::PROGRAMA . ' programa')->get();
            if ($regs->isEmpty()) {
                break;
            }
            $antes = $regs->last()->id;
            $insc = $this->inscricoes($regs);
            foreach ($regs as $r) {
                $q = Carbon::parse($r->created_at, 'UTC')->setTimezone(self::FUSO);
                $lote = in_array($r->tabela, self::LOTES, true) ? explode('|', (string) $r->descricao) + ['', '', ''] : ['', '', ''];
                $m = $this->mudou($r);
                $junta = fn (string $k) => implode('; ', array_map(fn ($c) => $c['campo'] . ($c[$k] !== null ? ': ' . $c[$k] : ''),
                    array_filter($m, fn ($c) => $c[$k] !== null || ($k === 'para' && $c['de'] === null))));
                $saida[] = [$q->format('d/m/Y'), $q->format('H:i'), $this->quem($r), $r->matricula, self::acao($r->acao), self::ONDE[$r->tabela][0] ?? $r->tabela,
                    $this->inscricaoDe($r, $insc), $lote[0], $lote[1], $lote[2], in_array($r->tabela, self::LOTES, true) ? null : $r->descricao,
                    $junta('de'), $junta('para'), $r->importacao_id, $r->programa ? 'Programa no servidor' : self::aparelho((string) $r->dispositivo), $r->programa ? null : $r->ip];
            }
        }

        return $saida;
    }

    private static function acao(string $a): string
    {
        return ['conferiu cadastro' => 'Conferiu', 'conferiu com cadastro' => 'Conferiu com o cadastro'][$a] ?? mb_strtoupper(mb_substr($a, 0, 1)) . mb_substr($a, 1);
    }

    private function quem(object $r): string
    {
        // Excluído o usuário, o banco esvazia user_id; o nome e a matrícula ficam.
        if ($r->user_id === null && $r->matricula !== null) {
            return "{$r->usuario_nome} (usuário excluído)";
        }
        if ($r->user_id === null) {
            return $r->tabela === 'acesso' ? 'Não identificado' : 'Sistema' . ($r->usuario_nome ? " ({$r->usuario_nome})" : '');
        }

        return ($r->usuario_nome ?: 'Usuário ' . $r->user_id) . ($r->programa ? ', por programa' : '');
    }

    /** "Buritis I · Q 5 · L 12", ou a descrição guardada. */
    private function alvo(object $r): string
    {
        $p = explode('|', (string) $r->descricao);
        if (in_array($r->tabela, self::LOTES, true) && count($p) === 3) {
            $x = fn (string $v) => $v === '' || $v === '?' ? '—' : $v;

            return $x($p[0]) . ' · Q ' . $x($p[1]) . ' · L ' . $x($p[2]);
        }

        return (string) preg_replace('/^Conferência: /', '', (string) $r->descricao) ?: (self::ONDE[$r->tabela][1] ?? 'registro') . ' nº ' . $r->registro_id;
    }

    /** @return array<int,string> lote => inscrição formatada */
    private function inscricoes(Collection $regs): array
    {
        $ids = $regs->whereIn('tabela', self::LOTES)->pluck('registro_id')->filter()->unique();

        return $ids->isEmpty() ? [] : DB::table('lotes')->whereIn('id', $ids)->get(['id', 'inscricao_montada', 'inscricao_imobiliaria'])
            ->mapWithKeys(fn ($l) => [$l->id => ($l->inscricao_montada ?: $l->inscricao_imobiliaria) ? InscricaoImobiliaria::formatar((string) ($l->inscricao_montada ?: $l->inscricao_imobiliaria)) : null])
            ->filter()->all();
    }

    private function inscricaoDe(object $r, array $insc): ?string
    {
        if (in_array($r->tabela, self::LOTES, true)) {
            return $insc[$r->registro_id] ?? null;
        }

        return preg_match('/\d{2}\.\d{3}\.\d{3}\.\d{4}\.\d{3}/', (string) $r->descricao, $m) ? $m[0] : null;
    }

    /** @return list<array{campo:string, de:?string, para:?string}> de e para nulos: só o nome do campo */
    private function mudou(object $r): array
    {
        $antes = json_decode($r->dados_anteriores ?? 'null', true) ?: [];
        $novos = json_decode($r->dados_novos ?? 'null', true) ?: [];
        $m = [];
        $outros = [];
        foreach ($novos as $c => $v) {
            $de = $antes[$c] ?? null;
            if (in_array($c, self::RUIDO, true) || $v === $de || (is_scalar($v) && is_scalar($de) && (string) $v === (string) $de)) {
                continue;
            }
            if (isset(self::CAMPOS[$c]) && ! is_array($v) && ! is_array($de)) {
                if ($v !== null && $v !== '' || $de !== null) {
                    $m[] = ['campo' => self::CAMPOS[$c], 'de' => $antes ? self::valor($c, $de) : null, 'para' => self::valor($c, $v)];
                }
            } elseif ($antes) {
                $outros[] = str_replace('_', ' ', (string) $c);
            }
        }
        if ($outros) {
            $m[] = ['campo' => 'Também mudou: ' . implode(', ', array_slice($outros, 0, 8)) . (count($outros) > 8 ? ' e mais ' . (count($outros) - 8) : ''), 'de' => null, 'para' => null];
        }
        if (! $m && $r->acao === 'editou' && in_array($r->tabela, self::LOTES, true)) {
            $m[] = ['campo' => 'Desenho do lote', 'de' => null, 'para' => null];
        }

        return $m;
    }

    private static function valor(string $campo, mixed $v): string
    {
        if ($v === null || $v === '') {
            return 'vazio';
        }
        if (in_array($campo, ['ativo', 've_auditoria'], true)) {
            return $v ? 'sim' : 'não';
        }
        if (is_numeric($v) && (str_ends_with($campo, '_m2') || str_ends_with($campo, '_m'))) {
            return number_format((float) $v, 2, ',', '.') . (str_ends_with($campo, '_m2') ? ' m²' : ' m');
        }
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)/', (string) $v, $d)) {
            return "{$d[3]}/{$d[2]}/{$d[1]}";
        }

        return mb_strlen((string) $v) > 120 ? mb_substr((string) $v, 0, 119) . '…' : (string) $v;
    }

    /** "Chrome no Windows", do texto que o navegador manda. */
    private static function aparelho(string $ua): ?string
    {
        if ($ua === '') {
            return null;
        }
        $acha = function (array $nomes) use ($ua) {
            foreach ($nomes as $trecho => $nome) {
                if (str_contains($ua, $trecho)) {
                    return $nome;
                }
            }

            return null;
        };
        $nav = $acha(['Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari']);
        $so = $acha(['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'Mac', 'Linux' => 'Linux']);

        return $nav || $so ? implode(' no ', array_filter([$nav, $so])) : mb_substr($ua, 0, 60);
    }
}
