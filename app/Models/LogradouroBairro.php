<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Um vínculo rua↔bairro. Ver Logradouro. */
class LogradouroBairro extends Model
{
    protected $table = 'logradouro_bairros';

    protected $guarded = [];

    public function logradouro(): BelongsTo
    {
        return $this->belongsTo(Logradouro::class);
    }

    /** O bairro mudou de nome no cadastro: as ruas dele acompanham. @return int ligações trocadas */
    public static function renomear(?string $de, ?string $para): int
    {
        [$de, $para] = [Logradouro::normalizar($de), Logradouro::normalizar($para)];
        // Outro bairro ainda com o nome velho: as ligações podem ser dele.
        if ($de === '' || $para === '' || $de === $para || in_array($de, CadastroBairro::nomesDeEndereco(), true)) {
            return 0;
        }
        // Comparado em PHP: para o banco "UNIVERSITARIO" e "UNIVERSITÁRIO" são
        // iguais, e a troca só de acento pareceria ligação repetida.
        $doNovo = static::where('bairro', $para)->get()->where('bairro', $para)->pluck('logradouro_id');
        $doVelho = static::where('bairro', $de)->get()->where('bairro', $de);
        foreach ($doVelho as $v) {
            // A rua já ligada ao nome novo só perde o velho (o par é único).
            $doNovo->contains($v->logradouro_id) ? $v->delete() : $v->update(['bairro' => $para]);
        }

        return $doVelho->count();
    }
}
