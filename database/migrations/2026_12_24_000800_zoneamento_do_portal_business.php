<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O ZONEAMENTO DO PORTAL BUSINESS (24/12/2026).
 *
 * O Decreto 2.556/2025 também saiu como imagem, na edição 3062 do Dioprima. A
 * tabela do Anexo II foi lida na própria página: 246 lotes em 11 quadras, o mesmo
 * total do Termo de Compromisso e do cadastro da prefeitura.
 */
return new class extends Migration
{
    private const NOME = 'Decreto 2.556/2025 (Portal Business), Dioprima 3062';

    public function up(): void
    {
        app(ZoneamentoDosLotes::class)->carregarLei(
            database_path('data/zoneamento-decretos/decreto-2556-2025.csv'), self::NOME, '2025-06-24');
    }

    public function down(): void
    {
        DB::table('zoneamento_leis')->where('nome', self::NOME)->delete();
    }
};
