<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O rastreador passa a acompanhar também as leis da aba Legislação. `motivo`
 * fica só com o que é de zoneamento: o de cada módulo sai na leitura
 * (App\Services\LeisAcompanhadas), porque muda com as leis cadastradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leis_rastreadas', fn (Blueprint $t) => $t->string('motivo', 80)->nullable()->change());
    }

    public function down(): void
    {
        DB::table('leis_rastreadas')->whereNull('motivo')->delete();
        Schema::table('leis_rastreadas', fn (Blueprint $t) => $t->string('motivo', 80)->nullable(false)->change());
    }
};
