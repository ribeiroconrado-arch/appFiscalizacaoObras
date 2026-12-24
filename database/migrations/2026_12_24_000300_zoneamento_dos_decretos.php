<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O ZONEAMENTO DOS LOTEAMENTOS NOVOS (24/12/2026).
 *
 * O Anexo I da Lei 497/1998 não cita os loteamentos aprovados depois de 2021. A
 * Lei 1.962/2021 mandou pôr a zona de cada via no próprio decreto de aprovação
 * (Lei 498/1998, art. 22, II, "c"), e é de lá que estas vêm: um CSV por decreto,
 * lido do Dioprima e conferido lote a lote com o cadastro.
 *
 * Decreto que altera outro entra junto com o alterado; no mesmo lote vale o mais
 * novo. O 2.307/2023 (Belas Artes) ficou de fora: o 2.334/2023 o corrigiu "por
 * erro material".
 */
return new class extends Migration
{
    /** Número, data, loteamento e edição do Dioprima. */
    private const DECRETOS = [
        ['2130', '2021-10-20', 'Jardim Europa II', 2081],
        ['2131', '2021-10-26', 'Buritis Universitário I', 2088],
        ['2296', '2023-04-04', 'Jardim Europa III', 2482],
        ['2301', '2023-05-11', 'Jardim Poncho Verde III, 7ª ampliação', 2509],
        ['2327', '2023-07-28', 'Terraz Condomínio Clube', 2560],
        ['2334', '2023-08-16', 'Reserva Belas Artes', 2577],
        ['2337', '2023-08-18', 'Jardim Europa IV', 2580],
        ['2364', '2023-09-26', 'Jardim dos Ipês I', 2607],
        ['2427', '2024-02-15', 'Santa Felicidade III', 2710],
        ['2429', '2024-02-16', 'Jardim Luciana, 1ª ampliação', 2712],
        ['2446', '2024-04-05', 'Jardim Paraíso', 2748],
        ['2463', '2024-06-07', 'Jardim dos Ipês II', 2797],
        ['2471', '2024-07-08', 'Jardim Poncho Verde III, 8ª ampliação', 2817],
        ['2476', '2024-08-05', 'Belvedere II', 2835],
        ['2509', '2024-11-19', 'Jardim das Américas X', 2916],
        ['2534', '2025-01-28', 'Vertentes das Águas II', 2977],
        ['2558', '2025-06-30', 'Jardim dos Ipês IV', 3065],
        ['2572', '2025-09-03', 'Residencial Buritis VI', 3117],
        ['2660', '2026-03-25', 'Jardim Europa V', 3250],
        ['2681', '2026-06-01', 'Jardim dos Ipês II', 3298],
        ['2682', '2026-06-11', 'Jardim dos Ipês I', 3303],
        ['2683', '2026-06-11', 'Jardim dos Ipês IV', 3303],
    ];

    private static function nome(array $d): string
    {
        return sprintf('Decreto %s/%s (%s), Dioprima %d', number_format((int) $d[0], 0, '', '.'), substr($d[1], 0, 4), $d[2], $d[3]);
    }

    public function up(): void
    {
        foreach (self::DECRETOS as $d) {
            app(ZoneamentoDosLotes::class)->carregarLei(
                database_path(sprintf('data/zoneamento-decretos/decreto-%s-%s.csv', $d[0], substr($d[1], 0, 4))),
                self::nome($d),
                $d[1],
            );
        }
    }

    public function down(): void
    {
        DB::table('zoneamento_leis')->whereIn('nome', array_map(self::nome(...), self::DECRETOS))->delete();
    }
};
