<?php

namespace App\Models;

use App\Cadastro\TipoDoLogradouro;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rua, pelo nome (em maiúsculas), e os bairros por onde ela passa — a
 * relação rua↔bairro do Posturas. Escolhida a rua, o formulário sugere os
 * bairros dela; com um só, preenche sozinho.
 */
class Logradouro extends Model
{
    protected $guarded = [];

    public function vinculos(): HasMany
    {
        return $this->hasMany(LogradouroBairro::class);
    }

    /** O nome como a tabela guarda: sem espaço sobrando, em maiúsculas. */
    public static function normalizar(?string $nome): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $nome)));
    }

    /**
     * A rua da lista que é ESTE endereço, em qualquer grafia ("avenida
     * amazonas" = "AV AMAZONAS"); sem o tipo, só se uma rua só tiver o nome.
     * Vem mais de uma quando a mesma está cadastrada duas vezes ("AV X" e
     * "AV. X"): é uma rua só, com os bairros das duas.
     *
     * @return \Illuminate\Support\Collection<int, self> a de grafia igual primeiro
     */
    public static function mesmaRua(?string $nome): \Illuminate\Support\Collection
    {
        $nome = self::normalizar($nome);
        $resto = TipoDoLogradouro::semTipo($nome);
        if ($resto === '') {
            return collect();
        }
        // A palavra mais longa traz os candidatos; quem decide é a chave.
        $palavra = collect(explode(' ', $resto))->sortByDesc(fn ($p) => mb_strlen($p))->first();
        $cands = static::with('vinculos')->where('nome', 'like', '%' . addcslashes($palavra, '%_\\') . '%')->get();
        $chave = TipoDoLogradouro::chaveDaRua($nome);
        $iguais = $cands->filter(fn (self $l) => TipoDoLogradouro::chaveDaRua($l->nome) === $chave);
        if ($iguais->isEmpty() && ! TipoDoLogradouro::temTipo($nome)) {
            $iguais = $cands->filter(fn (self $l) => TipoDoLogradouro::chaveDaRua(TipoDoLogradouro::semTipo($l->nome)) === $chave);
            if ($iguais->unique(fn (self $l) => TipoDoLogradouro::chaveDaRua($l->nome))->count() > 1) {
                return collect();   // "CUIABÁ": a rua ou a avenida? Quem sabe é a pessoa.
            }
        }

        return $iguais->sortBy(fn (self $l) => [$l->nome === $nome ? 0 : 1, -strlen($l->nome)])->values();
    }

    /** @return list<string> os bairros vinculados, em ordem alfabética */
    public function bairros(): array
    {
        return $this->vinculos()->orderBy('bairro')->pluck('bairro')->all();
    }
}
