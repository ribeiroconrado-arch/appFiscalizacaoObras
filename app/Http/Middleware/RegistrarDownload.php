<?php

namespace App\Http\Middleware;

use App\Services\RegistroDeAcesso;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anota na Auditoria o arquivo que saiu do sistema: `baixado:PDF do documento`.
 * Guarda qual arquivo e o filtro usado, nunca o conteúdo. Foto não entra: ela
 * aparece dentro das telas, e cada miniatura viraria um "download".
 */
class RegistrarDownload
{
    public function handle(Request $r, Closure $next, string $oQue): Response
    {
        $resp = $next($r);
        $tipo = (string) $resp->headers->get('Content-Type');
        if ($resp->getStatusCode() !== 200 || ! $r->user() || str_starts_with($tipo, 'image/') || str_starts_with($tipo, 'text/html')) {
            return $resp;
        }
        try {
            // O "Imprimir" do visor abre o mesmo arquivo de novo: é um download só.
            if (Cache::add('baixado:' . sha1($r->user()->id . $r->getRequestUri()), 1, 60)) {
                $alvo = collect($r->route()?->parameters() ?? [])->first();
                $alvo = $alvo instanceof Model
                    ? ($alvo->numero_formatado ?? $alvo->nome_original ?? $alvo->nome ?? $alvo->numero ?? 'nº ' . $alvo->getKey())
                    : ($alvo ? 'nº ' . $alvo : null);
                $filtro = collect($r->query())->except(['ate', '_'])->filter(fn ($v) => is_scalar($v) && $v !== '')
                    ->map(fn ($v, $k) => str_replace('_', ' ', (string) $k) . ': ' . mb_substr((string) $v, 0, 80))->implode(' · ');
                RegistroDeAcesso::gravar('baixou', RegistroDeAcesso::ARQUIVO, $oQue . ($alvo ? ': ' . $alvo : ''), $r->user(),
                    $filtro !== '' ? ['filtro' => $filtro] : null);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $resp;
    }
}
