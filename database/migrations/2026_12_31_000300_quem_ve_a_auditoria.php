<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quem abre a Auditoria é liberado um a um, e nem o administrador é por padrão.
 * O primeiro, por `php artisan auditoria:liberar`; os outros, no cadastro de
 * usuários, por quem já tem acesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->boolean('ve_auditoria')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('ve_auditoria'));
    }
};
