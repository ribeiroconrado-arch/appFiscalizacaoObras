<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A tela de Auditoria (Parâmetros) abre pelo período: a data passa a ter índice próprio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auditoria', fn (Blueprint $t) => $t->index('created_at'));
    }

    public function down(): void
    {
        Schema::table('auditoria', fn (Blueprint $t) => $t->dropIndex(['created_at']));
    }
};
