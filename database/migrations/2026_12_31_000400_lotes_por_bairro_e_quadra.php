<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lista de bairros e quadras do "Aplicar zoneamento" sai só do índice: sem
 * ele, o servidor lia os 57 mil lotes um a um (cerca de 3 segundos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lotes', fn (Blueprint $t) => $t->index(['situacao', 'terreno_id', 'bairro', 'quadra', 'em_revisao'], 'idx_lotes_bairro_quadra'));
    }

    public function down(): void
    {
        Schema::table('lotes', fn (Blueprint $t) => $t->dropIndex('idx_lotes_bairro_quadra'));
    }
};
