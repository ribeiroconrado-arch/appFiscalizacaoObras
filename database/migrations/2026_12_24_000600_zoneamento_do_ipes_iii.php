<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O ZONEAMENTO DO JARDIM DOS IPÊS III (24/12/2026).
 *
 * Ficou fora da carga dos decretos porque a edição 3109 do Dioprima traz o
 * Decreto 2.570/2025 como imagem, e a leitura era pelo texto. A tabela do Anexo II
 * foi lida na própria página: 129 lotes em 15 quadras, todos ZR2, o mesmo total
 * que o Termo de Compromisso declara.
 */
return new class extends Migration
{
    private const NOME = 'Decreto 2.570/2025 (Jardim dos Ipês III), Dioprima 3109';

    public function up(): void
    {
        app(ZoneamentoDosLotes::class)->carregarLei(
            database_path('data/zoneamento-decretos/decreto-2570-2025.csv'), self::NOME, '2025-08-21');
    }

    public function down(): void
    {
        DB::table('zoneamento_leis')->where('nome', self::NOME)->delete();
    }
};
