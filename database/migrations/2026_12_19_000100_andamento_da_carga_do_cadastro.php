<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O ANDAMENTO DA GRAVAÇÃO da carga do cadastro, para a barra de progresso
 * da tela: imóveis já gravados e o total a gravar. A carga das medidas dos
 * lotes (18/12/2026) gravou 53 mil imóveis em 7 minutos com a tela parada em
 * "linhas lidas" — e pareceu que tinha falhado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cadastro_cargas', function (Blueprint $t) {
            $t->unsignedInteger('a_gravar')->nullable()->after('linhas_lidas');
            $t->unsignedInteger('gravados')->nullable()->after('a_gravar');
        });
    }

    public function down(): void
    {
        Schema::table('cadastro_cargas', function (Blueprint $t) {
            $t->dropColumn(['a_gravar', 'gravados']);
        });
    }
};
