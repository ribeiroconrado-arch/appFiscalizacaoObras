<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O ZONEAMENTO DE CADA IMÓVEL (24/12/2026) — ver App\Services\ZoneamentoDosLotes.
 *
 *  - zoneamento_leis:    cada lei que diz a zona de quadras e lotes;
 *  - zoneamento_regras:  o que a lei diz, um lote por linha (lote nulo = a
 *                        quadra inteira; quadra "*" = o bairro inteiro);
 *  - lote_zoneamentos:   a zona informada à mão para um lote; quando existe,
 *                        vale no lugar da lei.
 *
 * O lote não recebe cópia do que está na lei: a zona é lida dela. Assim lote
 * importado, desmembrado ou unificado depois já nasce com o zoneamento.
 *
 * `lote_atos.data_do_ato`: quando a unificação aconteceu de fato. `created_at`
 * é só o dia em que ela foi lançada no sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zoneamento_leis', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 160)->unique();
            $t->date('data');                         // a mais nova vence no mesmo lote
            $t->string('ressalva', 255)->nullable();  // aparece na ficha
            $t->timestamps();
        });

        Schema::create('zoneamento_regras', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lei_id')->constrained('zoneamento_leis')->cascadeOnDelete();
            $t->unsignedSmallInteger('codigo_bairro');
            $t->string('quadra', 20);
            $t->string('lote', 20)->nullable();
            $t->string('zona', 30);
            $t->string('condicao', 160)->nullable();
            $t->index(['codigo_bairro', 'quadra', 'lote'], 'idx_zoneamento_regra');
        });

        Schema::create('lote_zoneamentos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lote_id')->constrained('lotes')->cascadeOnDelete();
            $t->string('zona', 30);
            $t->string('fundamento', 200);
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['lote_id', 'zona']);
        });

        Schema::table('lote_atos', function (Blueprint $t) {
            $t->date('data_do_ato')->nullable()->after('tipo');
        });

        app(ZoneamentoDosLotes::class)->carregarLei(
            database_path('data/zoneamento-lei-497-1998.csv'),
            'Lei 497/1998, Anexo I (redação da Lei 2.393/2025)',
            '2025-10-10',
            'Texto da lei consolidado até 26/10/2026.',
        );
    }

    public function down(): void
    {
        Schema::table('lote_atos', fn (Blueprint $t) => $t->dropColumn('data_do_ato'));
        Schema::dropIfExists('lote_zoneamentos');
        Schema::dropIfExists('zoneamento_regras');
        Schema::dropIfExists('zoneamento_leis');
    }
};
