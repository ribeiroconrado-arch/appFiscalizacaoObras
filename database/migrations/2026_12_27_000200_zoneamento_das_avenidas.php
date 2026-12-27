<?php

use App\Services\ZoneamentoDosLotes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A ZONA DADA PELA AVENIDA (27/12/2026).
 *
 * Duas leis mudaram o Mapa B02 da Lei 1.000/2007 por avenida, sem citar lote:
 *   Lei 1.443/2014: Santo Antônio (I), Piracicaba (V), Nova Esperança (VI) e
 *     Paraná entre Alagoas e Rio de Janeiro, ZC1 → ZS1 (VIII);
 *   Lei 1.399/2013: Dom Sebastião Figueiredo no Jardim das Américas (I) e Minas
 *     Gerais entre a MT-130 e a Paulo Cezar Pereira Aranda (II).
 *
 * Só entram os 16 lotes com frente para o trecho, que o Anexo I atual não cita
 * e cujos vizinhos na mesma avenida têm nele a MESMA zona. Onde o Anexo I já
 * diz outra (Paraná entre Cuiabá e Santo Ângelo; Porto Alegre), a lei antiga
 * foi superada e nada é gravado.
 */
return new class extends Migration
{
    private const RESSALVA = 'Zona dada à avenida no Mapa B02, antes da revisão do Plano Diretor (Lei 1.656/2016); o Anexo I atual não cita o lote.';

    private const LEIS = [
        ['lei-1443-2014.csv', 'Lei 1.443/2014 (zona por avenida), Dioprima 554', '2014-05-27'],
        ['lei-1399-2013.csv', 'Lei 1.399/2013 (zona por avenida), Dioprima 480', '2013-12-13'],
    ];

    public function up(): void
    {
        foreach (self::LEIS as [$arquivo, $nome, $data]) {
            app(ZoneamentoDosLotes::class)->carregarLei(database_path("data/zoneamento-leis/{$arquivo}"), $nome, $data, self::RESSALVA);
        }
    }

    public function down(): void
    {
        DB::table('zoneamento_leis')->whereIn('nome', array_column(self::LEIS, 1))->delete();
    }
};
