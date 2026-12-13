<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AS RUAS LIGADAS AO NOME VELHO DO BAIRRO (13/12/2026).
 *
 * A relação rua↔bairro guarda o NOME. Sete bairros têm hoje, na aba Bairros,
 * um nome diferente do que veio do Posturas, e as ruas deles ficaram presas
 * ao antigo (76 ligações em 13/12/2026) — a denúncia sugeria um bairro que o
 * servidor recusava. Daqui em diante a renomeação leva as ruas junto
 * (LogradouroBairro::renomear).
 *
 * O bairro é achado pelo CÓDIGO e conferido por uma palavra do nome: onde o
 * código não existe, ou é outro bairro, nada muda.
 */
return new class extends Migration
{
    /** nome velho => [código do cadastro, palavra que o nome atual tem de ter] */
    private const TROCAS = [
        'RESID. BURITIS PVA. V'                    => ['90', 'BURITIS PRIMAVERA V '],
        'JOSE ALENCAR G. DA SILVA (DISTRITO INDUS' => ['42', 'ALENCAR'],
        'JARDIM LUCIANA'                           => ['44', 'LUCIANA'],
        'LOT. FECHADO RESERVA DA MATA'             => ['89', 'RESERVA DA MATA'],
        'LOT. JARDIM. LUCIANA 1º AMPLIAÇÃO'        => ['110', 'LUCIANA 1'],
        'DISTRITO INDUSTRIAL IV - ADEVINO CASTELL' => ['87', 'CASTELLI'],
        'JARDIM UNIVERSITARIO II'                  => ['50', 'UNIVERSIT'],
    ];

    public function up(): void
    {
        $bairros = DB::table('cadastro_bairros')->whereNotNull('nome_cadastro')->get(['codigo', 'nome_cadastro'])
            ->mapWithKeys(fn ($b) => [ltrim(trim((string) $b->codigo), '0') => $this->normal($b->nome_cadastro)]);

        foreach (self::TROCAS as $velho => [$codigo, $palavra]) {
            $novo = $bairros[$codigo] ?? null;
            // Ainda há bairro com o nome velho: a ligação está certa.
            if ($novo === null || ! str_contains($novo . ' ', $palavra) || $bairros->contains($velho)) {
                continue;
            }
            $jaTem = DB::table('logradouro_bairros')->where('bairro', $novo)->pluck('logradouro_id');
            DB::table('logradouro_bairros')->where('bairro', $velho)->whereIn('logradouro_id', $jaTem)->delete();
            DB::table('logradouro_bairros')->where('bairro', $velho)->update(['bairro' => $novo, 'updated_at' => now()]);
        }
    }

    /** Sem volta: o nome velho não existe mais no cadastro. */
    public function down(): void {}

    private function normal(string $s): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($s)));
    }
};
