<?php

namespace App\Http\Controllers;

use App\Cadastro\TipoDoLogradouro;
use App\Models\CadastroBairro;
use App\Models\Logradouro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O autocomplete de endereço do Posturas (combo-endereco.js): a rua pelo
 * nome, com os bairros por onde ela passa; e os bairros — só os da rua
 * escolhida, quando ela tem algum ligado; senão, os da aba Bairros.
 *
 * Ligação com nome de fora da aba Bairros não é sugerida: a denúncia a
 * recusaria (13/12/2026). Ela aparece em Parâmetros › Ruas e bairros.
 */
class EnderecoController extends Controller
{
    private const LIMITE = 30;

    /**
     * GET /api/enderecos/logradouros?q= — até 30 ruas, cada uma com os bairros.
     *
     * Cada palavra digitada tem de aparecer, em qualquer ordem, sem acento e
     * com o tipo de qualquer jeito ("avenida amazonas" acha "AV AMAZONAS"). A
     * comparação é em PHP, sobre os nomes (menos de mil): o tipo por extenso
     * e o abreviado não cabem num LIKE. A mesma rua cadastrada em duas
     * grafias sai uma vez, com os bairros das duas.
     */
    public function logradouros(Request $r): JsonResponse
    {
        $q = mb_substr((string) $r->query('q', ''), 0, 180);
        $palavras = array_filter(explode(' ', TipoDoLogradouro::paraBusca($q)));
        $resto = TipoDoLogradouro::paraBusca(TipoDoLogradouro::semTipo($q));
        $chaveQ = TipoDoLogradouro::chaveDaRua($q);

        $grupos = [];   // chave da rua => [nota, nome, ids]
        foreach (Logradouro::orderBy('nome')->get(['id', 'nome']) as $l) {
            $texto = ' ' . TipoDoLogradouro::paraBusca($l->nome);
            foreach ($palavras as $p) {
                // Até duas letras, só no começo de palavra: "r a" não é a cidade toda.
                if (! str_contains($texto, strlen($p) <= 2 ? ' ' . $p : $p)) {
                    continue 2;
                }
            }
            $chave = TipoDoLogradouro::chaveDaRua($l->nome);
            $g = &$grupos[$chave];
            $g ??= ['nome' => $l->nome, 'ids' => [], 'nota' => [
                $chave === $chaveQ ? 0 : 1,
                $resto !== '' && str_starts_with(TipoDoLogradouro::paraBusca(TipoDoLogradouro::semTipo($l->nome)), $resto) ? 0 : 1,
                str_starts_with($chave, $chaveQ) ? 0 : 1,
                $chave,
            ]];
            $g['ids'][] = $l->id;
            unset($g);
        }
        usort($grupos, fn ($a, $b) => $a['nota'] <=> $b['nota']);
        $grupos = array_slice($grupos, 0, self::LIMITE);

        $ruas = Logradouro::with('vinculos')->whereIn('id', array_merge([], ...array_column($grupos, 'ids')))->get()->keyBy('id');
        $oficiais = CadastroBairro::nomesDeEndereco();

        return response()->json(['logradouros' => array_map(fn ($g) => [
            'nome'    => $g['nome'],
            'bairros' => $this->bairrosDe($ruas->only($g['ids']), $oficiais),
        ], $grupos)]);
    }

    /**
     * GET /api/enderecos/bairros?q=&rua= — a rua com bairros ligados sugere
     * SÓ eles (`da_rua`, cada um `sugerido`; com um só, a tela preenche
     * sozinha). Rua sem ligação, ou sem rua, sugere a aba Bairros inteira.
     * `rua` é o nome dela na lista, quando a digitada é a mesma com outra
     * grafia.
     *
     * Até 23/10/2026 os ligados vinham à frente da lista solta herdada do
     * Posturas (`bairros_endereco`), e a Av. Cuiabá sugeria a cidade toda.
     */
    public function bairros(Request $r): JsonResponse
    {
        $q = Logradouro::normalizar($r->query('q', ''));
        $ruas = Logradouro::mesmaRua(mb_substr((string) $r->query('rua', ''), 0, 180));
        $oficiais = CadastroBairro::nomesDeEndereco();
        $daRua = $this->bairrosDe($ruas, $oficiais);
        $casa = fn ($b) => $q === '' || str_contains($b, $q);

        return response()->json([
            'rua'     => $ruas->first()?->nome,
            'da_rua'  => $daRua !== [],
            'bairros' => collect($daRua ?: $oficiais)->filter($casa)
                ->map(fn ($b) => ['nome' => $b, 'sugerido' => $daRua !== []])->values(),
        ]);
    }

    /**
     * Os bairros ligados a estas ruas, só os da aba Bairros, em ordem.
     *
     * @param  iterable<Logradouro>  $ruas
     * @param  list<string>  $oficiais
     * @return list<string>
     */
    private function bairrosDe(iterable $ruas, array $oficiais): array
    {
        return collect($ruas)->flatMap(fn (Logradouro $l) => $l->vinculos->pluck('bairro'))
            ->unique()->intersect($oficiais)->sort()->values()->all();
    }
}
