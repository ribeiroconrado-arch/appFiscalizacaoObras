<?php

namespace App\Services;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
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
 *
 * Decreto também sai como IMAGEM (o 2.570/2025, dos Ipês III, saiu assim).
 * Primeiro vem o texto de todas as edições novas, que é rápido; as páginas em
 * imagem ficam em `dioprima_paginas` e são lidas aos poucos pelo `tesseract`,
 * que reconhece as letras no próprio servidor, sem IA e sem serviço de fora.
 * Lida a última, a edição inteira é examinada de novo.
 */
final class RastreadorDoDioprima
{
    private const SITE = 'https://www.primaveradoleste.mt.gov.br/';

    public const PAGINA = self::SITE . 'Publicacoes/Dioprima-71/';

    /** A edição 3444, de 18/12/2026: até ela os decretos foram lidos à mão. */
    private const LIDO_ATE = 8553;

    private const TAMANHO_MAXIMO = 60 * 1024 * 1024;

    /** Só com o cabeçalho e o rodapé, a página é uma imagem. Os dois somam uns 400 caracteres. */
    private const TEXTO_MINIMO = 520;

    /** Página que falhou ou derrubou a leitura tantas vezes fica como não lida. */
    private const TENTATIVAS = 2;

    private const MESES = ['JANEIRO' => 1, 'FEVEREIRO' => 2, 'MARCO' => 3, 'ABRIL' => 4, 'MAIO' => 5, 'JUNHO' => 6,
        'JULHO' => 7, 'AGOSTO' => 8, 'SETEMBRO' => 9, 'OUTUBRO' => 10, 'NOVEMBRO' => 11, 'DEZEMBRO' => 12];

    public function __construct(private LeisAcompanhadas $acompanhadas)
    {
    }

    /**
     * Lê até $maximo edições ainda não lidas, da mais velha para a mais nova, e
     * depois as páginas em imagem, durante $segundos.
     *
     * @return array{avisos:int,faltam:int}
     */
    public function rastrear(int $maximo, int $segundos): array
    {
        $programa = self::programa('pdftotext', 'poppler-utils');
        $novas = $this->edicoesNovas();
        $avisos = 0;
        foreach (array_slice($novas, 0, $maximo) as $e) {
            [$paginas, $erro] = $this->comArquivo($e['url'], fn (string $pdf) => $this->paginas($pdf, $programa));
            DB::transaction(function () use ($e, $paginas, $erro, &$avisos) {
                foreach (self::decretos(implode("\n", $paginas ?? []), $this->acompanhadas) as $d) {
                    $avisos += (int) $this->guardar($d, $e);
                }
                DB::table('dioprima_edicoes')->insert(['codigo' => $e['codigo'], 'titulo' => Str::limit($e['titulo'], 180),
                    'url' => $e['url'], 'erro' => $erro, 'lida_em' => now()]);
                DB::table('dioprima_paginas')->insert(array_map(fn ($p) => ['codigo' => $e['codigo'], 'pagina' => $p], self::emImagem($paginas ?? [])));
            });
        }
        $avisos += $this->lerImagens($programa, $segundos);

        return ['avisos' => $avisos, 'faltam' => max(0, count($novas) - $maximo) + DB::table('dioprima_paginas')->distinct()->count('codigo')];
    }

    private static function programa(string $nome, string $pacote): string
    {
        $p = (string) config("services.{$nome}");
        $achado = is_file($p) ? $p : (new ExecutableFinder)->find($p);

        return $achado ?? throw new RuntimeException("falta o programa {$nome} no servidor (pacote {$pacote}).");
    }

    /** @return list<int> os números das páginas que são só imagem */
    private static function emImagem(array $paginas): array
    {
        $curtas = array_filter($paginas, fn ($t) => mb_strlen(preg_replace('/\s+/u', '', $t)) < self::TEXTO_MINIMO);

        return array_keys($curtas);
    }

    /**
     * As páginas em imagem que faltam, até acabar o tempo. A edição com menos
     * delas vai primeiro: a de 200 páginas não segura as outras por dias.
     *
     * @return int quantos decretos passaram a ter aviso
     */
    private function lerImagens(string $pdftotext, int $segundos): int
    {
        $ate = microtime(true) + $segundos;
        $edicoes = DB::table('dioprima_edicoes as e')->join('dioprima_paginas as p', 'p.codigo', '=', 'e.codigo')
            ->groupBy('e.codigo', 'e.titulo', 'e.url')->orderByRaw('sum(p.texto is null)')->orderBy('e.codigo')->get(['e.codigo', 'e.titulo', 'e.url']);
        if ($edicoes->isEmpty()) {
            return 0;
        }
        $pdftoppm = self::programa('pdftoppm', 'poppler-utils');
        $tesseract = self::programa('tesseract', 'tesseract-ocr');
        if (! preg_match('/^por\s*$/m', Process::timeout(20)->run([$tesseract, '--list-langs'])->output())) {
            throw new RuntimeException('falta o português do tesseract no servidor (pacote tesseract-ocr-por).');
        }
        $avisos = 0;
        foreach ($edicoes as $e) {
            if (microtime(true) >= $ate) {
                break;
            }
            [$paginas, $erro] = $this->comArquivo($e->url, function (string $pdf) use ($e, $ate, $pdftotext, $pdftoppm, $tesseract) {
                $faltam = fn () => DB::table('dioprima_paginas')->where('codigo', $e->codigo)->whereNull('texto')->orderBy('pagina');
                while (microtime(true) < $ate && $p = $faltam()->first()) {
                    $esta = DB::table('dioprima_paginas')->where(['codigo' => $e->codigo, 'pagina' => $p->pagina]);
                    if ($p->tentativas >= self::TENTATIVAS) {
                        $esta->update(['texto' => '']);
                        continue;
                    }
                    $esta->increment('tentativas');   // antes de ler: conta também a vez em que o processo morreu
                    $texto = self::reconhecer($pdf, $p->pagina, $pdftoppm, $tesseract);
                    if ($texto !== null) {
                        $esta->update(['texto' => $texto]);
                    }
                }

                return $faltam()->exists() ? [null, null] : $this->paginas($pdf, $pdftotext);
            });
            if ($paginas !== null || $erro !== null) {
                $avisos += $this->concluir((array) $e, $paginas ?? [], $erro);
            }
        }

        return $avisos;
    }

    /** O texto de uma página em imagem, ou null quando não deu para ler. */
    private static function reconhecer(string $pdf, int $pagina, string $pdftoppm, string $tesseract): ?string
    {
        $imagem = $pdf . '-pagina';
        // Sem disputar com quem está usando o sistema.
        $leve = is_executable('/usr/bin/nice') ? ['/usr/bin/nice', '-n', '15'] : [];
        try {
            // 3500 pontos no lado maior são 300 por polegada numa folha A4; mapa grande não estoura a memória.
            $p = Process::timeout(60)->run([...$leve, $pdftoppm, '-gray', '-scale-to', '3500', '-f', (string) $pagina, '-l', (string) $pagina, '-singlefile', $pdf, $imagem]);
            if (! $p->successful()) {
                return null;
            }
            if (is_file("{$imagem}.pgm")) {
                file_put_contents("{$imagem}.pgm", self::semGrade(file_get_contents("{$imagem}.pgm")));
            }
            // "--psm 4": em uma coluna, para quadra, lotes e zona saírem na mesma linha.
            $p = Process::timeout(120)->env(['OMP_THREAD_LIMIT' => '1'])->run([...$leve, $tesseract, "{$imagem}.pgm", 'stdout', '-l', 'por', '--psm', '4']);

            // Na tabela, "zs1" é ZS1 e "2€4" é "2e4".
            return $p->successful() ? preg_replace_callback('/\bz[a-z]{1,4} ?\d?$/mi', fn ($m) => strtoupper($m[0]),
                preg_replace('/(?<=\d)\s?€\s?(?=\d)/u', ' e ', trim(mb_scrub($p->output())))) . "\n" : null;
        } catch (ProcessTimedOutException) {
            return null;
        } finally {
            @unlink("{$imagem}.pgm");
        }
    }

    /**
     * A página em preto e branco e sem as linhas de tabela: com a grade colada
     * nas letras e o fundo cinza, o tesseract não lia uma linha do anexo do Ipês III.
     *
     * @param  string  $pgm  imagem em tons de cinza, um byte por ponto
     */
    public static function semGrade(string $pgm): string
    {
        if (! preg_match('/^P5\s+(\d+)\s+(\d+)\s+255\s/', $pgm, $m)) {
            return $pgm;
        }
        [$cabecalho, $larg, $alt] = [$m[0], (int) $m[1], (int) $m[2]];
        // Traço reto deste tamanho não é letra.
        $deitada = max(30, intdiv($larg, 25));
        $empe = max(30, intdiv($alt, 58));

        $claros = implode('', array_map(chr(...), range(140, 254)));
        $escuros = implode('', array_map(chr(...), range(1, 139)));
        $pontos = strtr(substr($pgm, strlen($cabecalho)), $escuros . $claros, str_repeat("\0", 139) . str_repeat("\xFF", 115));
        unset($pgm);
        $limpa = '';
        for ($y = 0; $y < $alt; $y++) {
            $limpa .= preg_replace_callback("/\\x00{{$deitada},}/", fn ($t) => str_repeat("\xFF", strlen($t[0])), substr($pontos, $y * $larg, $larg));
        }
        unset($pontos);

        // Em pé: há quantas linhas seguidas cada coluna está escura. A linha a mais fecha as do pé da página.
        $seguidas = $tracos = [];
        for ($y = 0; $y <= $alt; $y++) {
            $linha = substr($limpa, $y * $larg, $larg);
            $agora = [];
            for ($x = strpos($linha, "\0"); $x !== false; $x = strpos($linha, "\0", $x + 1)) {
                $agora[$x] = ($seguidas[$x] ?? 0) + 1;
            }
            foreach (array_diff_key($seguidas, $agora) as $x => $n) {
                if ($n >= $empe) {
                    $tracos[] = [$x, $y - $n, $y];
                }
            }
            $seguidas = $agora;
        }
        foreach ($tracos as [$x, $de, $ate]) {
            for ($y = $de; $y < $ate; $y++) {
                $limpa[$y * $larg + $x] = "\xFF";
            }
        }

        return $cabecalho . $limpa;
    }

    /** Todas as páginas lidas: examina a edição inteira, com o texto das imagens no lugar delas. */
    private function concluir(array $edicao, array $paginas, ?string $erro): int
    {
        $soTexto = array_column(self::decretos(implode("\n", $paginas), $this->acompanhadas), 'numero');
        $lidas = DB::table('dioprima_paginas')->where('codigo', $edicao['codigo'])->orderBy('pagina')->pluck('texto', 'pagina')->all();
        $falhas = array_keys($lidas, '', true);
        if ($falhas) {
            $erro ??= (count($falhas) === 1 ? "a página {$falhas[0]} em imagem não deu leitura"
                : 'as páginas ' . Str::limit(implode(', ', $falhas), 90) . ' em imagem não deram leitura');
        }

        return DB::transaction(function () use ($edicao, $paginas, $lidas, $soTexto, $erro) {
            $avisos = 0;
            foreach (self::decretos(implode("\n", array_replace($paginas, $lidas)), $this->acompanhadas) as $d) {
                $d['de_imagem'] = ! in_array($d['numero'], $soTexto, true);
                $avisos += (int) $this->guardar($d, $edicao);
            }
            DB::table('dioprima_edicoes')->where('codigo', $edicao['codigo'])->update(['erro' => $erro]);
            DB::table('dioprima_paginas')->where('codigo', $edicao['codigo'])->delete();

            return $avisos;
        });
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
     * Baixa a edição e entrega o arquivo a $ler, que devolve as páginas ou por
     * que não deu para ler. Site fora do ar é exceção: a edição fica para a
     * próxima vez.
     *
     * @param  callable(string):array{0:?array<int,string>,1:?string}  $ler
     * @return array{0:?array<int,string>,1:?string}
     */
    private function comArquivo(string $url, callable $ler): array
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

            return $ler($arquivo);
        } finally {
            @unlink($arquivo);
        }
    }

    /** @return array{0:?array<int,string>,1:?string} o texto de cada página, a partir da 1 */
    private function paginas(string $arquivo, string $programa): array
    {
        // "-raw": na ordem do texto; é o que mantém quadra, lotes e zona na mesma linha.
        try {
            $p = Process::timeout(90)->run([$programa, '-raw', '-enc', 'UTF-8', $arquivo, '-']);
        } catch (ProcessTimedOutException) {
            return [null, 'a leitura demorou demais'];
        }
        if (! $p->successful()) {
            return [null, 'o PDF está danificado'];
        }
        // Cada página termina com uma quebra de página.
        $paginas = explode("\f", preg_replace('/\f\s*$/', '', mb_scrub($p->output())));

        return [array_combine(range(1, count($paginas)), $paginas), null];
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
        $origem = $edicao['titulo'] . (($d['de_imagem'] ?? false) ? '; lido de página em imagem, confira no original' : '');
        // Na mesma edição não é decreto de novo: é a página em imagem que acabou de ser lida.
        $situacao = $antes ? ($antes->url === $edicao['url'] ? $antes->situacao : 'corrigida') : 'nova';
        DB::table('leis_rastreadas')->updateOrInsert($chave, [
            'titulo' => sprintf('Decreto %s/%d', number_format($d['numero'], 0, '', '.'), $d['ano']),
            'url' => $edicao['url'], 'data' => $d['data'], 'ementa' => Str::limit($d['ementa'], 700) . " ({$origem})",
            'motivo' => $d['motivo'] === null ? null : Str::limit($d['motivo'], 76), 'assinatura' => $assinatura, 'situacao' => $situacao,
            'avisada_em' => now(), 'created_at' => $antes->created_at ?? now(), 'updated_at' => now(),
        ]);

        return true;
    }
}
