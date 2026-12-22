<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ERROS DO CADASTRO — a segunda aba da conferência do bairro: o que parece
 * errado no próprio cadastro da prefeitura, com a prioridade e o andamento
 * até o tributário corrigir (ver App\Services\PendenciasDoCadastro).
 *
 * Uma linha por inscrição, a do problema mais forte. Nada é apagado: o caso
 * corrigido fica, com a data e o histórico do que passou por ele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cadastro_pendencias', function (Blueprint $t) {
            $t->id();
            $t->char('inscricao', 15)->unique();               // só dígitos
            $t->string('nome_bairro', 160)->nullable();        // o nome no cadastro
            $t->string('tipo', 30);
            $t->unsignedTinyInteger('prioridade');             // 1 alta, 2 média, 3 baixa
            $t->string('origem', 10)->default('regra');        // regra | curador
            $t->string('motivo', 400);
            $t->string('conferir', 200)->nullable();
            $t->json('dados')->nullable();                     // áreas, medidas e endereço, para a lista e a planilha
            $t->char('assinatura', 40);                        // muda quando o cadastro muda
            $t->string('situacao', 10)->default('aberta');     // aberta | enviada | certa | corrigida
            $t->string('situacao_motivo', 500)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('situacao_em')->nullable();
            $t->json('historico')->nullable();
            $t->timestamps();
            $t->index(['situacao', 'prioridade']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cadastro_pendencias');
    }
};
