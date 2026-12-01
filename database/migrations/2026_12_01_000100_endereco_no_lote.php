<?php

use App\Cadastro\EnderecosGravados;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O endereço do cadastro municipal gravado no lote — rua, número e bairro — e
 * a inscrição para a qual foi conferido. Ver App\Cadastro\EnderecosGravados.
 *
 * A primeira gravação é feita aqui; as seguintes, a cada carga do cadastro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lotes', function (Blueprint $t) {
            $t->string('endereco_logradouro', 180)->nullable()->after('inscricao_montada_em');
            $t->string('endereco_numero', 20)->nullable()->after('endereco_logradouro');
            $t->string('endereco_bairro', 160)->nullable()->after('endereco_numero');
            $t->char('endereco_inscricao', 15)->nullable()->after('endereco_bairro');
        });

        (new EnderecosGravados())->gravar();
    }

    public function down(): void
    {
        Schema::table('lotes', function (Blueprint $t) {
            $t->dropColumn(['endereco_logradouro', 'endereco_numero', 'endereco_bairro', 'endereco_inscricao']);
        });
    }
};
