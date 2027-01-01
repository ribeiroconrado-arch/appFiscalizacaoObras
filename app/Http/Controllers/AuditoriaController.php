<?php

namespace App\Http\Controllers;

use App\Services\Auditoria;
use App\Services\RegistroDeAcesso;
use App\Support\PlanilhaXlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A aba Auditoria de Parâmetros. Ver App\Services\Auditoria.
 *
 * ACESSO RESTRITO (31/12/2026): só quem foi liberado (User::podeVerAuditoria),
 * com a senha de novo, e tranca após 15 minutos sem uso.
 * Abertura, senha errada e tentativa de quem não pode ficam registradas.
 *
 *   POST /api/auditoria/abrir     confere a senha · /trancar encerra
 *   GET /api/auditoria            as ações (continua por `antes`) e as opções do filtro
 *   GET /api/auditoria/opcoes     só as quantidades, enquanto se escolhe o filtro
 *   GET /api/auditoria/detalhe    os registros de uma ação
 *   GET /auditoria/planilha       o filtro em .xlsx, uma linha por registro
 */
class AuditoriaController extends Controller
{
    /** Teto da planilha: o servidor é pequeno. Passou, a pessoa diminui o período. */
    public const TETO_PLANILHA = 20000;

    private const SESSAO = 'auditoria_aberta';
    private const MINUTOS = 15;
    private const TENTATIVAS = 5;

    private const FILTRO = [
        'quem' => ['nullable', 'regex:/^([up]:\d+|fora|sistema|excluido)$/'], 'onde' => ['nullable', 'string', 'max:60'], 'acao' => ['nullable', 'string', 'max:40'],
        'inscricao' => ['nullable', 'string', 'max:30'], 'busca' => ['nullable', 'string', 'max:120'],
        'de' => ['nullable', 'date_format:Y-m-d'], 'ate_dia' => ['nullable', 'date_format:Y-m-d'],
    ];

    public function __construct(private Auditoria $auditoria) {}

    /** Liberado E com a senha confirmada há pouco. Cada uso renova o prazo. */
    private function exigirAcesso(Request $r): void
    {
        $this->exigirLiberado($r);
        $s = $r->session()->get(self::SESSAO);
        abort_unless($s && $s['u'] === $r->user()->id && $s['ate'] > now()->getTimestamp(), 423, 'A Auditoria está trancada. Confirme a sua senha.');
        $this->renovar($r);
    }

    private function renovar(Request $r): void
    {
        $r->session()->put(self::SESSAO, ['u' => $r->user()->id, 'ate' => now()->addMinutes(self::MINUTOS)->getTimestamp()]);
    }

    private function exigirLiberado(Request $r): void
    {
        if ($r->user()->podeVerAuditoria()) {
            return;
        }
        if (Cache::add('auditoria-negada:' . $r->user()->id, 1, 60)) {
            RegistroDeAcesso::gravar('tentou abrir', RegistroDeAcesso::ACESSO, 'Tentou abrir a Auditoria sem ter acesso', $r->user());
        }
        abort(403, 'Você não tem acesso à Auditoria.');
    }

    /** POST /api/auditoria/abrir — a senha de novo, mesmo com a sessão aberta. */
    public function abrir(Request $r): JsonResponse
    {
        $this->exigirLiberado($r);
        $d = $r->validate(['senha' => ['required', 'string', 'max:255']]);
        self::conferirSenha($r, $d['senha'], 'ao abrir a Auditoria');
        $this->renovar($r);
        RegistroDeAcesso::gravar('abriu', RegistroDeAcesso::ACESSO, 'Abriu a Auditoria', $r->user());

        return response()->json(['minutos' => self::MINUTOS]);
    }

    /** A senha de quem está usando, com limite de erros. Também no liberar outra pessoa (ParametroController). */
    public static function conferirSenha(Request $r, string $senha, string $quando): void
    {
        $chave = 'auditoria-senha:' . $r->user()->id;
        if (RateLimiter::tooManyAttempts($chave, self::TENTATIVAS)) {
            abort(429, 'Muitas senhas erradas. Tente de novo em ' . max(1, (int) ceil(RateLimiter::availableIn($chave) / 60)) . ' minuto(s).');
        }
        if (! Hash::check($senha, $r->user()->password)) {
            RateLimiter::hit($chave, self::MINUTOS * 60);
            RegistroDeAcesso::gravar('errou a senha', RegistroDeAcesso::ACESSO, 'Senha errada ' . $quando, $r->user());
            abort(422, 'A sua senha está incorreta.');
        }
        RateLimiter::clear($chave);
    }

    /** POST /api/auditoria/trancar — ao sair da aba ou fechar a janela. */
    public function trancar(Request $r): JsonResponse
    {
        $r->session()->forget(self::SESSAO);

        return response()->json(['ok' => true]);
    }

    public function index(Request $r): JsonResponse
    {
        $this->exigirAcesso($r);
        $d = $r->validate(self::FILTRO + ['antes' => ['nullable', 'integer'], 'juntar' => ['nullable', 'boolean']]);
        $antes = isset($d['antes']) ? (int) $d['antes'] : null;

        return response()->json($this->auditoria->acoes($d, $antes, (bool) ($d['juntar'] ?? true))
            + ($antes ? [] : ['opcoes' => $this->auditoria->opcoes($d), 'teto' => self::TETO_PLANILHA]));
    }

    public function opcoes(Request $r): JsonResponse
    {
        $this->exigirAcesso($r);

        return response()->json($this->auditoria->opcoes($r->validate(self::FILTRO)));
    }

    public function detalhe(Request $r): JsonResponse
    {
        $this->exigirAcesso($r);
        $d = $r->validate(self::FILTRO + ['inicio' => ['required', 'integer'], 'fim' => ['required', 'integer']]);

        return response()->json($this->auditoria->detalhe($d, (int) $d['inicio'], (int) $d['fim']));
    }

    public function planilha(Request $r): Response
    {
        $this->exigirAcesso($r);
        $d = $r->validate(self::FILTRO);
        abort_if($this->auditoria->consulta($d)->count() > self::TETO_PLANILHA, 422, 'São registros demais para uma planilha. Diminua o período.');

        return response(PlanilhaXlsx::gerar('Auditoria', ['Data', 'Hora', 'Quem', 'Matrícula', 'O que fez', 'Onde', 'Inscrição', 'Bairro', 'Quadra', 'Lote',
            'Registro', 'Antes', 'Depois', 'Importação', 'Aparelho', 'Endereço de rede'], $this->auditoria->planilha($d, self::TETO_PLANILHA),
            [11, 7, 30, 11, 22, 24, 22, 28, 8, 8, 46, 40, 40, 11, 22, 18]), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="auditoria-' . now('America/Cuiaba')->format('Y-m-d') . '.xlsx"',
                'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            ]);
    }
}
