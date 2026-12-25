<?php

namespace App\Cadastro;

/**
 * CONDOMÍNIO DE LOTES em que a "Área Terreno" do cadastro não é a do lote: é a
 * área privativa MAIS a parte de cada um nas áreas comuns (24/12/2026).
 *
 * No Splendore, o lote de 15 × 30 m tem 457,49 m² no desenho e 589,93 m² no
 * cadastro, embora os lados sejam os mesmos nos dois. A parte comum é rateada
 * pelo tamanho do lote, então desenho ÷ cadastro dá SEMPRE o mesmo número
 * (0,7763). Comparar as duas áreas direto apontava o bairro inteiro.
 *
 * A proporção não é configurada: sai do próprio bairro, e só vale quando a
 * grande maioria dos lotes a confirma quase ao centésimo. Desenho em escala
 * errada ou bairro com áreas soltas não passa nessa prova por acaso — mas um
 * desenho encolhido por igual passaria: por isso o resultado diz, na tela e no
 * PDF, que a comparação foi feita assim.
 */
class AreaComum
{
    /** Com menos lotes do que isto, "todos na mesma proporção" pode ser coincidência. */
    private const MINIMO_LOTES = 20;

    /** Parte dos lotes que precisa confirmar a proporção. */
    private const MAIORIA = 0.8;

    /**
     * Quanto a conta pode fugir, em m², e ainda confirmar a proporção. É também o
     * arredondamento da área própria na conferência: quem confirma não diverge.
     */
    public const FOLGA_M2 = 0.05;

    /** Proporção acima disto é o desenho comum, sem parte comum a descontar. */
    private const PROPORCAO_MAXIMA = 0.98;

    /** Área pública (imune) está no cadastro por inteiro: não entra no rateio da parte comum. */
    public static function inteira(?string $isencao): bool
    {
        return mb_strtolower(trim((string) $isencao)) === 'imune';
    }

    /**
     * @param  list<array{0:float,1:float}>  $pares  [área do desenho, área do cadastro]
     * @return array{proporcao:float, lotes:int}|null  null = não é o caso
     */
    public static function descobrir(array $pares): ?array
    {
        $pares = array_values(array_filter($pares, fn ($p) => $p[0] > 0 && $p[1] > 0));
        $n = count($pares);
        if ($n < self::MINIMO_LOTES) {
            return null;
        }
        $razoes = array_map(fn ($p) => $p[0] / $p[1], $pares);
        sort($razoes);
        $meio = $razoes[intdiv($n, 2)];
        if ($meio > self::PROPORCAO_MAXIMA) {
            return null;
        }
        $confirmam = array_filter($pares, fn ($p) => abs($p[0] - $p[1] * $meio) <= self::FOLGA_M2);
        if (count($confirmam) < $n * self::MAIORIA) {
            return null;
        }

        // Pela soma dos que confirmam: o arredondamento de cada lote se anula.
        return [
            'proporcao' => round(array_sum(array_column($confirmam, 0)) / array_sum(array_column($confirmam, 1)), 8),
            'lotes'     => count($confirmam),
        ];
    }
}
