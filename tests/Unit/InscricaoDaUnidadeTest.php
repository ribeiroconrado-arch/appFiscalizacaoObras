<?php

namespace Tests\Unit;

use App\Support\InscricaoImobiliaria;
use PHPUnit\Framework\TestCase;

/** A unidade de fração "9A-002" é o lote 9, variação 002 — e não o lote 9002. */
class InscricaoDaUnidadeTest extends TestCase
{
    public function test_unidade_usa_o_numero_do_terreno(): void
    {
        $this->assertSame('010360180009002', InscricaoImobiliaria::montar('036', '18', '9A-002', 2));
        $this->assertSame('010060690001060', InscricaoImobiliaria::montar('6', '69', '1-060', 60));
    }

    public function test_final_que_nao_repete_a_variacao_continua_sendo_numero(): void
    {
        // Parque Industrial, "110-006" com variação 0: não é unidade de fração.
        $this->assertSame('110-006', InscricaoImobiliaria::numeroDoTerreno('110-006', 0));
        $this->assertSame('110-006', InscricaoImobiliaria::numeroDoTerreno('110-006', 7));
        $this->assertNull(InscricaoImobiliaria::montar('12', '1', '110-006', 0));
    }

    public function test_lote_comum_nao_muda(): void
    {
        $this->assertSame('010360180009001', InscricaoImobiliaria::montar('036', '18', '9A', 1));
        $this->assertSame('010360180009000', InscricaoImobiliaria::montar('036', '18', '0009', 0));
        $this->assertSame('9A', InscricaoImobiliaria::numeroDoTerreno('9A', 1));
        $this->assertSame('-002', InscricaoImobiliaria::numeroDoTerreno('-002', 2));
    }
}
