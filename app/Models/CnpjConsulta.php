<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A resposta inteira da BrasilAPI para um CNPJ (migração 2026_12_13_000200). */
class CnpjConsulta extends Model
{
    protected $table = 'cnpj_consultas';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['dados' => 'array', 'consultado_em' => 'datetime'];
    }

    /** Só o que os formulários preenchem hoje. */
    public function paraFormulario(): array
    {
        $d = $this->dados;
        $txt = fn (string $k) => trim((string) ($d[$k] ?? '')) ?: null;

        return [
            'nome'          => $txt('razao_social'),
            'nome_fantasia' => $txt('nome_fantasia'),
            'situacao'      => $txt('descricao_situacao_cadastral'),
            'logradouro'    => trim(($d['descricao_tipo_de_logradouro'] ?? '') . ' ' . ($d['logradouro'] ?? '')) ?: null,
            'numero'        => $txt('numero'),
            'complemento'   => $txt('complemento'),
            'bairro'        => $txt('bairro'),
            'cidade'        => $txt('municipio'),
            'uf'            => $txt('uf'),
            'cep'           => preg_replace('/\D/', '', (string) ($d['cep'] ?? '')) ?: null,
            'telefone'      => preg_replace('/\D/', '', (string) ($d['ddd_telefone_1'] ?? '')) ?: null,
            'email'         => ($e = $txt('email')) ? mb_strtolower($e) : null,
            'consultado_em' => $this->consultado_em?->copy()->setTimezone('America/Cuiaba')->format('d/m/Y'),
        ];
    }
}
