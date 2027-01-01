<?php

namespace App\Models;

use App\Models\Concerns\RegistraAuditoria;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'matricula', 'password', 'perfil', 'tipo_usuario', 'modulos', 'ativo', 'assinatura', 'curador_cadastral'])]
#[Hidden(['password', 'remember_token', 've_auditoria'])]
class User extends Authenticatable
{
    use RegistraAuditoria;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Níveis de acesso, do mais amplo para o mais restrito. */
    public const PERFIS = ['admin', 'comum', 'viewer'];

    /** Cargos. Só `agente` pode ter perfil acima de `viewer`. */
    public const CARGOS = ['agente', 'coordenador', 'secretario', 'topografo', 'arquiteto', 'contribuinte'];

    /**
     * Quem usa o mapa sem ser servidor da fiscalização.
     *
     * Vê lote, cadastro e a EXISTÊNCIA de vistorias e autos — nunca o conteúdo.
     * A trava de escrita já vem de `perfilEfetivo()` (não é agente, é
     * visualizador); esta lista acrescenta a trava de LEITURA, que o perfil
     * sozinho não dá: um coordenador visualizador lê auto, um topógrafo não.
     */
    public const EXTERNOS = ['topografo', 'arquiteto', 'contribuinte'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'ultimo_acesso_em'  => 'datetime',
            'password'          => 'hashed',
            'ativo'             => 'boolean',
            'modulos'           => 'array',
            've_auditoria'      => 'boolean',
        ];
    }

    // ── Módulos (config/modulos.php) ─────────────────────────────

    /**
     * As fiscalizações a que o usuário tem acesso, na ordem do seletor.
     *
     * O administrador tem todas: é ele quem cadastra usuário, legislação e
     * parâmetros dos dois lados, e não teria como fazê-lo de um módulo que não
     * enxerga. Sem nada gravado vale Obras — o sistema era só Obras até
     * 25/10/2026, e quem já existia continua vendo o que via.
     *
     * @return list<string>
     */
    public function modulos(): array
    {
        $todos = \App\Support\Modulo::todos();
        if ($this->isAdmin()) {
            return $todos;
        }

        $meus = array_values(array_intersect($todos, (array) ($this->getAttribute('modulos') ?? [])));

        return $meus ?: ['obras'];
    }

    public function temModulo(string $modulo): bool
    {
        return in_array($modulo, $this->modulos(), true);
    }

    // ── Autorização ──────────────────────────────────────────────
    // Mesmos nomes de `session.js` do AppPOSTURAS, de propósito: quem já mexeu
    // naquele código reconhece a semântica sem precisar reler.

    // Todas leem `perfilEfetivo()`, nunca a coluna `perfil` crua — senão a
    // trava do cargo (logo abaixo) seria decorativa.

    /** Acesso total: usuários, parâmetros, legislação, auditoria. */
    public function isAdmin(): bool
    {
        return $this->ativo && $this->perfilEfetivo() === 'admin';
    }

    /**
     * A Auditoria é de quem foi liberado, um a um, e nem o administrador é por
     * padrão. Libera quem já tem acesso, no cadastro de usuários; o primeiro,
     * só no servidor (auditoria:liberar). Externo e conta desativada, nunca.
     */
    public function podeVerAuditoria(): bool
    {
        return $this->ativo && ! $this->isExterno() && (bool) $this->ve_auditoria;
    }

    /** Só consulta. Nenhuma escrita, em nenhum módulo. */
    public function isViewer(): bool
    {
        return ! $this->ativo || $this->perfilEfetivo() === 'viewer';
    }

    /** Pode criar e alterar registros (vistorias, obras, documentos). */
    /**
     * Pode corrigir a BASE CADASTRAL direto no mapa?
     *
     * Poder transversal, e não um degrau acima de administrador: administrar o
     * sistema (usuários, legislação, UPF) e responder pelo cadastro são
     * responsabilidades diferentes, e podem estar em pessoas diferentes.
     *
     * Exige `canEdit` junto porque visualizador não escreve nada, marcado ou
     * não — a permissão acrescenta poder a quem já opera, nunca cria acesso do
     * nada.
     */
    /** As ordens de serviço em que este usuário foi designado. */
    public function ordensServico(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(OrdemServico::class, 'os_fiscais')
            ->withPivot(['ciencia_em', 'assinatura'])
            ->withTimestamps();
    }

    public function podeCurarCadastro(): bool
    {
        // O externo é visualizador por força do cargo, e por isso não passaria
        // em `canEdit`. Para ele, a marcação de curador é a permissão inteira:
        // corrige o DESENHO do cadastro, e nada da fiscalização — os atos que
        // dependem de protocolo e vistoria continuam exigindo `canEdit`.
        return $this->ativo && (bool) $this->curador_cadastral
            && ($this->canEdit() || $this->isExterno());
    }

    /** Topógrafo, arquiteto ou contribuinte — ver EXTERNOS. */
    public function isExterno(): bool
    {
        return in_array($this->tipo_usuario, self::EXTERNOS, true);
    }

    /**
     * Pode ABRIR vistoria, auto, notificação, protocolo e ordem de serviço?
     *
     * Saber que existem, todos sabem — a ficha do lote lista. Ler o conteúdo é
     * da fiscalização. Negado também a usuário desativado, pela mesma razão
     * de `isViewer()`.
     */
    public function podeVerDocumentos(): bool
    {
        return $this->ativo && ! $this->isExterno();
    }

    /**
     * Vê TODAS as sinalizações pendentes? Só quem as atende: o agente de
     * fiscalização e o administrador. Os demais — coordenação, secretário e
     * os de fora — veem as que eles mesmos criaram (Sinalizacao::visiveisPara).
     */
    public function veTodasSinalizacoes(): bool
    {
        return $this->ativo && ($this->isAdmin() || $this->tipo_usuario === 'agente');
    }

    public function canEdit(): bool
    {
        return $this->ativo && in_array($this->perfilEfetivo(), ['admin', 'comum'], true);
    }

    /**
     * Só quem é agente de fiscalização lavra documento — coordenador e
     * secretário acompanham, não autuam. Espelha `podeCadastrarAutos()`.
     */
    /**
     * CPF/CNPJ e endereço do proprietário: só quem lavra a peça (o agente) e o
     * administrador. Os demais servidores veem o nome. Ver
     * App\Cadastro\ProprietariosVisiveis.
     */
    public function podeVerDadosDoProprietario(): bool
    {
        return $this->ativo && ($this->isAdmin() || $this->tipo_usuario === 'agente');
    }

    public function podeLavrarDocumento(): bool
    {
        return $this->canEdit() && $this->tipo_usuario === 'agente';
    }

    /**
     * Perfil efetivo, aplicando a regra do cargo.
     *
     * A regra "só agente pode ser admin/comum" existe no AppPOSTURAS apenas no
     * formulário de usuários. Repeti-la aqui é o que impede que uma alteração
     * feita direto no banco, ou por uma tela futura que esqueça a validação,
     * conceda escrita a quem não deveria ter.
     */
    public function perfilEfetivo(): string
    {
        if ($this->tipo_usuario !== 'agente' && $this->perfil !== 'viewer') {
            return 'viewer';
        }
        return $this->perfil;
    }

    /**
     * Duas letras para o avatar: iniciais do primeiro e do último nome.
     *
     * Ignora as partículas ("de", "dos", "da"), senão "João da Silva" viraria
     * "JD" — que não identifica ninguém numa lista de servidores.
     */
    public function iniciais(): string
    {
        $partes = array_values(array_filter(
            preg_split('/\s+/', trim($this->name)),
            fn ($p) => ! in_array(mb_strtolower($p), ['de', 'da', 'do', 'das', 'dos', 'e'], true)
        ));

        if (! $partes) {
            return '?';
        }

        $primeira = mb_substr($partes[0], 0, 1);
        $ultima = count($partes) > 1 ? mb_substr(end($partes), 0, 1) : '';

        return mb_strtoupper($primeira . $ultima);
    }

    /** Rótulo do perfil para exibição. */
    public function perfilRotulo(): string
    {
        return match ($this->perfilEfetivo()) {
            'admin'  => 'Administrador',
            'comum'  => 'Comum',
            default  => 'Visualizador',
        };
    }
}
