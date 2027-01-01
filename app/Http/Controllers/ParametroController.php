<?php

namespace App\Http\Controllers;

use App\Cadastro\InscricoesGravadas;
use App\Models\CadastroBairro;
use App\Models\Decibelimetro;
use App\Models\Feriado;
use App\Models\Logradouro;
use App\Models\Lote;
use App\Models\Parametro;
use App\Models\Upf;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Parâmetros do sistema — usuários, dados do órgão, UPF e feriados.
 *
 * Tudo aqui é reservado a administrador: são as engrenagens que decidem se um
 * documento pode ser lavrado (feriado errado vicia prazo de defesa; UPF
 * errada vicia valor de multa) e quem tem acesso ao quê.
 */
class ParametroController extends Controller
{
    private function exigirAdmin(Request $r): ?JsonResponse
    {
        return $r->user()->isAdmin()
            ? null
            : response()->json(['message' => 'Só administrador acessa os parâmetros do sistema.'], 403);
    }

    /** GET /api/parametros — tudo que a tela precisa, de uma vez. */
    public function index(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        // A área do contorno de cada bairro no mapa, pelo nome do desenho:
        // a tela de Bairros confere com ela a soma das áreas dos atos.
        $areasDosContornos = [];
        foreach (DB::select('SELECT nome, ST_Area(geom) AS area FROM bairros') as $c) {
            $areasDosContornos[\App\Cadastro\BairrosDoDesenho::chave($c->nome)] = round((float) $c->area, 2);
        }

        return response()->json([
            'usuarios' => User::orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email,
                'matricula' => $u->matricula, 'perfil' => $u->perfil,
                'curador_cadastral' => (bool) $u->curador_cadastral,
                'tipo_usuario' => $u->tipo_usuario, 'ativo' => $u->ativo,
                'perfil_rotulo' => $u->perfilRotulo(),
                // O que está GRAVADO, e não User::modulos(): o administrador
                // enxerga todos de qualquer jeito, mas a marcação dele
                // continua valendo se um dia deixar de ser administrador.
                'modulos' => $u->getAttribute('modulos') ?: ['obras'],
            // Quem abre a Auditoria: só quem também abre fica sabendo.
            ] + ($r->user()->podeVerAuditoria() ? ['ve_auditoria' => (bool) $u->ve_auditoria] : [])),
            // Com outro módulo aberto, o cabeçalho impresso mostra (e grava)
            // o valor DELE — ver salvarGeral e Parametro::doModulo.
            'geral' => collect(Parametro::CHAVES)->map(fn ($def, $chave) => [
                'chave' => $chave,
                'descricao' => $def[2] . ($this->doModuloAtivo($r, $chave) ? ' — só ' . \App\Support\Modulo::rotulo(\App\Support\Modulo::ativo($r->user())) : ''),
                'valor' => $this->doModuloAtivo($r, $chave)
                    ? Parametro::doModulo($chave, \App\Support\Modulo::ativo($r->user()))
                    : Parametro::get($chave, $def[0]),
            ])->values(),
            // Data pura (Y-m-d), não o datetime ISO que o cast 'date' serializa
            // por padrão — senão a tela mostra "01T00:00:00.000000Z/01/2026".
            'upfs' => Upf::orderByDesc('exercicio')->get()->map(fn (Upf $u) => [
                'id' => $u->id, 'exercicio' => $u->exercicio, 'valor' => $u->valor,
                'vigencia_inicio' => $u->vigencia_inicio->format('Y-m-d'), 'norma' => $u->norma,
            ]),
            'feriados' => Feriado::orderBy('data')->get()->map(fn (Feriado $f) => [
                'id' => $f->id, 'data' => $f->data->format('Y-m-d'), 'nome' => $f->nome,
                'tipo' => $f->tipo, 'recorrente' => $f->recorrente,
            ]),
            // Ordenados pelo CÓDIGO, que é como a lista da prefeitura vem e
            // como o cadastrador confere: procurar o 47 numa lista alfabética
            // é procurar duas vezes.
            'bairros' => CadastroBairro::with('atos')->orderByRaw('CAST(codigo AS UNSIGNED)')->get()
                ->map(fn (CadastroBairro $b) => [
                    'id' => $b->id, 'codigo' => $b->codigo,
                    'nome_cadastro' => $b->nome_cadastro, 'nome_gis' => $b->nome_gis,
                    'apelido' => $b->apelido,
                    'abreviacao' => $b->abreviacao,
                    // Calculados: a aprovação mais antiga da lista de atos.
                    'ato_aprovacao' => $b->ato_aprovacao,
                    'data_aprovacao' => $b->data_aprovacao?->format('Y-m-d'),
                    'atos' => $b->atos->map(fn ($a) => $a->paraTela())->values(),
                    // Para conferir a soma das áreas dos atos: a do contorno no mapa.
                    'area_contorno_m2' => $b->nome_gis ? ($areasDosContornos[\App\Cadastro\BairrosDoDesenho::chave($b->nome_gis)] ?? null) : null,
                    'lotes' => $b->lotesEmUso(),
                ]),
            'tipos_ato_bairro' => collect(\App\Models\BairroAto::TIPOS)->map(fn ($r, $v) => ['valor' => $v, 'rotulo' => $r])->values(),
            'perfis' => User::PERFIS,
            'cargos' => User::CARGOS,
            'cargos_externos' => User::EXTERNOS,
            'tipos_feriado' => collect(Feriado::TIPOS)->map(fn ($r, $v) => ['valor' => $v, 'rotulo' => $r])->values(),
            // Posturas: o equipamento de medição e a relação rua↔bairro.
            'modulo' => \App\Support\Modulo::ativo($r->user()),
            'decibelimetros' => Decibelimetro::orderByDesc('ativo')->orderBy('modelo')->get()->map(fn (Decibelimetro $d) => [
                'id' => $d->id, 'tipo' => $d->tipo, 'fabricante' => $d->fabricante, 'modelo' => $d->modelo,
                'identificacao' => $d->identificacao, 'serie' => $d->serie,
                'certificado_calibracao' => $d->certificado_calibracao, 'empresa_calibradora' => $d->empresa_calibradora,
                'data_calibracao' => $d->data_calibracao?->format('Y-m-d'),
                'validade_calibracao_meses' => $d->validade_calibracao_meses,
                'calibrado_ate' => $d->calibradoAte()?->format('d/m/Y'),
                'vencido' => $d->calibracaoVencida(),
                // Arquivo guardado aqui → a rota que o entrega; endereço externo → como está.
                'certificado_pdf_url' => ! $d->certificado_pdf_url ? null
                    : (str_starts_with($d->certificado_pdf_url, 'http') ? $d->certificado_pdf_url
                        : '/api/parametros/decibelimetros/' . $d->id . '/certificado'),
                'ativo' => $d->ativo, 'rotulo' => $d->rotulo(),
            ]),
            'ruas' => Logradouro::with(['vinculos' => fn ($q) => $q->orderBy('bairro')])->orderBy('nome')->get()
                // Sem tipo, a rua não completa o endereço do cadastro; vai para
                // as pendências da aba junto com a que não tem bairro.
                ->map(fn (Logradouro $l) => ['id' => $l->id, 'nome' => $l->nome, 'bairros' => $l->vinculos->pluck('bairro'),
                    'sem_tipo' => ! \App\Cadastro\TipoDoLogradouro::temTipo($l->nome)]),
        ]);
    }

    /**
     * GET /api/parametros/ruas/sem-tipo — os logradouros do cadastro municipal
     * que vieram sem o tipo e que a lista de ruas não completa (ver
     * App\Cadastro\TipoDoLogradouro). Só na hora em que a aba abre: percorre o
     * cadastro inteiro agrupado por nome e bairro.
     */
    public function ruasSemTipo(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $linhas = DB::table('cadastro_externo_imoveis')->whereNull('ausente_desde_carga_id')
            ->whereNotNull('logradouro')->where('logradouro', '<>', '')
            ->selectRaw('logradouro, nome_bairro AS bairro, codigo_bairro AS codigo, COUNT(*) AS n')
            ->groupBy('logradouro', 'nome_bairro', 'codigo_bairro')->cursor();

        return response()->json(['pendencias' => \App\Cadastro\TipoDoLogradouro::pendencias($linhas)]);
    }

    // ── DECIBELÍMETROS (Posturas) ────────────────────────────────

    /** POST /api/parametros/decibelimetros — cria ou atualiza. */
    public function salvarDecibelimetro(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate([
            'id'                        => ['nullable', 'exists:decibelimetros,id'],
            'tipo'                      => ['nullable', 'string', 'max:80'],
            'fabricante'                => ['nullable', 'string', 'max:80'],
            'modelo'                    => ['required', 'string', 'max:80'],
            'identificacao'             => ['nullable', 'string', 'max:80'],
            'serie'                     => ['nullable', 'string', 'max:80'],
            'certificado_calibracao'    => ['nullable', 'string', 'max:120'],
            'empresa_calibradora'       => ['nullable', 'string', 'max:160'],
            'data_calibracao'           => ['nullable', 'date'],
            'validade_calibracao_meses' => ['nullable', 'integer', 'min:1', 'max:120'],
            'ativo'                     => ['nullable', 'boolean'],
        ], ['modelo.required' => 'Informe o modelo do aparelho.']);

        $dec = Decibelimetro::updateOrCreate(['id' => $d['id'] ?? null],
            collect($d)->except('id')->all() + ['tipo' => $d['tipo'] ?? 'Decibelímetro Digital', 'ativo' => $d['ativo'] ?? true]);

        return response()->json(['message' => 'Decibelímetro gravado.', 'id' => $dec->id]);
    }

    /** GET /api/parametros/decibelimetros/{decibelimetro}/certificado — o PDF trazido do AppPOSTURAS. */
    public function certificadoDecibelimetro(Decibelimetro $decibelimetro)
    {
        $caminho = $decibelimetro->certificado_pdf_url;
        abort_if(! $caminho || str_starts_with($caminho, 'http') || ! Storage::disk('local')->exists($caminho), 404);

        return Storage::disk('local')->response($caminho, $decibelimetro->certificado_pdf_nome ?: 'certificado.pdf',
            ['Content-Type' => 'application/pdf']);
    }

    /** DELETE /api/parametros/decibelimetros/{decibelimetro} */
    public function excluirDecibelimetro(Request $r, Decibelimetro $decibelimetro): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }
        $decibelimetro->delete();

        return response()->json(['message' => 'Decibelímetro excluído.']);
    }

    // ── RUAS E BAIRROS ───────────────────────────────────────────

    /**
     * POST /api/parametros/ruas — a rua e os bairros dela, de uma vez.
     *
     * O bairro tem de estar na aba Bairros (o nome do cadastro). Antes, o
     * digitado entrava sozinho numa lista à parte e a mesma divisa ganhava
     * duas grafias (23/10/2026). A ligação que a rua já tinha com um nome de
     * fora continua aceita — ela vem da importação do Posturas e some quando
     * alguém a tirar.
     */
    public function salvarRua(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate([
            'id'        => ['nullable', 'exists:logradouros,id'],
            'nome'      => ['required', 'string', 'max:180'],
            'bairros'   => ['array'],
            'bairros.*' => ['string', 'max:160'],
        ], ['nome.required' => 'Informe o nome da rua.']);

        $nome = Logradouro::normalizar($d['nome']);
        $outra = Logradouro::where('nome', $nome)->when($d['id'] ?? null, fn ($q, $id) => $q->where('id', '<>', $id))->exists();
        if ($outra) {
            return response()->json(['message' => 'Já existe uma rua com esse nome.'], 422);
        }
        $bairros = collect($d['bairros'] ?? [])->map(fn ($b) => Logradouro::normalizar($b))->filter()->unique()->values();
        $cadastrados = CadastroBairro::nomesDeEndereco();
        $jaLigados = ($d['id'] ?? null) ? Logradouro::find($d['id'])->bairros() : [];
        $fora = $bairros->reject(fn ($b) => in_array($b, $cadastrados, true) || in_array($b, $jaLigados, true));
        if ($fora->isNotEmpty()) {
            return response()->json(['message' => 'Bairro fora da aba Bairros: ' . $fora->implode(', ') . '. Cadastre-o lá antes de ligar à rua.'], 422);
        }

        $rua = DB::transaction(function () use ($d, $nome, $bairros) {
            $rua = Logradouro::updateOrCreate(['id' => $d['id'] ?? null], ['nome' => $nome]);
            $rua->vinculos()->whereNotIn('bairro', $bairros->all())->delete();
            foreach ($bairros as $b) {
                $rua->vinculos()->firstOrCreate(['bairro' => $b]);
            }

            return $rua;
        });
        \App\Cadastro\TipoDoLogradouro::esquecer();

        return response()->json(['message' => 'Rua gravada.', 'id' => $rua->id]);
    }

    /** DELETE /api/parametros/ruas/{logradouro} */
    public function excluirRua(Request $r, Logradouro $logradouro): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }
        $logradouro->delete();
        \App\Cadastro\TipoDoLogradouro::esquecer();

        return response()->json(['message' => 'Rua excluída.']);
    }

    // ── USUÁRIOS ─────────────────────────────────────────────────

    /** POST /api/parametros/usuarios — cria ou atualiza. Senha só se informada. */
    public function salvarUsuario(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate([
            'id'           => ['nullable', 'exists:users,id'],
            'name'         => ['required', 'string', 'max:160'],
            // UM DOS DOIS basta: o login aceita matrícula ou e-mail, e servidor
            // de campo nem sempre tem e-mail. Sem nenhum, ninguém entraria.
            'email'        => ['nullable', 'required_without:matricula', 'email', 'max:160',
                Rule::unique('users', 'email')->ignore($r->input('id'))],
            // Única desde que a matrícula virou identificador de login: sem
            // isto, cadastrar uma repetida só falharia lá no banco, com erro
            // 500 e sem dizer ao usuário qual campo está errado.
            'matricula'    => ['nullable', 'required_without:email', 'string', 'max:30',
                Rule::unique('users', 'matricula')->ignore($r->input('id'))],
            'perfil'       => ['required', Rule::in(User::PERFIS)],
            'tipo_usuario' => ['required', Rule::in(User::CARGOS)],
            'ativo'        => ['nullable', 'boolean'],
            // Permissão para corrigir a base do mapa. Ver a migration
            // 2026_08_27_000100 para por que ela não é um perfil.
            'curador_cadastral' => ['nullable', 'boolean'],
            // Quais fiscalizações a pessoa usa (config/modulos.php).
            // Acesso à Auditoria: só quem tem acesso concede, com a própria senha.
            've_auditoria' => ['nullable', 'boolean'],
            'minha_senha'  => ['nullable', 'string', 'max:255'],
            'modulos'      => ['nullable', 'array', 'min:1'],
            'modulos.*'    => [Rule::in(\App\Support\Modulo::todos())],
            'senha'        => ['nullable', 'string', Password::min(8)->letters()->numbers(), 'confirmed'],
        ], [
            'modulos.min'                => 'Marque ao menos um módulo.',
            'email.required_without'     => 'Informe a matrícula ou o e-mail — é por um deles que o usuário entra.',
            'matricula.required_without' => 'Informe a matrícula ou o e-mail — é por um deles que o usuário entra.',
        ]);

        // Externo é visualizador, sempre. `perfilEfetivo()` já garantiria isso
        // na leitura; gravar o que vale evita a tela mostrar "Comum" para um
        // topógrafo que, na prática, não escreve nada.
        if (in_array($d['tipo_usuario'], User::EXTERNOS, true)) {
            $d['perfil'] = 'viewer';
        }

        // Não deixar o admin se rebaixar ou desativar sozinho: travaria o
        // acesso ao próprio módulo de parâmetros sem ninguém para reverter.
        if (($d['id'] ?? null) == $r->user()->id
            && ($d['perfil'] !== 'admin' || ($d['ativo'] ?? true) === false)) {
            return response()->json(['message' => 'Você não pode remover seu próprio acesso de administrador.'], 422);
        }

        // AUDITORIA. De quem não tem acesso, o campo é ignorado; externo não recebe.
        $tem = (bool) User::whereKey($d['id'] ?? 0)->value('ve_auditoria');
        $fica = $r->user()->podeVerAuditoria() && isset($d['ve_auditoria'])
            ? $d['ve_auditoria'] && ! in_array($d['tipo_usuario'], User::EXTERNOS, true) : $tem;
        if ($tem && ! $fica && ($d['id'] ?? null) == $r->user()->id) {
            return response()->json(['message' => 'Você não pode retirar o seu próprio acesso à Auditoria.'], 422);
        }
        // Quem abre a Auditoria só troca a senha no próprio perfil, dizendo a
        // atual: por aqui, outro administrador daria a senha e entraria com ela.
        if (! empty($d['senha']) && $tem && $fica) {
            return response()->json(['message' => 'Este usuário tem acesso à Auditoria: só ele troca a própria senha, em Meu perfil. Se a esqueceu, retire o acesso, troque a senha e libere de novo.'], 422);
        }
        if ($tem !== $fica) {
            AuditoriaController::conferirSenha($r, (string) ($d['minha_senha'] ?? ''), 'ao liberar a Auditoria no cadastro de usuários');
        }

        // Usuário NOVO nasce com senha. Antes a senha era gravada num segundo
        // passo, depois do INSERT — e `password` não tem valor padrão, então
        // o MySQL em modo estrito recusava todo cadastro novo.
        if (empty($d['id']) && empty($d['senha'])) {
            return response()->json(['message' => 'Defina a senha do novo usuário.'], 422);
        }

        $atributos = [
            // Vazio vira NULO: '' não é distinto num índice único, então
            // dois usuários sem matrícula (ou sem e-mail) colidiriam entre si.
            'name' => $d['name'], 'email' => ($d['email'] ?? '') !== '' ? $d['email'] : null,
            'matricula' => ($d['matricula'] ?? '') !== '' ? $d['matricula'] : null,
            'perfil' => $d['perfil'], 'tipo_usuario' => $d['tipo_usuario'], 'ativo' => $d['ativo'] ?? true,
            'curador_cadastral' => $d['curador_cadastral'] ?? false,
        ];
        // Na ordem do seletor, sem repetição. Não informado: o usuário novo
        // nasce em Obras, e o existente fica como está.
        if (isset($d['modulos'])) {
            $atributos['modulos'] = array_values(array_intersect(\App\Support\Modulo::todos(), $d['modulos']));
        } elseif (empty($d['id'])) {
            $atributos['modulos'] = ['obras'];
        }
        if (! empty($d['senha'])) {
            $atributos['password'] = Hash::make($d['senha']);
        }

        $usuario = User::updateOrCreate(['id' => $d['id'] ?? null], $atributos);
        if ($tem !== $fica) {
            $usuario->forceFill(['ve_auditoria' => $fica])->save();   // entra na trilha
        }

        return response()->json(['message' => 'Usuário gravado.', 'id' => $usuario->id]);
    }

    // ── PARÂMETROS GERAIS ────────────────────────────────────────

    /** POST /api/parametros/geral — grava um lote de chave/valor. */
    public function salvarGeral(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate(['valores' => ['required', 'array'], 'valores.orgao_cnpj' => ['nullable', 'string', new \App\Rules\CpfCnpj]]);

        $modulo = \App\Support\Modulo::ativo($r->user());
        foreach ($d['valores'] as $chave => $valor) {
            if (! array_key_exists($chave, Parametro::CHAVES)) { continue; }
            // O cabeçalho de outro módulo vai para "chave.modulo"; o de Obras
            // (e o resto) continua na chave geral.
            $destino = $this->doModuloAtivo($r, $chave) ? "$chave.$modulo" : $chave;
            Parametro::set($destino, (string) $valor);
        }

        return response()->json(['message' => 'Parâmetros gravados.']);
    }

    /**
     * As linhas do cabeçalho impresso que cada módulo tem as suas: órgão,
     * departamento, divisão, telefone e selo. Posturas e Obras são divisões
     * diferentes da mesma secretaria, e cada peça sai com a sua.
     */
    private const DO_MODULO = ['orgao_nome', 'orgao_departamento', 'orgao_divisao', 'orgao_telefone', 'impressao_selo'];

    /** A chave é do cabeçalho de um módulo que não é Obras (o padrão)? */
    private function doModuloAtivo(Request $r, string $chave): bool
    {
        return in_array($chave, self::DO_MODULO, true) && \App\Support\Modulo::ativo($r->user()) !== 'obras';
    }

    // ── UPF ──────────────────────────────────────────────────────

    /** POST /api/parametros/upf */
    public function salvarUpf(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        // Editar vem com o id; "+ Nova UPF" de um exercício que já existe é
        // recusado, em vez de sobrescrever em silêncio o valor de outro ano.
        $d = $r->validate([
            'id'              => ['nullable', 'exists:upfs,id'],
            'exercicio'       => ['required', 'integer', 'min:2020', 'max:2100',
                Rule::unique('upfs', 'exercicio')->ignore($r->input('id'))],
            'valor'           => ['required', 'numeric', 'min:0.0001'],
            'vigencia_inicio' => ['required', 'date'],
            'norma'           => ['nullable', 'string', 'max:80'],
        ], ['exercicio.unique' => 'Já existe UPF para este exercício — use o Editar dela.']);

        Upf::updateOrCreate(['id' => $d['id'] ?? null], collect($d)->except('id')->all());

        return response()->json(['message' => 'UPF gravada.']);
    }

    public function excluirUpf(Request $r, Upf $upf): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }
        $upf->delete();
        return response()->json(['message' => 'UPF removida.']);
    }

    // ── FERIADOS ─────────────────────────────────────────────────

    /** POST /api/parametros/feriados */
    public function salvarFeriado(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate([
            'id'         => ['nullable', 'exists:feriados,id'],
            'data'       => ['required', 'date'],
            'nome'       => ['required', 'string', 'max:80'],
            'tipo'       => ['required', Rule::in(array_keys(Feriado::TIPOS))],
            'recorrente' => ['nullable', 'boolean'],
        ]);

        Feriado::updateOrCreate(['id' => $d['id'] ?? null], $d + ['recorrente' => $d['recorrente'] ?? false]);

        return response()->json(['message' => 'Feriado gravado.']);
    }

    public function excluirFeriado(Request $r, Feriado $feriado): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }
        $feriado->delete();
        return response()->json(['message' => 'Feriado removido.']);
    }

    // ── BAIRROS ──────────────────────────────────────────────────

    /**
     * POST /api/parametros/bairros — cria ou altera.
     *
     * `nome_gis` é o texto que os lotes convertidos do DWG guardam em
     * `lotes.bairro`, e é por ele que o sistema chega ao código do cadastro.
     * Fica NULO enquanto o bairro não foi levantado: bairro do município que
     * ainda não tem desenho existe para ser escolhido, e não tem nome de GIS
     * nenhum — inventar um faria a ponte casar com o que não devia.
     */
    public function salvarBairro(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $d = $r->validate([
            'id'            => ['nullable', 'exists:cadastro_bairros,id'],
            'codigo'        => ['required', 'string', 'max:10',
                Rule::unique('cadastro_bairros', 'codigo')->ignore($r->input('id'))],
            'nome_cadastro' => ['required', 'string', 'max:160'],
            'nome_gis'      => ['nullable', 'string', 'max:160',
                Rule::unique('cadastro_bairros', 'nome_gis')->ignore($r->input('id'))],
            'apelido'       => ['nullable', 'string', 'max:160'],
            'abreviacao'    => ['sometimes', 'nullable', 'string', 'max:24'],
            // OS ATOS DO BAIRRO (18/11/2026): a lista inteira, como está na
            // tela. Ausente = não mexe nos atos; vazia = tira todos.
            'atos'              => ['sometimes', 'array', 'max:60'],
            'atos.*.id'         => ['nullable', 'integer'],
            'atos.*.tipo'       => ['required', Rule::in(array_keys(\App\Models\BairroAto::TIPOS))],
            'atos.*.ato'        => ['required', 'string', 'max:160'],
            'atos.*.data'       => ['nullable', 'date', 'before_or_equal:today'],
            'atos.*.area_m2'    => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'atos.*.observacao' => ['nullable', 'string', 'max:200'],
        ], [
            // A tradução do sistema não tem esta regra: sem isto a tela mostra
            // "validation.before_or_equal".
            'atos.*.data.before_or_equal' => 'A data do ato não pode ser no futuro.',
            'atos.*.ato.required'         => 'Informe a lei ou o decreto de cada ato.',
        ], [
            // Sem isto o erro sai como "Este nome gis já está cadastrado", com
            // o nome da COLUNA no lugar do nome do campo que a pessoa vê.
            'codigo'        => 'código',
            'nome_cadastro' => 'nome no cadastro',
            'nome_gis'      => 'nome no desenho',
            'abreviacao'    => 'abreviação',
            'atos.*.ato'    => 'lei ou decreto',
            'atos.*.data'   => 'data do ato',
            'atos.*.area_m2' => 'área do ato',
        ]);

        $bairro = CadastroBairro::find($d['id'] ?? null) ?? new CadastroBairro();
        $anterior = $bairro->nome_gis;
        $nomeAnterior = $bairro->nome_cadastro;
        $novo = ($d['nome_gis'] ?? null) ?: null;

        // O NOME NO DESENHO TRAVA QUANDO HÁ LOTE NELE.
        //
        // Os lotes guardam o TEXTO do bairro, não uma chave: trocar `nome_gis`
        // desliga todos do código do cadastro — e a inscrição deixa de ser
        // montada. Foi o que aconteceu em 02/10/2026, ao encurtar o nome para
        // o rótulo do mapa. Para isso existe o apelido, que é só rótulo.
        if ($anterior !== null && $novo !== $anterior) {
            $presos = Lote::where('bairro', $anterior)->count();
            if ($presos > 0) {
                return response()->json(['message' => sprintf(
                    'O nome no desenho liga %d lote(s) a este bairro e não pode mudar. '
                    . 'Para mudar como ele aparece no mapa, use o apelido.', $presos)], 422);
            }
        }

        DB::transaction(function () use ($bairro, $d, $novo, $nomeAnterior) {
            $bairro->fill([
                'codigo'        => $d['codigo'],
                'nome_cadastro' => $d['nome_cadastro'],
                'nome_gis'      => $novo,
                'apelido'       => trim((string) ($d['apelido'] ?? '')) ?: null,
                // Ausente (página aberta antes do campo existir) = não mexe.
                'abreviacao'    => array_key_exists('abreviacao', $d)
                    ? (trim((string) $d['abreviacao']) ?: null) : $bairro->abreviacao,
            ])->save();
            // As ruas guardam o NOME do bairro: renomeado, a ligação vai junto
            // (antes ficava no nome velho, que a denúncia não aceita).
            \App\Models\LogradouroBairro::renomear($nomeAnterior, $bairro->nome_cadastro);

            if (array_key_exists('atos', $d)) {
                // Linha a linha, e não "apaga tudo e recria": cada ato guarda a
                // sua trilha de auditoria (quem mudou a data, quem tirou).
                $existentes = $bairro->atos()->get()->keyBy('id');
                $ficam = [];
                foreach ($d['atos'] as $a) {
                    $ato = isset($a['id']) ? $existentes->get((int) $a['id']) : null;
                    $ato ??= new \App\Models\BairroAto(['cadastro_bairro_id' => $bairro->id]);
                    $ato->fill([
                        'tipo'       => $a['tipo'],
                        'ato'        => trim($a['ato']),
                        'data'       => ($a['data'] ?? null) ?: null,
                        'area_m2'    => isset($a['area_m2']) && $a['area_m2'] !== '' ? round((float) $a['area_m2'], 2) : null,
                        'observacao' => trim((string) ($a['observacao'] ?? '')) ?: null,
                    ])->save();
                    $ficam[] = $ato->id;
                }
                foreach ($existentes as $id => $ato) {
                    if (! in_array($id, $ficam, true)) {
                        $ato->delete();
                    }
                }
                // O ato e a data do bairro: a aprovação mais antiga.
                $bairro->recalcularAprovacao();
            }
        });

        // Código novo ou amarração nova mudam a inscrição dos lotes do bairro:
        // grava já, em vez de esperar alguém abrir o mapa ali.
        if ($novo !== null) {
            (new InscricoesGravadas())->gravar([$novo]);
        }
        \App\Cadastro\TipoDoLogradouro::esquecer();

        return response()->json(['message' => 'Bairro gravado.']);
    }

    /**
     * DELETE /api/parametros/bairros/{bairro}
     *
     * Bairro com lote não se apaga. Não é zelo excessivo: o lote guarda o NOME
     * do bairro, e não uma chave — apagar a linha não quebraria nada na hora,
     * e por isso mesmo o estrago só apareceria depois, quando a ficha de um
     * imóvel daquele bairro deixasse de trazer o código do cadastro.
     */
    public function excluirBairro(Request $r, CadastroBairro $bairro): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        if ($presos = $bairro->lotesEmUso()) {
            return response()->json([
                'message' => sprintf(
                    'Não dá para excluir: %d lote(s) do desenho estão neste bairro. '
                    . 'Mova-os antes, ou apenas corrija o nome aqui.',
                    $presos),
            ], 422);
        }

        $bairro->delete();

        return response()->json(['message' => 'Bairro removido.']);
    }

    /**
     * POST /api/parametros/brasao — envia o brasão do município.
     *
     * O sistema não traz brasão nenhum embutido: é ele que permite instalar a
     * mesma aplicação em outro município sem tocar no código. Por isso mora
     * aqui, ao lado do nome da entidade, e não em public/img.
     *
     * O fundo branco de fora do desenho é removido no envio, pela mesma
     * inundação a partir dos cantos usada nos ícones do app (ver
     * tools/gerar-icones.php). Sem isso o brasão aparece dentro de um
     * retângulo branco em cima da barra colorida — que é exatamente o que se
     * quer evitar num cabeçalho institucional.
     */
    public function salvarBrasao(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $r->validate([
            'brasao' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:4096'],
        ], [
            'brasao.image' => 'Envie uma imagem PNG ou JPG.',
            'brasao.max'   => 'A imagem deve ter no máximo 4 MB.',
        ]);

        $img = $this->limparFundo($r->file('brasao')->getRealPath());
        if (! $img) {
            return response()->json(['message' => 'Não foi possível ler a imagem enviada.'], 422);
        }

        // Nome com carimbo de tempo: o navegador guarda o brasão em cache, e
        // sobrescrever o mesmo arquivo deixaria o anterior na tela.
        $nome = 'brasao-' . now()->format('YmdHis') . '.png';
        Storage::disk('public')->put('orgao/' . $nome, $img);

        $anterior = Parametro::get('brasao_url');
        Parametro::set('brasao_url', Storage::url('orgao/' . $nome));

        // O antigo sai do disco: guardar histórico de brasão não serve a nada
        // e só acumula arquivo.
        if ($anterior && str_contains($anterior, '/orgao/')) {
            Storage::disk('public')->delete('orgao/' . basename($anterior));
        }

        return response()->json([
            'message' => 'Brasão atualizado.',
            'url'     => Parametro::get('brasao_url'),
        ]);
    }

    /** DELETE /api/parametros/brasao */
    public function excluirBrasao(Request $r): JsonResponse
    {
        if ($erro = $this->exigirAdmin($r)) { return $erro; }

        $atual = Parametro::get('brasao_url');
        if ($atual && str_contains($atual, '/orgao/')) {
            Storage::disk('public')->delete('orgao/' . basename($atual));
        }
        Parametro::set('brasao_url', '');

        return response()->json(['message' => 'Brasão removido.']);
    }

    /**
     * Torna transparente o fundo de FORA do desenho.
     *
     * Inundação a partir dos quatro cantos: a área externa é alcançada, o
     * branco de dentro do brasão (que faz parte do desenho) fica fechado pelos
     * traços e não é atingido. O alfa da borda é calculado desfazendo a
     * mistura com branco, o que preserva o antisserrilhado em vez de recortá-lo
     * em degraus. Mesma técnica de tools/gerar-icones.php.
     *
     * @return string|null PNG binário, ou null se a imagem não puder ser lida
     */
    private function limparFundo(string $caminho): ?string
    {
        $src = @imagecreatefromstring(file_get_contents($caminho));
        if (! $src) { return null; }

        $L = imagesx($src);
        $A = imagesy($src);

        $fora = array_fill(0, $L * $A, false);
        $pilha = [0, $L - 1, ($A - 1) * $L, $A * $L - 1];

        while ($pilha) {
            $i = array_pop($pilha);
            if ($i < 0 || $i >= $L * $A || $fora[$i]) { continue; }

            $x = $i % $L;
            $y = intdiv($i, $L);
            $c = imagecolorat($src, $x, $y);

            if (min(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF) < 140) { continue; }

            $fora[$i] = true;
            if ($x > 0)      { $pilha[] = $i - 1; }
            if ($x < $L - 1) { $pilha[] = $i + 1; }
            if ($y > 0)      { $pilha[] = $i - $L; }
            if ($y < $A - 1) { $pilha[] = $i + $L; }
        }

        $out = imagecreatetruecolor($L, $A);
        imagealphablending($out, false);
        imagesavealpha($out, true);

        for ($y = 0; $y < $A; $y++) {
            for ($x = 0; $x < $L; $x++) {
                $c = imagecolorat($src, $x, $y);
                $vermelho = ($c >> 16) & 0xFF;

                if (! $fora[$y * $L + $x]) {
                    imagesetpixel($out, $x, $y, imagecolorallocatealpha(
                        $out, $vermelho, ($c >> 8) & 0xFF, $c & 0xFF, 0));
                    continue;
                }

                // Quanto deste pixel ainda é desenho? 0 = branco puro.
                $cobertura = max(0.0, min(1.0, (255 - $vermelho) / 255));
                $alfa = (int) round(127 * (1 - $cobertura));
                imagesetpixel($out, $x, $y, imagecolorallocatealpha(
                    $out, $vermelho, ($c >> 8) & 0xFF, $c & 0xFF, $alfa));
            }
        }

        ob_start();
        imagepng($out, null, 9);
        $png = ob_get_clean();

        imagedestroy($src);
        imagedestroy($out);

        return $png;
    }
}
