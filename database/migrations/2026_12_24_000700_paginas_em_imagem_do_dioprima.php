<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * As páginas do Dioprima publicadas como imagem (24/12/2026) — ver
 * App\Services\RastreadorDoDioprima. Ficam aqui só até a edição ser lida
 * inteira: há edição com mais de 200 delas, e cada uma leva uns 15 segundos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dioprima_paginas', function (Blueprint $t) {
            $t->unsignedInteger('codigo');                       // dioprima_edicoes
            $t->unsignedSmallInteger('pagina');
            $t->unsignedTinyInteger('tentativas')->default(0);   // página que derruba a leitura não trava a fila
            $t->mediumText('texto')->nullable();                 // nulo = falta ler; vazio = não deu
            $t->primary(['codigo', 'pagina']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dioprima_paginas');
    }
};
