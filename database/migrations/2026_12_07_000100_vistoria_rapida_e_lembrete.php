<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VISTORIA RÁPIDA E LEMBRETE DE VOLTAR NA GUIADA (07/12/2026) — o que a
 * vistoria antiga tinha e a guiada ainda não:
 *
 *   vg_vistorias.rapida                  a ronda de rotina: o roteiro do modelo
 *                                        fica sem resposta; valem as fotos, os
 *                                        itens livres e a conclusão;
 *   sinalizacoes.vg_vistoria_origem_id   o lembrete de voltar que a vistoria
 *                                        deixou (a antiga usa vistoria_origem_id).
 *
 * Com hasColumn: a migração roda de novo sem erro se já tiver ido a algum banco.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vg_vistorias', 'rapida')) {
            Schema::table('vg_vistorias', function (Blueprint $t) {
                $t->boolean('rapida')->default(false)->after('estado');
            });
        }
        if (! Schema::hasColumn('sinalizacoes', 'vg_vistoria_origem_id')) {
            Schema::table('sinalizacoes', function (Blueprint $t) {
                $t->foreignId('vg_vistoria_origem_id')->nullable()->after('vistoria_origem_id')
                    ->constrained('vg_vistorias')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sinalizacoes', 'vg_vistoria_origem_id')) {
            Schema::table('sinalizacoes', function (Blueprint $t) {
                $t->dropConstrainedForeignId('vg_vistoria_origem_id');
            });
        }
        if (Schema::hasColumn('vg_vistorias', 'rapida')) {
            Schema::table('vg_vistorias', fn (Blueprint $t) => $t->dropColumn('rapida'));
        }
    }
};
