<?php

namespace App\Models;

use App\Models\Concerns\RegistraAuditoria;
use Illuminate\Database\Eloquent\Model;

/**
 * O bairro do município — código do cadastro, nome oficial e o nome que o
 * desenho usa.
 *
 * São TRÊS coisas diferentes de propósito:
 *
 *   codigo         a identidade do bairro no cadastro da prefeitura
 *   nome_cadastro  como o cadastro o escreve ("JARDIM EUROPA IV")
 *   nome_gis       como o DWG o escreve ("Jardim Europa IV"), quando já foi
 *                  convertido — nulo enquanto não foi
 *
 * `nome_gis` é o que amarra ao lote: `lotes.bairro` guarda esse texto, e é por
 * ele que o sistema chega ao código do cadastro (ver CadastroCarregado).
 * Enquanto ele for nulo, o bairro existe para escolher no cadastro de lote,
 * mas nenhum lote está preso a ele.
 */
class CadastroBairro extends Model
{
    use RegistraAuditoria;

    protected $table = 'cadastro_bairros';

    protected $fillable = ['nome_gis', 'apelido', 'abreviacao', 'codigo', 'nome_cadastro', 'ato_aprovacao', 'data_aprovacao'];

    /**
     * O ato que aprovou o bairro ("Decreto 462/1996") e a data dele —
     * CALCULADOS desde 18/11/2026: o ato de aprovação mais antigo da lista de
     * atos (recalcularAprovacao). A lista inteira está em atos().
     */
    protected $casts = ['data_aprovacao' => 'date'];

    /** Os atos do bairro, em ordem de data (sem data por último). */
    public function atos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(BairroAto::class, 'cadastro_bairro_id')
            ->orderByRaw('data IS NULL')->orderBy('data')->orderBy('id');
    }

    /** O ato e a data do bairro passam a ser os da aprovação mais antiga (ou nada). */
    public function recalcularAprovacao(): void
    {
        $a = $this->atos()->where('tipo', 'aprovacao')->first();
        $this->forceFill(['ato_aprovacao' => $a?->ato, 'data_aprovacao' => $a?->data])->save();
    }

    /** Quantos lotes do desenho estão neste bairro. */
    public function lotesEmUso(): int
    {
        return $this->nome_gis
            ? Lote::where('bairro', $this->nome_gis)->count()
            : 0;
    }

    /**
     * Os nomes de bairro que um ENDEREÇO aceita (a rua↔bairro de Parâmetros e
     * o bairro da denúncia): o do cadastro, em maiúsculas, em ordem alfabética.
     *
     * @return list<string>
     */
    public static function nomesDeEndereco(): array
    {
        return static::whereNotNull('nome_cadastro')->pluck('nome_cadastro')
            ->map(fn ($n) => Logradouro::normalizar($n))->filter()->unique()->sort()->values()->all();
    }

    /**
     * O nome a mostrar: o do cadastro é o oficial; o do desenho socorre.
     *
     * Chama-se `rotulo` e não `nome` de propósito. `nome` é um dos nomes que o
     * Eloquent procura como ATRIBUTO — e, não achando coluna, tentou resolver
     * o método como relação e derrubou toda gravação com "must return a
     * relationship instance". Método público sem argumento e com nome de campo
     * é uma armadilha em qualquer modelo.
     */
    public function rotulo(): string
    {
        return $this->nome_cadastro ?: ($this->nome_gis ?: '(sem nome)');
    }

    /**
     * O que a trilha de auditoria mostra no lugar do id.
     *
     * Sem isto, a busca padrão do trait cairia em `codigo` e a linha diria
     * apenas "105" — que não identifica bairro nenhum para quem lê depois.
     */
    protected function descricaoAuditoria(): ?string
    {
        return trim($this->codigo . ' · ' . $this->rotulo());
    }
}
