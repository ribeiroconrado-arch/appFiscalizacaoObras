<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AS CONSULTAS DE CNPJ GUARDADAS INTEIRAS (13/12/2026): a resposta da
 * BrasilAPI como veio — atividades, sócios, natureza jurídica, porte, capital,
 * datas, regime tributário. Hoje a tela usa poucos campos; o resto fica à mão
 * para quando se decidir o que mostrar, sem consultar tudo de novo.
 *
 * Uma linha por CNPJ: consultar outra vez atualiza.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cnpj_consultas')) {
            return;
        }
        Schema::create('cnpj_consultas', function (Blueprint $t) {
            $t->id();
            $t->char('cnpj', 14)->unique();
            $t->json('dados');
            $t->dateTime('consultado_em');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cnpj_consultas');
    }
};
