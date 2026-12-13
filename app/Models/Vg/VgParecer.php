<?php

namespace App\Models\Vg;

use Illuminate\Database\Eloquent\Model;

/** Texto padrão de parecer (migração 2026_12_13_000100). A vistoria copia o texto, não o referencia. */
class VgParecer extends Model
{
    protected $table = 'vg_pareceres';
    protected $guarded = [];
}
