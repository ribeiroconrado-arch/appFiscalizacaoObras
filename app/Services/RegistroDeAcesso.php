<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;

/**
 * Entradas, saídas, senhas erradas e downloads na tabela `auditoria`, ao lado
 * das alterações (RegistraAuditoria). Ficam UM ANO; as alterações, para sempre.
 *
 * Nunca derruba quem chamou: login e download valem mesmo se isto falhar.
 */
final class RegistroDeAcesso
{
    /** As "tabelas" destes registros, que não são tabelas do banco. */
    public const ACESSO = 'acesso';
    public const ARQUIVO = 'arquivo';

    /** @param array<string,mixed>|null $dados */
    public static function gravar(string $acao, string $onde, string $descricao, ?User $u, ?array $dados = null): void
    {
        try {
            DB::table('auditoria')->insert([
                'user_id' => $u?->id, 'usuario_nome' => $u?->name, 'matricula' => $u?->matricula,
                'acao' => $acao, 'tabela' => $onde, 'descricao' => mb_substr($descricao, 0, 200),
                'dados_novos' => $dados ? json_encode($dados, JSON_UNESCAPED_UNICODE) : null,
                'ip' => Request::ip(), 'dispositivo' => mb_substr((string) Request::userAgent(), 0, 255),
                'created_at' => now(),
            ]);
            self::apagarVencidos();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Senha errada. O que foi digitado só é guardado quando é mesmo a conta de
     * alguém: no campo da matrícula também se digita, por engano, a senha.
     */
    public static function senhaErrada(string $identificador, bool $bloqueou): void
    {
        $id = trim($identificador);
        $u = User::where(str_contains($id, '@') ? 'email' : 'matricula', $id)->first();
        $conta = $u ? "na conta de {$u->name}" . ($u->matricula ? " ({$u->matricula})" : '') . ($u->ativo ? '' : ', desativada') : 'numa conta que não existe';
        // Sem user_id: quem errou pode não ser o dono da conta.
        self::gravar($bloqueou ? 'foi bloqueado' : 'errou a senha', self::ACESSO,
            'Senha errada ' . $conta . ($bloqueou ? ': acesso bloqueado por 15 minutos' : ''), null);
    }

    /** Uma vez por dia, na primeira gravação: o que passou de um ano sai. */
    private static function apagarVencidos(): void
    {
        if (Cache::add('auditoria-vencidos', 1, now()->addDay())) {
            DB::table('auditoria')->whereIn('tabela', [self::ACESSO, self::ARQUIVO])
                ->where('created_at', '<', now()->subYear())->delete();
        }
    }
}
