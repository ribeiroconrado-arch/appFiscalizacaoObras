<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;

/**
 * O LAGO MUNICIPAL NO ANEXO I (27/12/2026).
 *
 * A lei dá OUC ao "Lago Municipal", lote único, numa seção sem quadra. No
 * cadastro ele é a quadra 491, lote 1, do Parque das Águas, com LAGO no
 * complemento e frente para a Avenida dos Lagos. A praça do lago (483) e a área
 * acima dele (481) são outros lotes, que a lei não cita, e seguem sem zona.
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
