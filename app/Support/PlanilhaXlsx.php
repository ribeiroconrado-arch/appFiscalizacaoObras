<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Escreve uma planilha .xlsx simples: uma aba, cabeçalho em negrito e fixo,
 * filtro nas colunas. É o par de App\Cadastro\LeitorXlsx — o .xlsx é um ZIP
 * com XML dentro, e para isto não vale uma biblioteca.
 *
 * Texto vai como texto (inlineStr), nunca como fórmula: o que veio do cadastro
 * começando com "=" não é executado pelo Excel.
 */
final class PlanilhaXlsx
{
    /**
     * @param  list<string>  $cabecalho
     * @param  list<list<string|int|float|null>>  $linhas
     * @param  list<int>  $larguras  em caracteres, na ordem das colunas
     * @return string  o conteúdo do arquivo
     */
    public static function gerar(string $aba, array $cabecalho, array $linhas, array $larguras): string
    {
        $cols = '';
        foreach ($larguras as $i => $l) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (int) $l . '" customWidth="1"/>';
        }
        $rows = self::linha(1, $cabecalho, ' s="1"');
        foreach ($linhas as $i => $l) {
            $rows .= self::linha($i + 2, $l, '');
        }
        $ultima = self::coluna(count($cabecalho) - 1) . (count($linhas) + 1);
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        $arquivos = [
            '[Content_Types].xml' => $x . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => $x . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $x . '<workbook xmlns="' . $ns . '" xmlns:r="' . $rel . '"><sheets><sheet name="' . self::esc(mb_substr($aba, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $x . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $x . '<styleSheet xmlns="' . $ns . '"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf fontId="0"/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => $x . '<worksheet xmlns="' . $ns . '"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $rows . '</sheetData><autoFilter ref="A1:' . $ultima . '"/></worksheet>',
        ];

        $tmp = tempnam(storage_path('framework/cache'), 'xlsx');
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não consegui montar a planilha.');
            }
            foreach ($arquivos as $nome => $conteudo) {
                $zip->addFromString($nome, $conteudo);
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private static function linha(int $n, array $celulas, string $estilo): string
    {
        $r = '<row r="' . $n . '">';
        foreach (array_values($celulas) as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = self::coluna($i) . $n;
            $r .= is_int($v) || is_float($v)
                ? '<c r="' . $ref . '"' . $estilo . '><v>' . $v . '</v></c>'
                : '<c r="' . $ref . '"' . $estilo . ' t="inlineStr"><is><t xml:space="preserve">' . self::esc((string) $v) . '</t></is></c>';
        }

        return $r . '</row>';
    }

    private static function coluna(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }

        return $s;
    }

    private static function esc(string $s): string
    {
        // Caractere de controle não existe em XML: o Excel recusaria o arquivo.
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
