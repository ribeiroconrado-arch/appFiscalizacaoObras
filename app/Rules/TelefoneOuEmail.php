<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Um contato: telefone com DDD (10 ou 11 dígitos) ou e-mail. A mesma regra da tela (ui.js › erroDeContato). */
class TelefoneOuEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $v = trim((string) $value);
        if ($v === '') {
            return;
        }
        if (str_contains($v, '@')) {
            if (! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $fail('E-mail incorreto.');
            }

            return;
        }
        $n = preg_replace('/\D/', '', $v);
        if (preg_match('/[^\d\s()+.-]/', $v) || ! preg_match('/^[1-9][1-9](\d{8}|9\d{8})$/', $n)) {
            $fail('Telefone incorreto: informe o DDD e o número.');
        }
    }
}
