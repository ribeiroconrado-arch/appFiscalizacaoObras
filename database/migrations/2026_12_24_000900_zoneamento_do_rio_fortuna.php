<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O ZONEAMENTO DO RIO FORTUNA (24/12/2026).
 *
 * Anexo II do Decreto 2.625/2025, que aprovou o loteamento: 48 lotes em 3
 * quadras, o mesmo total e as mesmas ruas do cadastro da prefeitura.
 */
return new class extends Migration
{
    private const NOME = 'Decreto 2.625/2025 (Rio Fortuna), Dioprima 3193';

    public function up(): void
    {
        app(ZoneamentoDosLotes::class)->carregarLei(
            database_path('data/zoneamento-decretos/decreto-2625-2025.csv'), self::NOME, '2025-12-29');
    }

    public function down(): void
    {
        DB::table('zoneamento_leis')->where('nome', self::NOME)->delete();
    }
};
