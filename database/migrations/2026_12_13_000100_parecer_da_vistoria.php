<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O PARECER DA VISTORIA (13/12/2026):
 *
 *   vg_vistorias.parecer   o texto que acompanha o resultado, escrito pelo
 *                          fiscal ou partindo de um texto padrão;
 *   vg_pareceres           os textos padrão, por módulo, que o administrador
 *                          cadastra. A vistoria COPIA o texto: mudar ou
 *                          excluir o padrão não mexe em parecer já dado.
 *
 * Com has…: a migração roda de novo sem erro se já tiver ido a algum banco.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vg_vistorias', 'parecer')) {
            Schema::table('vg_vistorias', fn (Blueprint $t) => $t->text('parecer')->nullable()->after('conclusao'));
        }
        if (! Schema::hasTable('vg_pareceres')) {
            Schema::create('vg_pareceres', function (Blueprint $t) {
                $t->id();
                $t->string('modulo', 20)->index();
                $t->string('titulo', 120);
                // O resultado a que se aplica; nulo, serve a qualquer um.
                $t->string('resultado', 120)->nullable();
                $t->text('texto');
                $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vg_pareceres');
        if (Schema::hasColumn('vg_vistorias', 'parecer')) {
            Schema::table('vg_vistorias', fn (Blueprint $t) => $t->dropColumn('parecer'));
        }
    }
};
