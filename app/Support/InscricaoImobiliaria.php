<?php

namespace App\Support;

/**
 * A inscrição imobiliária do município, e o único lugar que conhece o formato.
 *
 *   XX . XXX . XXX . XXXX . XXX
 *   01   124   004   0020   000
 *   ↑    ↑     ↑     ↑      ↑
 *   │    │     │     │      └── variação: 000 no lote original, e o sufixo que
 *   │    │     │     │          cada parte ganha quando ele é desmembrado
 *   │    │     │     └───────── lote, 4 dígitos
 *   │    │     └─────────────── quadra, 3 dígitos
 *   │    └───────────────────── código do bairro, 3 dígitos (cadastro_bairros)
 *   └────────────────────────── setor: 01 é o urbano
 *
 * São 15 dígitos. Os pontos são de leitura — o que se guarda e se compara é o
 * número puro, porque a mesma inscrição chega com pontos da tela e sem pontos
 * da exportação da prefeitura, e duas grafias da mesma coisa não podem
 * significar dois imóveis.
 *
 * ── Por que uma classe, e não um sprintf espalhado ──
 *
 * A regra vive em três lugares que precisam concordar: a busca (que recebe o
 * que o fiscal digita), a ficha (que mostra) e o casamento com o cadastro
 * externo (que compara). Escrita três vezes, ela diverge na primeira correção
 * — e o sintoma seria um imóvel que a busca acha e a ficha não reconhece.
 *
 * A conferência contra as 990 inscrições reais já carregadas está em
 * `inscricao:conferir`: 984 batem, e as 6 que não batem são divergências DA
 * EXPORTAÇÃO (a coluna `lote` discorda do lote embutido na própria inscrição),
 * não da fórmula.
 */
final class InscricaoImobiliaria
{
    /** Setor urbano — o único que o sistema trata hoje. */
    public const URBANO = '01';

    /** 001 → A, 026 → Z, 027 → AA, até 999. */
    public static function apelidoDesmembrado(string $inscricaoPai, int $sufixo, bool $iniciaEmZero = false): string
    {
        $n = self::normalizar($inscricaoPai);
        if (!$n || $sufixo < 0 || $sufixo > 999) {
            throw new \InvalidArgumentException('Informe um sufixo entre 000 e 999.');
        }
        $letras = '';
        for ($i = $sufixo + ($iniciaEmZero ? 1 : 0); $i > 0; $i = intdiv($i, 26)) {
            $i--; $letras = chr(65 + $i % 26) . $letras;
        }
        // Sem zero à esquerda: "0004" + "A" é o lote 4A (NumeroDoLote).
        return NumeroDoLote::normalizar(substr($n, 8, 4) . $letras);
    }

    /** Quantos dígitos cada parte ocupa, na ordem. */
    private const TAMANHOS = [
        'setor'   => 2,
        'bairro'  => 3,
        'quadra'  => 3,
        'lote'    => 4,
        'variacao' => 3,
    ];

    /**
     * Monta a inscrição a partir das partes.
     *
     * Aceita "1", "001" ou 1 em qualquer uma delas: zero à esquerda é
     * formatação, não identidade — o GIS grava "1" e o cadastro, "001".
     *
     * @param  int|string|null  $bairro    código do bairro (cadastro_bairros)
     * @param  int|string|null  $quadra
     * @param  int|string|null  $lote
     * @param  int|string|null  $variacao  sufixo de desmembramento (0 = original)
     * @return string|null  15 dígitos, ou null se faltar bairro, quadra ou lote
     */
    public static function montar($bairro, $quadra, $lote, $variacao = 0, string $setor = self::URBANO): ?string
    {
        // Sem qualquer uma das três, não há inscrição: preencher com zero
        // inventaria o imóvel 0000 da quadra 000, que existe em outro lugar.
        if (! self::preenchido($bairro) || ! self::preenchido($quadra) || ! self::preenchido($lote)) {
            return null;
        }

        $parte = fn ($v, string $qual) => str_pad(
            (string) (int) preg_replace('/\D/', '', (string) $v),
            self::TAMANHOS[$qual],
            '0',
            STR_PAD_LEFT
        );

        $quadra = self::numeroDaQuadra($quadra);
        if ($quadra === null) {
            return null;
        }

        $numero = $setor
            . $parte($bairro, 'bairro')
            . $parte($quadra, 'quadra')
            . $parte(self::numeroDoTerreno($lote, $variacao), 'lote')
            . $parte($variacao ?? 0, 'variacao');

        // Um número maior que a casa dele não é uma inscrição comprida: é um
        // dado que não cabe no formato, e dizer isso é melhor que truncar.
        return strlen($numero) === 15 ? $numero : null;
    }

    /**
     * O número do lote que vai na inscrição, sem o final da unidade.
     *
     * A unidade de fração ideal se chama "9A-002": o lote é o 9, e o 002 já é
     * a variação. Tirar só a pontuação fazia dela o lote 9002, e a inscrição
     * gravada caía em outro imóvel. O final só sai quando repete a variação:
     * "110-006" com variação 0 é número de lote mesmo, e fica como está.
     *
     * @param  int|string|null  $numero
     * @param  int|string|null  $variacao
     */
    public static function numeroDoTerreno($numero, $variacao): string
    {
        $n = trim((string) $numero);
        if ((int) $variacao > 0 && preg_match('/^(.*\d.*)-(\d{3})$/', $n, $m) && (int) $m[2] === (int) $variacao) {
            return $m[1];
        }

        return $n;
    }

    /**
     * O número que a quadra ocupa na inscrição.
     *
     * Quadra com letra ganha um dígito a mais, a posição da letra:
     * 82A → 821, 82B → 822, 82C → 823. É assim que o cadastro municipal grava
     * (Parque Eldorado: quadra "46C" → 463; Primavera I: "80A" → 801). Antes a
     * letra era jogada fora e a 82A virava a quadra 82, que é outro imóvel.
     * O desenho escreve a mesma coisa de vários jeitos ("96/A", "109-A",
     * "5 A"); todos valem.
     *
     * Só cabe de A a I (1 a 9): J ou além não tem dígito que o represente, e a
     * inscrição fica sem montar em vez de cair na quadra de outro.
     *
     * @param  int|string|null  $quadra
     * @return string|null  só dígitos; null se a letra não couber
     */
    public static function numeroDaQuadra($quadra): ?string
    {
        $q = trim((string) $quadra);
        if (preg_match('/^(\d+)\s*[-\/]?\s*([A-Za-z])$/', $q, $m)) {
            $letra = ord(strtoupper($m[2])) - 64;

            return $letra <= 9 ? (string) ((int) $m[1] * 10 + $letra) : null;
        }

        return preg_replace('/\D/', '', $q);
    }

    /**
     * As grafias que o desenho pode ter usado para a quadra que aparece na
     * inscrição — o caminho de volta de numeroDaQuadra(): 821 é a "821" ou a
     * "82A". Sem zero à esquerda e sem separador ("82/A" e "82-A" se comparam
     * como "82A").
     *
     * @return list<string>
     */
    public static function grafiasDaQuadra(int $quadra): array
    {
        $grafias = [(string) $quadra];
        if ($quadra >= 10 && $quadra % 10 !== 0) {
            $grafias[] = intdiv($quadra, 10) . chr(64 + $quadra % 10);
        }

        return $grafias;
    }

    /**
     * Os 15 dígitos com os pontos: 01.124.004.0020.000.
     *
     * @param  string|null  $inscricao
     */
    public static function formatar(?string $inscricao): ?string
    {
        $n = self::normalizar($inscricao);
        if ($n === null) {
            return null;
        }

        return implode('.', [
            substr($n, 0, 2), substr($n, 2, 3), substr($n, 5, 3),
            substr($n, 8, 4), substr($n, 12, 3),
        ]);
    }

    /**
     * Só os dígitos, e só se forem 15.
     *
     * É por aqui que passa tudo que vem de fora — o que o fiscal digita com
     * pontos, o que a exportação traz sem eles.
     *
     * @param  string|null  $inscricao
     */
    public static function normalizar(?string $inscricao): ?string
    {
        $n = preg_replace('/\D/', '', (string) $inscricao);

        return strlen($n) === 15 ? $n : null;
    }

    /**
     * Desmonta a inscrição nas partes que a compõem.
     *
     * Os números saem SEM zero à esquerda, que é como o desenho os guarda —
     * é assim que o resultado serve para procurar o lote.
     *
     * @return array{setor:string,bairro:int,quadra:int,lote:int,variacao:int}|null
     */
    public static function partes(?string $inscricao): ?array
    {
        $n = self::normalizar($inscricao);
        if ($n === null) {
            return null;
        }

        return [
            'setor'    => substr($n, 0, 2),
            'bairro'   => (int) substr($n, 2, 3),
            'quadra'   => (int) substr($n, 5, 3),
            'lote'     => (int) substr($n, 8, 4),
            'variacao' => (int) substr($n, 12, 3),
        ];
    }

    /**
     * Restringe uma consulta de `lotes` aos lotes destas inscrições (17/11/2026):
     * a INFORMADA, quando o lote tem uma; senão a GRAVADA (`inscricao_montada`,
     * indexada e mantida em dia por InscricoesGravadas). É a ligação do lote ao
     * cadastro da prefeitura — por ela, e não por quadra e número, que no
     * desmembrado com letra ("9B") não casam com o "9" do cadastro.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $q
     * @param  list<string>  $inscricoes  15 dígitos cada
     */
    public static function filtrarLotes($q, array $inscricoes): void
    {
        $inscricoes = array_values(array_unique(array_filter(array_map([self::class, 'normalizar'], $inscricoes))));
        if (! $inscricoes) {
            $q->whereRaw('1 = 0');
            return;
        }
        $marcas = implode(',', array_fill(0, count($inscricoes), '?'));
        $q->where(fn ($s) => $s
            ->where(fn ($m) => $m->where(fn ($v) => $v->whereNull('inscricao_imobiliaria')->orWhere('inscricao_imobiliaria', ''))
                ->whereIn('inscricao_montada', $inscricoes))
            ->orWhereRaw("REPLACE(REPLACE(inscricao_imobiliaria, '.', ''), ' ', '') IN ({$marcas})", $inscricoes));
    }

    /** @param  int|string|null  $v */
    private static function preenchido($v): bool
    {
        return $v !== null && $v !== '' && preg_replace('/\D/', '', (string) $v) !== '';
    }
}
