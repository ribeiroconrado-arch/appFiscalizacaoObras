<?php

namespace App\Services;

use App\Cadastro\ErrosDoCadastro;
use App\Support\InscricaoImobiliaria;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Os erros do cadastro do filtro da tela, em PDF para o Setor de Tributação
 * (31/12/2026). Dois modelos:
 *
 *   resumido  casos com o mesmo problema na mesma rua numa linha só; vai com o ofício
 *   resposta  um imóvel por linha, com espaço para o tributário responder e assinar
 *
 * Separado por bairro, do que tem mais casos ao que tem menos. Nenhum dado de
 * proprietário passa aqui.
 *
 * DESENHADO DIRETO NA FOLHA, e não a partir de um blade como os outros papéis:
 * são centenas de linhas, e o dompdf levava 26 s para 708 casos (medido). A
 * folha, as fontes e o cabeçalho são os mesmos; só não há HTML no meio.
 * Medidas em pontos (1 mm = 2,835).
 */
class ErrosDoCadastroPdf
{
    public const MODELOS = ['resumido', 'resposta'];

    /** Inscrições por linha no resumido: uma linha não passa de uma folha para outra. */
    private const POR_LINHA = 24;

    private const ESQ = 28.35;
    private const DIR = 566.93;
    private const FIM = 804.0;

    private const PRETO = [0.07, 0.07, 0.07];
    private const CINZA = [0.35, 0.35, 0.35];
    private const RISCO = [0.75, 0.75, 0.75];

    private Canvas $folha;
    private FontMetrics $medidas;
    private string $normal;
    private string $negrito;
    private float $y = 0;
    /** @var array<string,float> largura de cada palavra já medida */
    private array $larguras = [];
    /** @var array{0:array<string,mixed>,1:?array{0:string,1:float},2:int} órgão, brasão e total, para o cabeçalho de cada folha */
    private array $topo;

    public function __construct(private CabecalhoOficial $cabecalho) {}

    /**
     * @param  Collection<int,object>  $casos   linhas de cadastro_pendencias
     * @param  string  $filtro  o que foi escolhido na tela, por extenso
     * @param  bool    $soCuradoria  só o que veio da conferência do mapa
     */
    public function gerar(Collection $casos, string $modelo, string $filtro, bool $soCuradoria, string $arquivo): Response
    {
        $dompdf = Pdf::setPaper('a4')->getDomPDF();
        $this->folha = $dompdf->getCanvas();
        $this->medidas = $dompdf->getFontMetrics();
        $this->normal = $this->medidas->getFont('DejaVu Sans', 'normal');
        $this->negrito = $this->medidas->getFont('DejaVu Sans', 'bold');
        $this->larguras = [];
        $this->topo = [$this->cabecalho->orgao(), $this->brasaoLeve(), $casos->count()];
        $this->folha->add_info('Title', 'Erros do cadastro imobiliário');

        $bairros = self::bairros($casos, $modelo);
        $this->cabecalhoDaFolha();
        $this->texto(self::ESQ, 'Para: ', 6.8);
        $this->texto(self::ESQ + $this->largura('Para: ', $this->normal, 6.8), 'Setor de Tributação', 6.8, $this->negrito);
        $this->y += 11;
        $this->texto(self::ESQ, ($soCuradoria ? 'O mapa foi conferido. ' : '')
            . 'Os imóveis abaixo têm dado a corrigir ou a verificar no cadastro da prefeitura.', 6.8);
        $this->y += 13;
        $this->faixaDoFiltro($filtro);
        if (count($bairros) > 1) {
            $this->somaPorBairro($bairros);
        }
        foreach ($bairros as $i => $b) {
            // A assinatura não vai sozinha para a última folha: o último caso a acompanha.
            $this->bairro($b, $modelo === 'resposta', $modelo === 'resposta' && $i === count($bairros) - 1 ? 50 : 0);
        }
        if (! $bairros) {
            $this->texto(self::ESQ, 'Nenhum caso com estes filtros.', 7);
        }
        if ($modelo === 'resposta' && $bairros) {
            $this->assinaturas();
        }

        $rodape = 'Emitido em ' . now('America/Cuiaba')->format('d/m/Y H:i')
            . (auth()->user() ? ' por ' . auth()->user()->name : '') . ' · sem dados do proprietário';
        $this->folha->page_text(self::ESQ, 815, $rodape, $this->normal, 6, self::CINZA);
        $this->folha->page_text(self::DIR - 62, 815, 'Página {PAGE_NUM} de {PAGE_COUNT}', $this->normal, 6, self::CINZA);

        $conteudo = $this->folha->output();
        if ($this->topo[1]) {
            @unlink($this->topo[1][0]);
        }

        return new \Illuminate\Http\Response($conteudo, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $arquivo . '"',
            'Cache-Control'       => 'no-store, private',
        ]);
    }

    /**
     * Os casos por bairro, já nas linhas do papel.
     *
     * @return list<array{nome:string, total:int, linhas:list<array{inscricoes:list<string>, endereco:string, texto:string, conferir:?string}>}>
     */
    public static function bairros(Collection $casos, string $modelo): array
    {
        // O nome sai do código da inscrição: caso apontado de inscrição fora
        // do cadastro vem sem o nome do bairro.
        $nomes = DB::table('cadastro_bairros')->pluck('nome_cadastro', 'codigo')
            ->mapWithKeys(fn ($n, $c) => ['b' . str_pad((string) $c, 3, '0', STR_PAD_LEFT) => $n]);
        $saida = [];
        foreach ($casos->sortBy('inscricao', SORT_STRING)->groupBy(fn ($p) => 'b' . substr((string) $p->inscricao, 2, 3)) as $codigo => $doBairro) {
            $linhas = [];
            foreach ($doBairro as $p) {
                $x = json_decode($p->dados ?? '[]', true) ?: [];
                $rua = trim((string) ($x['logradouro'] ?? ''));
                $texto = $p->motivo ?: (ErrosDoCadastro::TIPOS[$p->tipo] ?? $p->tipo);
                $conferir = $p->origem === 'curador' ? null : ($p->conferir ?: null);
                $chave = $modelo === 'resumido' ? md5($rua . '|' . $texto . '|' . $conferir) : 'c' . $p->id;
                $linhas[$chave] ??= compact('rua', 'texto', 'conferir') + ['inscricoes' => [], 'numeros' => []];
                $linhas[$chave]['inscricoes'][] = InscricaoImobiliaria::formatar((string) $p->inscricao);
                $linhas[$chave]['numeros'][] = trim((string) ($x['numero'] ?? ''));
            }
            $partes = [];
            foreach ($linhas as $l) {
                foreach (array_chunk($l['inscricoes'], self::POR_LINHA) as $i => $inscricoes) {
                    $numeros = array_slice($l['numeros'], $i * self::POR_LINHA, self::POR_LINHA);
                    $partes[] = ['inscricoes' => $inscricoes, 'texto' => $l['texto'], 'conferir' => $l['conferir'],
                        'endereco' => $l['rua'] === '' ? '—'
                            : $l['rua'] . (array_filter($numeros) ? ', ' . implode(', ', array_map(fn ($n) => $n ?: 's/n', $numeros)) : '')];
                }
            }
            $saida[] = ['nome' => (string) ($nomes[$codigo] ?? ($doBairro->first()->nome_bairro ?: 'Bairro ' . substr((string) $codigo, 1))),
                'total' => $doBairro->count(), 'linhas' => $partes];
        }
        usort($saida, fn ($a, $b) => [$b['total'], $a['nome']] <=> [$a['total'], $b['nome']]);

        return $saida;
    }

    /**
     * O brasão em JPEG pequeno sobre branco, num arquivo temporário: o original
     * é um PNG grande e transparente, e se repete em todas as folhas.
     *
     * @return array{0:string,1:float}|null caminho e altura ÷ largura
     */
    private function brasaoLeve(): ?array
    {
        $dados = $this->cabecalho->brasao(true);
        $img = $dados ? @imagecreatefromstring((string) base64_decode(substr($dados, (int) strpos($dados, ',') + 1))) : false;
        if (! $img) {
            return null;
        }
        $larg = 200;
        $alt = max(1, (int) round($larg * imagesy($img) / imagesx($img)));
        $novo = imagecreatetruecolor($larg, $alt);
        imagefill($novo, 0, 0, imagecolorallocate($novo, 255, 255, 255));
        imagecopyresampled($novo, $img, 0, 0, 0, 0, $larg, $alt, imagesx($img), imagesy($img));
        $arquivo = tempnam(storage_path('framework/cache'), 'brasao');
        imagejpeg($novo, $arquivo, 90);

        return [$arquivo, $alt / $larg];
    }

    // ── o desenho ───────────────────────────────────────────────

    private function texto(float $x, string $s, float $corpo, ?string $fonte = null, array $cor = self::PRETO, float $dy = 0): void
    {
        // O canvas põe a letra um pouco abaixo do topo pedido: subida para o meio da linha.
        $this->folha->text($x, $this->y + $dy - $corpo * .18, $s, $fonte ?? $this->normal, $corpo, $cor);
    }

    private function largura(string $s, string $fonte, float $corpo): float
    {
        return $corpo * ($this->larguras[$fonte . $s] ??= $this->medidas->getTextWidth($s, $fonte, 1));
    }

    /** O texto em linhas que cabem em $larg. @return list<string> */
    private function quebrar(string $s, float $larg, float $corpo, ?string $fonte = null): array
    {
        $fonte ??= $this->normal;
        $linhas = [];
        $atual = '';
        $usado = 0.0;
        $espaco = $this->largura(' ', $fonte, $corpo);
        foreach (preg_split('/\s+/u', trim($s)) as $palavra) {
            // Palavra maior que a coluna (link, código): partida onde couber.
            while ($this->largura($palavra, $fonte, $corpo) > $larg) {
                $n = max(1, (int) floor(mb_strlen($palavra) * $larg / $this->largura($palavra, $fonte, $corpo)) - 1);
                if ($atual !== '') {
                    $linhas[] = $atual;
                    [$atual, $usado] = ['', 0.0];
                }
                $linhas[] = mb_substr($palavra, 0, $n);
                $palavra = mb_substr($palavra, $n);
            }
            $w = $this->largura($palavra, $fonte, $corpo);
            if ($atual !== '' && $usado + $espaco + $w > $larg) {
                $linhas[] = $atual;
                [$atual, $usado] = ['', 0.0];
            }
            $usado += ($atual === '' ? 0 : $espaco) + $w;
            $atual .= ($atual === '' ? '' : ' ') . $palavra;
        }
        $linhas[] = $atual;

        return $linhas;
    }

    /** O cabeçalho oficial, o mesmo desenho de impressao/_cabecalho. */
    private function cabecalhoDaFolha(): void
    {
        [$orgao, $brasao, $total] = $this->topo;
        $x = self::ESQ;
        if ($brasao) {
            $this->folha->image($brasao[0], $x, 22.7, 33, 33 * $brasao[1]);
            $x += 41;
        }
        $this->y = 22.7;
        $this->texto($x, 'ERROS DO CADASTRO IMOBILIÁRIO', 13.5, $this->negrito);
        $n = self::numero($total);
        $ln = $this->largura($n, $this->negrito, 13.5);
        $lr = $this->largura('CASOS', $this->normal, 6.8);
        $this->folha->filled_rectangle(self::DIR - $ln - $lr - 17, 21, $ln + $lr + 17, 18, [0.8, 0.8, 0.8]);
        $this->texto(self::DIR - $ln - $lr - 11, 'CASOS', 6.8, null, self::CINZA, 6);
        $this->texto(self::DIR - $ln - 6, $n, 13.5, $this->negrito);
        $this->folha->line($x, 41.5, self::DIR, 41.5, [0, 0, 0], .75, [2, 2]);
        $this->y = 44;
        $this->texto($x, (string) $orgao['secretaria'], 8.2, $this->negrito);
        $this->y += 11;
        $linhas = [
            implode(' – ', array_filter([$orgao['nome'], $orgao['departamento']])),
            (string) $orgao['divisao'],
            implode(' – ', array_filter([$orgao['endereco'], $orgao['telefone'], $orgao['municipio']])),
        ];
        foreach (array_filter($linhas) as $l) {
            $this->texto($x, $l, 6.8, null, self::CINZA);
            $this->y += 9.5;
        }
        $this->y += 3;
        $this->folha->line(self::ESQ, $this->y, self::DIR, $this->y, [0, 0, 0], 1.5);
        $this->y += 7;
    }

    private function viraFolha(): void
    {
        $this->folha->new_page();
        $this->cabecalhoDaFolha();
    }

    private function faixaDoFiltro(string $filtro): void
    {
        $linhas = $this->quebrar($filtro, self::DIR - self::ESQ - 10, 7.2, $this->negrito);
        $alt = count($linhas) * 9.5 + 5;
        $this->folha->rectangle(self::ESQ, $this->y, self::DIR - self::ESQ, $alt, self::PRETO, .75);
        foreach ($linhas as $i => $l) {
            $this->texto(self::ESQ + 5, $l, 7.2, $this->negrito, self::PRETO, 3 + $i * 9.5);
        }
        $this->y += $alt + 5;
    }

    /** @param list<array<string,mixed>> $bairros */
    private function somaPorBairro(array $bairros): void
    {
        $meia = (self::DIR - self::ESQ) / 2;
        foreach (array_chunk($bairros, 2) as $par) {
            if ($this->y + 13 > self::FIM) {
                $this->viraFolha();
            }
            foreach ($par as $i => $b) {
                $x = self::ESQ + $i * $meia;
                $this->folha->rectangle($x, $this->y, $meia, 13, self::RISCO, .5);
                $this->folha->line($x + $meia - 30, $this->y, $x + $meia - 30, $this->y + 13, self::RISCO, .5);
                $this->texto($x + 5, $this->quebrar($b['nome'], $meia - 40, 6.8)[0], 6.8, null, self::PRETO, 3);
                $n = self::numero($b['total']);
                $this->texto($x + $meia - 5 - $this->largura($n, $this->negrito, 6.8), $n, 6.8, $this->negrito, self::PRETO, 3);
            }
            $this->y += 13;
        }
        $this->y += 3;
    }

    /** O nome do bairro e a tabela dele; na folha seguinte os dois se repetem. @param array<string,mixed> $b */
    private function bairro(array $b, bool $resposta, float $reserva): void
    {
        // Onde começa cada coluna: inscrição, endereço, texto e, no de resposta, a resposta.
        $col = [self::ESQ, self::ESQ + 91, self::ESQ + 182, ...($resposta ? [self::DIR - 92] : []), self::DIR];
        $larg = fn (int $i) => $col[$i + 1] - $col[$i] - 8;
        $titulos = ['INSCRIÇÃO', 'ENDEREÇO NO CADASTRO', 'O QUE CORRIGIR OU CONFERIR', 'RESPOSTA DO TRIBUTÁRIO'];
        $abre = function (bool $continua) use ($b, $col, $titulos) {
            $this->y += 7;
            $this->texto(self::ESQ, $b['nome'], 7.6, $this->negrito);
            $this->texto(self::ESQ + $this->largura($b['nome'], $this->negrito, 7.6) + 4,
                '· ' . self::numero($b['total']) . ($b['total'] === 1 ? ' caso' : ' casos') . ($continua ? ' (continuação)' : ''), 7.2, null, self::CINZA);
            $this->y += 11.5;
            $this->folha->filled_rectangle(self::ESQ, $this->y, self::DIR - self::ESQ, 11, [0.93, 0.93, 0.93]);
            for ($i = 0; $i < count($col) - 1; $i++) {
                $this->folha->rectangle($col[$i], $this->y, $col[$i + 1] - $col[$i], 11, self::RISCO, .5);
                $this->texto($col[$i] + 4, $titulos[$i], 5.2, $this->negrito, self::PRETO, 3);
            }
            $this->y += 11;
        };
        $aberta = false;
        $continua = false;
        foreach ($b['linhas'] as $j => $l) {
            $endereco = $this->quebrar($l['endereco'], $larg(1), 6.8);
            $texto = $this->quebrar($l['texto'], $larg(2), 6.8);
            $conferir = $l['conferir'] ? $this->quebrar('Conferir: ' . $l['conferir'], $larg(2), 6.2) : [];
            $alt = 7 + max(count($l['inscricoes']) * 9, count($endereco) * 9, count($texto) * 9 + count($conferir) * 8.5, $resposta ? 32 : 0);
            if ($this->y + ($aberta ? 0 : 29.5) + $alt + ($j === count($b['linhas']) - 1 ? $reserva : 0) > self::FIM) {
                $this->viraFolha();
                $aberta = false;
            }
            if (! $aberta) {
                $abre($continua);
                $aberta = $continua = true;
            }
            for ($i = 0; $i < count($col) - 1; $i++) {
                $this->folha->rectangle($col[$i], $this->y, $col[$i + 1] - $col[$i], $alt, self::RISCO, .5);
            }
            foreach ([$l['inscricoes'], $endereco, $texto] as $i => $linhas) {
                foreach ($linhas as $k => $s) {
                    $this->texto($col[$i] + 4, $s, 6.8, null, self::PRETO, 3.5 + $k * 9);
                }
            }
            foreach ($conferir as $k => $s) {
                $this->texto($col[2] + 4, $s, 6.2, null, self::CINZA, 3.5 + count($texto) * 9 + $k * 8.5);
            }
            if ($resposta) {
                foreach (['Corrigido', 'Está certo assim'] as $k => $s) {
                    $this->folha->rectangle($col[3] + 4, $this->y + 5 + $k * 10, 5.5, 5.5, self::PRETO, .6);
                    $this->texto($col[3] + 13, $s, 6.8, null, self::PRETO, 3.5 + $k * 10);
                }
                $this->folha->line($col[3] + 4, $this->y + 35, self::DIR - 4, $this->y + 35, self::CINZA, .5);
            }
            $this->y += $alt;
        }
    }

    private function assinaturas(): void
    {
        if ($this->y + 50 > self::FIM) {
            $this->viraFolha();
        }
        $this->y += 36;
        foreach ([[self::ESQ, 'Entregue por, data'], [self::DIR - 250, 'Recebido no Setor de Tributação por, data']] as [$x, $s]) {
            $this->folha->line($x, $this->y, $x + 250, $this->y, self::PRETO, .75);
            $this->texto($x + (250 - $this->largura($s, $this->normal, 6.8)) / 2, $s, 6.8, null, self::PRETO, 3);
        }
    }

    private static function numero(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
