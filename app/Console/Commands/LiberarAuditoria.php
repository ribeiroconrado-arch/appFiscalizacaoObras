<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Libera (ou retira) a Auditoria de uma pessoa, no servidor. Serve para o
 * PRIMEIRO acesso: depois, quem já tem libera os outros no cadastro de usuários.
 */
class LiberarAuditoria extends Command
{
    protected $signature = 'auditoria:liberar {matricula? : matrícula da pessoa; vazio mostra quem tem acesso} {--retirar : tira o acesso}';
    protected $description = 'Diz quem pode abrir a Auditoria';

    public function handle(): int
    {
        if ($m = $this->argument('matricula')) {
            $u = User::where('matricula', $m)->first();
            if (! $u) {
                $this->error('Nenhum usuário com esta matrícula.');

                return self::FAILURE;
            }
            if (! $this->option('retirar') && (! $u->ativo || $u->isExterno())) {
                $this->error('Só quem está ativo e é da prefeitura pode ser liberado.');

                return self::FAILURE;
            }
            // Pelo modelo: a própria liberação fica na trilha.
            $u->forceFill(['ve_auditoria' => ! $this->option('retirar')])->save();
        }
        $quem = User::where('ve_auditoria', true)->get()->filter->podeVerAuditoria();
        $this->info($quem->isEmpty() ? 'Ninguém tem acesso à Auditoria.' : 'Têm acesso à Auditoria: ' . $quem->pluck('matricula')->implode(', '));

        return self::SUCCESS;
    }
}
