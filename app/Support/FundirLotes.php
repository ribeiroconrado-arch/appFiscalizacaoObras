<?php

namespace App\Support;

/**
 * Funde lotes vizinhos num contorno só (24/12/2026), para o mapa de zonas não
 * desenhar cada lote: a divisa comum a dois lotes some, e sobra a borda do grupo.
 *
 * Trabalha em metros, com encaixe de poucos centímetros: a ponta de um lote que
 * cai no meio do lado do vizinho corta esse lado, senão a divisa não casaria.
 * O resultado só vale se a área fechar com a soma dos lotes; quando não fecha
 * (desenho aberto), devolve null e quem chama usa os lotes como estão.
 */
final class FundirLotes
{
    /** Distância, em metros, em que dois pontos são o mesmo. */
    private const ENCAIXE = 0.12;

    /**
     * @param  list<list<list<array{0:float,1:float}>>>  $poligonos  polígonos (anéis de [lon, lat])
     * @return list<list<array{0:float,1:float}>>|null anéis do contorno: por fora no sentido anti-horário, furo no horário.
     *         Pinta-se com `nonzero`: por paridade, o trecho comum de lotes sobrepostos sairia sem cor.
     */
    public static function contorno(array $poligonos): ?array
    {
        [$lon0, $lat0] = $poligonos[0][0][0];
        $kx = 111320 * cos(deg2rad($lat0));
        $ky = 110574;

        // Os pontos, com os que estão a centímetros um do outro virando um só.
        $pontos = $celulas = [];
        $id = function (array $p) use (&$pontos, &$celulas, $lon0, $lat0, $kx, $ky): int {
            $x = ($p[0] - $lon0) * $kx;
            $y = ($p[1] - $lat0) * $ky;
            $cx = (int) floor($x / self::ENCAIXE);
            $cy = (int) floor($y / self::ENCAIXE);
            for ($i = $cx - 1; $i <= $cx + 1; $i++) {
                for ($j = $cy - 1; $j <= $cy + 1; $j++) {
                    foreach ($celulas["$i,$j"] ?? [] as $k) {
                        if (hypot($pontos[$k][0] - $x, $pontos[$k][1] - $y) <= self::ENCAIXE) {
                            return $k;
                        }
                    }
                }
            }
            $pontos[] = [$x, $y];
            $celulas["$cx,$cy"][] = $k = array_key_last($pontos);

            return $k;
        };

        $aneis = [];
        $areaDosLotes = 0.0;
        foreach ($poligonos as $poligono) {
            foreach ($poligono as $i => $anel) {
                $ids = [];
                foreach ($anel as $p) {
                    $k = $id($p);
                    if ($k !== end($ids)) {
                        $ids[] = $k;
                    }
                }
                if (count($ids) > 1 && $ids[0] === end($ids)) {
                    array_pop($ids);
                }
                if (count($ids) < 3) {
                    continue;
                }
                $area = self::area($ids, $pontos);
                // Fora no sentido anti-horário, furo no horário: assim a divisa comum vem nos dois sentidos.
                if (($area < 0) === ($i === 0)) {
                    $ids = array_reverse($ids);
                }
                $areaDosLotes += $i === 0 ? abs($area) : -abs($area);
                $aneis[] = $ids;
            }
        }

        // Cada lado, cortado nos pontos que caem sobre ele; ida e volta se anulam.
        $lados = [];
        foreach ($aneis as $ids) {
            foreach ($ids as $i => $a) {
                $trecho = self::cortar($a, $ids[($i + 1) % count($ids)], $pontos);
                for ($j = 1; $j < count($trecho); $j++) {
                    [$de, $ate] = [$trecho[$j - 1], $trecho[$j]];
                    if (! empty($lados[$ate][$de])) {
                        if (--$lados[$ate][$de] === 0) {
                            unset($lados[$ate][$de]);
                        }
                    } else {
                        $lados[$de][$ate] = ($lados[$de][$ate] ?? 0) + 1;
                    }
                }
            }
        }

        $saida = [];
        $areaFinal = 0.0;
        while ($lados = array_filter($lados)) {
            $inicio = $atual = array_key_first($lados);
            $anel = [];
            do {
                $anel[] = $atual;
                if (empty($lados[$atual])) {
                    return null;
                }
                $prox = array_key_first($lados[$atual]);
                if (--$lados[$atual][$prox] === 0) {
                    unset($lados[$atual][$prox]);
                }
                $atual = $prox;
            } while ($atual !== $inicio);
            $area = self::area($anel, $pontos);
            $areaFinal += $area;
            // Fresta entre lotes que não se encostam direito: some na tela.
            if (abs($area) < 1) {
                continue;
            }
            $anel = self::semPontosEmLinha($anel, $pontos);
            $anel[] = $anel[0];
            $saida[] = array_map(fn ($k) => [round($lon0 + $pontos[$k][0] / $kx, 6), round($lat0 + $pontos[$k][1] / $ky, 6)], $anel);
        }

        return $saida && abs($areaFinal - $areaDosLotes) <= max(2, 0.005 * $areaDosLotes) ? $saida : null;
    }

    /** @return list<int> de $a até $b, passando pelos pontos que caem sobre o lado */
    private static function cortar(int $a, int $b, array $pontos): array
    {
        [$ax, $ay] = $pontos[$a];
        [$bx, $by] = $pontos[$b];
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $comprimento = hypot($dx, $dy);
        if ($comprimento == 0.0) {
            return [$a];
        }
        [$x0, $x1] = [min($ax, $bx) - self::ENCAIXE, max($ax, $bx) + self::ENCAIXE];
        [$y0, $y1] = [min($ay, $by) - self::ENCAIXE, max($ay, $by) + self::ENCAIXE];
        $meio = [];
        foreach ($pontos as $k => [$x, $y]) {
            if ($x < $x0 || $x > $x1 || $y < $y0 || $y > $y1 || $k === $a || $k === $b) {
                continue;
            }
            $t = (($x - $ax) * $dx + ($y - $ay) * $dy) / $comprimento;
            if ($t > 0 && $t < $comprimento && abs(($x - $ax) * $dy - ($y - $ay) * $dx) / $comprimento <= self::ENCAIXE) {
                $meio[$k] = $t;
            }
        }
        asort($meio);

        return [$a, ...array_keys($meio), $b];
    }

    /** @param list<int> $anel  @return list<int> */
    private static function semPontosEmLinha(array $anel, array $pontos): array
    {
        $fica = [];
        $n = count($anel);
        foreach ($anel as $i => $k) {
            [$ax, $ay] = $pontos[$fica ? end($fica) : $anel[$n - 1]];
            [$bx, $by] = $pontos[$anel[($i + 1) % $n]];
            [$x, $y] = $pontos[$k];
            $c = hypot($bx - $ax, $by - $ay);
            if ($c == 0.0 || abs(($x - $ax) * ($by - $ay) - ($y - $ay) * ($bx - $ax)) / $c > self::ENCAIXE) {
                $fica[] = $k;
            }
        }

        return count($fica) >= 3 ? $fica : $anel;
    }

    private static function area(array $ids, array $pontos): float
    {
        $s = 0.0;
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $pontos[$ids[$i]];
            [$x2, $y2] = $pontos[$ids[($i + 1) % $n]];
            $s += $x1 * $y2 - $x2 * $y1;
        }

        return $s / 2;
    }
}
