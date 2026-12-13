<?php

namespace App\Http\Controllers;

use App\Models\CnpjConsulta;
use App\Support\Cnpj;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

/**
 * Consulta de CNPJ para preencher os formulários — o mesmo recurso do AppPOSTURAS.
 *
 * Lá o navegador chama a BrasilAPI direto. Aqui quem chama é o SERVIDOR: a
 * política de segurança das páginas (CabecalhosDeSeguranca) não deixa o
 * navegador falar com outro domínio, e abrir essa exceção por causa de um
 * campo seria afrouxar a página inteira.
 *
 * A resposta fica guardada INTEIRA (CnpjConsulta). Consulta de menos de um dia
 * não vai lá fora de novo; e, com a BrasilAPI fora do ar, a guardada serve,
 * com a data dela.
 *
 * Só CNPJ. CPF não tem consulta pública — e nem deveria ter.
 */
class CnpjController extends Controller
{
    /** GET /api/cnpj/{cnpj} */
    public function mostrar(string $cnpj): JsonResponse
    {
        $digitos = preg_replace('/\D/', '', $cnpj);
        if (! Cnpj::valido($digitos)) {
            return response()->json(['message' => 'CNPJ inválido.'], 422);
        }

        $guardada = CnpjConsulta::where('cnpj', $digitos)->first();
        if ($guardada && $guardada->consultado_em->gt(now()->subDay())) {
            return response()->json($guardada->paraFormulario());
        }

        try {
            $r = Http::timeout(8)->acceptJson()->get('https://brasilapi.com.br/api/cnpj/v1/' . $digitos);
            $status = $r->status();
        } catch (\Throwable) {
            $status = 0;
        }

        if ($status === 200 && is_array($r->json()) && $r->json('razao_social')) {
            $c = CnpjConsulta::updateOrCreate(['cnpj' => $digitos], ['dados' => $r->json(), 'consultado_em' => now()]);

            return response()->json($c->paraFormulario());
        }
        if ($status === 404) {
            return response()->json(['message' => 'CNPJ não encontrado na Receita. Preencha manualmente.'], 404);
        }
        if ($guardada) {
            return response()->json($guardada->paraFormulario() + ['antiga' => true]);
        }

        return $status === 429
            ? response()->json(['message' => 'Muitas consultas de CNPJ em pouco tempo. Aguarde um minuto ou preencha manualmente.'], 429)
            : response()->json(['message' => 'A consulta de CNPJ está fora do ar. Preencha manualmente.'], 503);
    }
}
