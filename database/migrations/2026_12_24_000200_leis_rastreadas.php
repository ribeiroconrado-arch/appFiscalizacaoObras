<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** O que o rastreador já viu na Câmara (24/12/2026) — ver App\Services\RastreadorDeLeis. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leis_rastreadas', function (Blueprint $t) {
            $t->id();
            $t->string('fonte', 10);                   // norma | projeto
            $t->unsignedInteger('sapl_id');
            $t->string('titulo', 200);
            $t->date('data')->nullable();
            $t->text('ementa');
            $t->string('motivo', 80);
            $t->char('assinatura', 40);                // muda quando a Câmara corrige o registro
            $t->string('situacao', 12);                // nova | corrigida | historico (sem aviso)
            $t->timestamp('avisada_em')->nullable()->index();
            $t->timestamps();
            $t->unique(['fonte', 'sapl_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leis_rastreadas');
    }
};
