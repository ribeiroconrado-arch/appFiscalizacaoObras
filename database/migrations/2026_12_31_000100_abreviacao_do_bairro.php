<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A ABREVIAÇÃO do bairro ("Pva. II", "Castel. IV"), para o mapa afastado.
 *
 * Com a cidade inteira na tela, os nomes caíam uns por cima dos outros. O
 * apelido não serve para isto: ele também aparece com o mapa perto e nas
 * linhas curtas. A lista foi aprovada em 31/12/2026, pelo código da prefeitura.
 */
return new class extends Migration
{
    private const ABREVIACOES = [
        '1' => 'Pva. I', '2' => 'Pva. II', '3' => 'Castel. I', '4' => 'Castel. II', '5' => 'Riva I',
        '6' => 'Eldorado', '7' => 'Tancredo', '8' => 'Ch. N. Esper.', '9' => 'Cond. Pva.', '10' => 'Cond. Castel.',
        '11' => 'Pioneiro', '12' => 'Pq. Indl.', '13' => 'Cid. Jardim', '14' => 'Serrano', '15' => 'Jayme C.',
        '16' => 'Pva. III', '17' => 'Castel. III', '18' => 'Castel. IV', '19' => 'S. Flores', '20' => 'Gnoato',
        '21' => 'S. José', '22' => 'Planalto', '23' => 'V. Grande', '24' => 'V. Popular', '25' => 'S. Cristóvão',
        '26' => 'Sta. Clara I', '27' => 'Riva II', '28' => 'Tuiuiú', '29' => 'Dist. Ind. I', '30' => 'P. Verde I',
        '31' => 'Castel. V', '32' => 'Pva. IV', '33' => 'Progr. I', '34' => 'Univ. I', '35' => 'Progr. II',
        '36' => 'Cristo Rei', '37' => 'Lot. Vitória', '38' => 'Ch. Fontana', '39' => 'Cond. Vitória', '40' => 'B. Vista',
        '41' => 'Firenzze', '42' => 'Dist. Ind. II', '43' => 'Maringá', '44' => 'Luciana I', '45' => 'Veneza',
        '46' => 'Itália', '47' => 'P. Verde II', '48' => 'Milano', '49' => 'Castel. VI', '50' => 'Univ. II',
        '51' => 'Esperança', '52' => 'Ch. Sossego', '53' => 'Sta. Clara II', '54' => 'Amér. I', '55' => 'V. Romana',
        '56' => 'Amér. II', '57' => 'Amér. III', '58' => 'Amér. IV', '59' => 'Ch. Perím.', '60' => 'Buritis I',
        '61' => 'P. Verde III', '62' => 'Luciana II', '63' => 'Buritis II', '64' => 'P. Seguro', '65' => 'Pq. Águas',
        '66' => 'Pe. Onesto', '67' => 'Buritis III', '68' => 'Atl. Sul', '69' => 'V. Padova', '70' => 'V. Veneto',
        '71' => 'Guterres', '72' => 'Belved. I', '73' => 'Buritis II Exp.', '74' => 'Imperial A', '75' => 'Imperial B',
        '76' => 'Imperial C', '77' => 'Três Amér.', '78' => 'Jd. Vitória II', '79' => 'Z. Rural', '80' => 'N. Progr.',
        '81' => 'Florença', '82' => 'Amér. V', '83' => 'Amér. VI', '84' => 'Amér. VII', '85' => 'Vert. Águas I',
        '86' => 'Buritis IV', '87' => 'Dist. Ind. IV', '88' => 'Amér. VIII', '89' => 'Res. Mata', '90' => 'Buritis V',
        '91' => 'Sta. Fel. I', '92' => 'Europa I', '93' => 'Califórnia', '94' => 'Amér. IX', '95' => 'FS',
        '96' => 'Europa II', '97' => 'Bur. Univ. I', '98' => 'Sta. Fel. II', '99' => 'B. Artes', '100' => 'Europa III',
        '101' => 'MT-130', '102' => 'Splendore', '103' => 'Longpin', '104' => 'Sta. Clara III', '105' => 'Europa IV',
        '106' => 'Bur. Univ. II', '107' => 'Terraz', '108' => 'Ipês I', '109' => 'V. Gramado', '110' => 'Luciana Ampl.',
        '111' => 'Paraíso', '112' => 'Ipê Fl. 01', '113' => 'V. União', '114' => 'Amér. X', '115' => 'Ipês II',
        '116' => 'Belved. II', '117' => 'Sta. Fel. III', '118' => 'Vert. Águas II', '119' => 'Ipê Fl. 02', '120' => 'Ipê Fl. 03',
        '121' => 'Ipês IV', '122' => 'P. Business', '123' => 'Canaã', '124' => 'Buritis VI', '125' => 'Ipês III',
        '126' => 'Europa V', '127' => 'Rio Fortuna',
    ];

    public function up(): void
    {
        Schema::table('cadastro_bairros', function (Blueprint $t) {
            $t->string('abreviacao', 24)->nullable()->after('apelido');
        });

        foreach (self::ABREVIACOES as $codigo => $abreviacao) {
            DB::table('cadastro_bairros')->where('codigo', (string) $codigo)->update(['abreviacao' => $abreviacao]);
        }
    }

    public function down(): void
    {
        Schema::table('cadastro_bairros', fn (Blueprint $t) => $t->dropColumn('abreviacao'));
    }
};
