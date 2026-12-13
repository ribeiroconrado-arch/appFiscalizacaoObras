<?php

namespace Tests\Unit;

use App\Rules\TelefoneOuEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** O contato do requerente: telefone com DDD ou e-mail. */
class TelefoneOuEmailTest extends TestCase
{
    #[DataProvider('casos')]
    public function test_aceita_telefone_com_ddd_ou_email(string $valor, bool $vale): void
    {
        $erro = null;
        (new TelefoneOuEmail)->validate('contato', $valor, function ($m) use (&$erro) { $erro = $m; });
        $this->assertSame($vale, $erro === null, $valor);
    }

    public static function casos(): array
    {
        return [
            ['', true], ['(66) 3498-1234', true], ['66999991234', true], ['nome@exemplo.com.br', true],
            ['3498-1234', false], ['(66) 89999-1234', false], ['(06) 3498-1234', false], ['nome@exemplo', false], ['falar com a Ana', false],
        ];
    }
}
