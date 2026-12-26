<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;

/**
 * GREENVILLE E A QUADRA 75 DO BELVEDERE NO ANEXO I (25/12/2026).
 *
 * Os dois já estavam na lei e não casavam com o cadastro:
 *  - "Desmembramento Greenville", quadra 1, todos ZR2: no cadastro é a quadra
 *    501 da Primavera II, inscrições 0001.001 a 0001.023, com GREENVILLE no
 *    complemento. Os demais lotes da 501 não são dele e seguem sem zona.
 *  - Belvedere, quadra 75, "5 (único)", ZC2: a quadra tem um lote só, que no
 *    cadastro é o 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ZoneamentoDosLotes::class)->carregarLei(
            database_path('data/zoneamento-lei-497-1998.csv'),
            'Lei 497/1998, Anexo I (redação da Lei 2.393/2025)',
            '2025-10-10',
            'Texto da lei consolidado até 26/10/2026.',
        );
    }

    public function down(): void
    {
        // A base volta com o CSV anterior; não há o que desfazer na tabela.
    }
};
