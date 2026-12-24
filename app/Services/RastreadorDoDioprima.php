<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * OS DECRETOS QUE MEXEM EM ZONEAMENTO, NO DIÁRIO OFICIAL (24/12/2026).
 *
 * A Câmara não publica decreto, e é por decreto que a prefeitura aprova
 * loteamento e troca a zona de lotes. Este lê as edições novas do Dioprima, uma
 * a uma e na ordem, e guarda em `leis_rastreadas` os decretos que interessam;
 * quem avisa no sino é o RastreadorDeLeis.
 *
 * O PDF vai para o disco e é lido pelo `pdftotext`, fora do PHP: há edição de
 * mais de 100 MB, e o servidor tem 1 GB de memória.
 */
final class RastreadorDoDioprima
{
    private const SITE = 'https://www.primaveradoleste.mt.gov.br/';

    public const PAGINA = self::SITE . 'Publicacoes/Dioprima-71/';

    /** A edição 3444, de 18/12/2026: até ela os decretos foram lidos à mão. */
    private const LIDO_ATE = 8553;

    private const TAMANHO_MAXIMO = 60 * 1024 * 1024;

    private const MESES = ['JANEIRO' => 1, 'FEVEREIRO' => 2, 'MARCO' => 3, 'ABRIL' => 4, 'MAIO' => 5, 'JUNHO' => 6,
        'JULHO' => 7, 'AGOSTO' => 8, 'SETEMBRO' => 9, 'OUTUBRO' => 10, 'NOVEMBRO' => 11, 'DEZEMBRO' => 12];

    public function __construct(private LeisAcompanhadas $acompanhadas)
    {
    }

    /**
     * Lê até $maximo edições ainda não lidas, da mais velha para a mais nova.
     *
     * @return array{avisos:int,faltam:int}
     */
    public function rastrear(int $maximo): array
    {
        $programa = self::programa();
        $novas = $this->edicoesNovas();
        $avisos = 0;
        foreach (array_slice($novas, 0, $maximo) as $e) {
            [$texto, $erro] = $this->texto($e['url'], $programa);
            DB::transaction(function () use ($e, $texto, $erro, &$avisos) {
                foreach ($texto === null ? [] : self::decretos($texto, $this->acompanhadas) as $d) {
                    $avisos += (int) $this->guardar($d, $e);
                }
                DB::table('dioprima_edicoes')->insert(['codigo' => $e['codigo'], 'titulo' => Str::limit($e['titulo'], 180),
                    'url' => $e['url'], 'erro' => $erro, 'lida_em' => now()]);
            });
        }

        return ['avisos' => $avisos, 'faltam' => max(0, count($novas) - $maximo)];
    }

    private static function programa(): string
    {
        $p = (string) config('services.pdftotext');
        $achado = is_file($p) ? $p : (new ExecutableFinder)->find($p);

        return $achado ?? throw new RuntimeException('falta o programa pdftotext no servidor (pacote poppler-utils).');
    }

    /** @return list<array{codigo:int,titulo:string,url:string}> */
    private function edicoesNovas(): array
    {
        $lidas = DB::table('dioprima_edicoes')->pluck('codigo', 'codigo');
        $novas = [];
        for ($pagina = 1; $pagina <= 30; $pagina++) {
            $r = Http::connectTimeout(6)->timeout(25)->get(self::PAGINA . "{$pagina}/");
            $lista = $r->successful() ? self::lista($r->body()) : [];
            if (! $lista) {
                // Página vazia é página que mudou de formato, não falta de novidade.
                throw new RuntimeException("a lista de edições não foi entendida (página {$pagina}, resposta {$r->status()}).");
            }
            $daPagina = array_filter($lista, fn ($e) => $e['codigo'] > self::LIDO_ATE && ! isset($lidas[$e['codigo']]));
            foreach ($daPagina as $e) {
                $novas[$e['codigo']] = $e;
            }
            // Três páginas são um mês de edições: a enviada com atraso cai no meio das já lidas.
            if (! $daPagina && $pagina >= 3) {
                ksort($novas);

                return array_values($novas);
            }
        }
        throw new RuntimeException('mais de 30 páginas de edições novas.');
    }

    /** @return list<array{codigo:int,titulo:string,url:string}> */
    public static function lista(string $html): array
    {
        $partes = preg_split('/<b>\s*T[ií]tulo:\s*<\/b>/u', $html) ?: [];
        $lista = [];
        foreach (array_slice($partes, 1) as $p) {
            if (preg_match('/<a[^>]*data-codigo="(\d+)"[^>]*href="([^"]+)"/', $p, $m)) {
                $lista[] = ['codigo' => (int) $m[1], 'titulo' => Str::squish(html_entity_decode(strip_tags(strstr($p, '</section>', true) ?: ''))),
                    'url' => self::endereco(html_entity_decode($m[2]))];
            }
        }

        return $lista;
    }

    /** O arquivo é sempre do site da prefeitura, seja o que for que a página traga. */
    private static function endereco(string $caminho): string
    {
        $caminho = preg_replace('#^https?://[^/]+/#', '', $caminho);

        return self::SITE . implode('/', array_map(fn ($p) => rawurlencode(rawurldecode($p)), explode('/', ltrim($caminho, '/'))));
    }

    /**
     * O texto da edição, ou por que não deu para ler. Site fora do ar é exceção:
     * a edição fica para a próxima vez.
     *
     * @return array{0:?string,1:?string}
     */
    private function texto(string $url, string $programa): array
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'dioprima');
        try {
            $grande = false;
            try {
                $r = Http::connectTimeout(6)->timeout(120)->withOptions(['sink' => $arquivo,
                    'progress' => function ($total, $baixado) use (&$grande) {
                        if (max($total, $baixado) > self::TAMANHO_MAXIMO) {
                            $grande = true;
                            throw new RuntimeException('arquivo grande demais');
                        }
                    }])->get($url);
            } catch (\Throwable $e) {
                return $grande ? [null, 'o arquivo passa de 60 MB'] : throw $e;
            }
            if ($r->status() === 404) {
                return [null, 'o arquivo não está no site'];
            }
            if (! $r->successful()) {
                throw new RuntimeException("o Dioprima respondeu {$r->status()} em {$url}.");
            }
            if (file_get_contents($arquivo, length: 1024) === '' || ! str_contains(file_get_contents($arquivo, length: 1024), '%PDF')) {
                return [null, 'o arquivo não é um PDF'];
            }
            // "-raw": na ordem do texto; é o que mantém quadra, lotes e zona na mesma linha.
            try {
                $p = Process::timeout(90)->run([$programa, '-raw', '-enc', 'UTF-8', $arquivo, '-']);
            } catch (\Illuminate\Process\Exceptions\ProcessTimedOutException) {
                return [null, 'a leitura demorou demais'];
            }
            $texto = mb_scrub($p->output());

            return match (true) {
                ! $p->successful()                                     => [null, 'o PDF está danificado'],
                mb_strlen(preg_replace('/\s+/u', '', $texto)) < 300    => [null, 'o PDF é só imagem, sem texto'],
                default                                                => [$texto, null],
            };
        } finally {
            @unlink($arquivo);
        }
    }

    /**
     * Os decretos da edição que mexem, ou podem mexer, em zoneamento.
     *
     * @return list<array{numero:int,ano:int,data:?string,ementa:string,motivo:string,zonas:list<string>}>
     */
    public static function decretos(string $texto, ?LeisAcompanhadas $acompanhadas = null): array
    {
        // Sem o cabeçalho das páginas e com a palavra partida no fim da linha inteira de novo.
        $texto = preg_replace(['/\r/', '/^(_{5,}|E-mails: |DIOPRIMA - |\d{1,3}$).*\n/mu', '/(?<=\p{L})-\n(?=\p{L})/u'], '', $texto);
        // O título de um ato: maiúsculas, no começo da linha, com número.
        $partes = preg_split('/^(?=(?:DECRETO|LEI|PORTARIA|RESOLUÇÃO|EDITAL|EXTRATO|AVISO|INSTRUÇÃO NORMATIVA|A ?L ?V ?A ?R ?Á)\b)/mu', $texto);
        $achados = $soltas = [];
        foreach ($partes as $i => $p) {
            if (! preg_match('/^(DECRETO|LEI)\b/u', $p)) {
                array_push($soltas, ...self::linhasDeZona($p));
            }
            if (! preg_match('/^DECRETO(?: MUNICIPAL)?\s+N\s?\.?\s?[º°o]?\.?\s*(\d{1,2}\.?\d{3})\s*,?\s*(?:DE\s*)?(\d{1,2})[º°]?\s*DE\s*([A-ZÇ]+?)\s*(?:DE\s*)?(20\d\d)/u', $p, $m)) {
                continue;
            }
            // "DECRETO Nº 2682 / 2026", no alto do anexo, ainda é o mesmo ato.
            for ($j = $i + 1; isset($partes[$j]) && preg_match('/^DECRETO/u', $partes[$j]) && ! preg_match('/^[^\n]*\bDE\s+20\d\d/u', $partes[$j]); $j++) {
                $p .= $partes[$j];
            }
            $corpo = preg_replace('/^S[úu]mula:\s*/u', '', ltrim(Str::squish(mb_substr($p, mb_strlen($m[0]), 6000)), '. '));
            $ementa = preg_match('/^["“](.{10,600}?)["”]/u', $corpo, $e) ? $e[1] : Str::limit($corpo, 200);
            $zonas = self::linhasDeZona($p);
            $motivo = self::motivoDasZonas($zonas) ?? RastreadorDeLeis::motivo($ementa) ?? match (true) {
                (bool) preg_match('/zoneamento/iu', $p) => 'Fala de zoneamento no texto',
                // "Altera o Decreto 2.098": a ementa não diz que é o de um loteamento.
                preg_match('/altera|retifica|revoga|nova reda/iu', $ementa) && preg_match('/projeto de loteamento/iu', $corpo) => 'Pode afetar o zoneamento',
                default => null,
            };
            if ($motivo === null && ! $acompanhadas?->interesse($ementa)) {
                continue;
            }
            if (preg_match('/\bdenominad[oa]s?:?\s+(?:de\s+)?((?:LOTEAMENTO|CONDOM[IÍ]NIO|RESIDENCIAL|["“])[^,;]{3,110}?)(?:["”]?\s*,|["”]\.)/u', $corpo, $n)
                && ! Str::contains($ementa, $n[1])) {
                $ementa .= ' ' . trim(str_replace(['“', '”', '"'], '', $n[1])) . '.';
            }
            $mes = self::MESES[Str::ascii($m[3])] ?? null;
            $achados[] = [
                'numero' => (int) str_replace('.', '', $m[1]), 'ano' => (int) $m[4],
                'data' => $mes && checkdate($mes, (int) $m[2], (int) $m[4]) ? sprintf('%d-%02d-%02d', $m[4], $mes, $m[2]) : null,
                'ementa' => $ementa, 'motivo' => $motivo, 'zonas' => $zonas,
            ];
        }
        // O anexo às vezes sai longe do decreto, depois do alvará ou até antes dele.
        if ($soltas && $achados) {
            $u = array_key_last($achados);
            $achados[$u]['zonas'] = [...$achados[$u]['zonas'], ...$soltas];
            $achados[$u]['motivo'] = self::motivoDasZonas($achados[$u]['zonas']);
        }

        return $achados;
    }

    /** "12 1, 2 e 3 ZR2". @return list<string> */
    private static function linhasDeZona(string $texto): array
    {
        preg_match_all('/^\d+[A-Z]?\s+(?:[\d,.\sEeAaOoRr]+|TOD[OA]S)\s*\bZ[A-Z]{1,4} ?\d?$/mu', $texto, $m);

        return array_map(Str::squish(...), $m[0]);
    }

    private static function motivoDasZonas(array $linhas): ?string
    {
        $zonas = array_unique(array_map(fn ($l) => str_replace(' ', '', preg_replace('/^.*\b(?=Z)/u', '', $l)), $linhas));
        sort($zonas);

        return $zonas ? 'Traz a zona por quadra e lote (' . implode(', ', $zonas) . ')' : null;
    }

    /** Grava o decreto; true quando ele passa a ter aviso. O mesmo decreto publicado de novo não avisa outra vez. */
    private function guardar(array $d, array $edicao): bool
    {
        $chave = ['fonte' => 'decreto', 'sapl_id' => $d['ano'] * 100000 + $d['numero']];
        $assinatura = sha1(preg_replace('/\W+/u', '', $d['ementa'] . implode('', $d['zonas'])));
        $antes = DB::table('leis_rastreadas')->where($chave)->first();
        if ($antes && $antes->assinatura === $assinatura) {
            return false;
        }
        DB::table('leis_rastreadas')->updateOrInsert($chave, [
            'titulo' => sprintf('Decreto %s/%d', number_format($d['numero'], 0, '', '.'), $d['ano']),
            'url' => $edicao['url'], 'data' => $d['data'], 'ementa' => Str::limit($d['ementa'], 700) . ' (' . $edicao['titulo'] . ')',
            'motivo' => $d['motivo'] === null ? null : Str::limit($d['motivo'], 76), 'assinatura' => $assinatura, 'situacao' => $antes ? 'corrigida' : 'nova',
            'avisada_em' => now(), 'created_at' => $antes->created_at ?? now(), 'updated_at' => now(),
        ]);

        return true;
    }
}
