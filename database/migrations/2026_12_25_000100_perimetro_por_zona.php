<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZONA URBANA DESLOCADA: o núcleo urbano longe da cidade, com perímetro e lei
 * próprios (Lei 1.000/2007, arts. 69 a 76: Vila União, Comunidade Carazinho,
 * Comunidade Massapé e Vila Carolina).
 *
 *   zona   nula = a zona urbana principal (a sede); preenchida = o nome da
 *          zona deslocada. Cada zona tem o seu rascunho, o seu vigente e os
 *          seus anteriores: publicar uma não encerra a outra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perimetros_urbanos', function (Blueprint $t) {
            $t->string('zona', 80)->nullable()->after('situacao');
        });
    }

    public function down(): void
    {
        Schema::table('perimetros_urbanos', function (Blueprint $t) {
            $t->dropColumn('zona');
        });
    }
};
