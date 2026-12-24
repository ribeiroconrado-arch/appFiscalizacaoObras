<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** As edições do Dioprima já lidas (24/12/2026) — ver App\Services\RastreadorDoDioprima. */
return new class extends Migration
{
    public function up(): void
    {
        // Em tabela, e não no cache: toda publicação do sistema limpa o cache.
        Schema::create('dioprima_edicoes', function (Blueprint $t) {
            $t->unsignedInteger('codigo')->primary();  // o número do arquivo no site da prefeitura
            $t->string('titulo', 190);
            $t->string('url', 400);
            $t->string('erro', 190)->nullable();       // por que não deu para ler
            $t->timestamp('lida_em')->index();
        });

        Schema::table('leis_rastreadas', fn (Blueprint $t) => $t->string('url', 400)->nullable()->after('titulo'));
    }

    public function down(): void
    {
        DB::table('leis_rastreadas')->where('fonte', 'decreto')->delete();
        Schema::table('leis_rastreadas', fn (Blueprint $t) => $t->dropColumn('url'));
        Schema::dropIfExists('dioprima_edicoes');
    }
};
