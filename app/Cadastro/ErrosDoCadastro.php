<?php

namespace App\Cadastro;

/**
 * O que parece ERRADO NO CADASTRO de um bairro — só regra, sem banco.
 *
 * Duas fontes de suspeita:
 *
 *   o cadastro contra ele mesmo   nenhum terreno de quatro lados tem área maior
 *                                 que (frente+fundo)/2 × (lado+lado)/2, e nenhum
 *                                 terreno passa do retângulo das maiores medidas;
 *                                 dígito a mais ou a menos; medida que falta;
 *                                 lote original sem baixa depois do desmembramento;
 *   o mapa contra o cadastro      desenho, medidas e área: quando duas batem e a
 *                                 terceira não, a terceira é a provável errada.
 *
 * São SUSPEITAS, com prioridade: 1 = quase certo; 2 = provável; 3 = conferir
 * antes de mandar, porque pode ser terreno irregular ou erro do desenho.
 * Uma por inscrição, a mais forte. Nenhum dado de proprietário entra aqui.
 */
final class ErrosDoCadastro
{
    public const TIPOS = [
        'digito'         => 'Dígito a mais ou a menos',
        'nao_cabe'       => 'Área não cabe nas medidas',
        'sem_area'       => 'Sem área',
        'sem_medidas'    => 'Sem medidas',
        'area_errada'    => 'Área diferente das medidas e do mapa',
        'mae_sem_baixa'  => 'Lote original sem baixa',
        'fracao'         => 'Fração ideal a registrar',
        'sem_lote'       => 'Inscrição sem lote no mapa',
        'mapa_diferente' => 'Cadastro fecha, mapa é diferente',
        'nada_bate'      => 'Mapa, medidas e área não batem',
        'area_estranha'  => 'Área fora do esperado pelas medidas',
        'rua_rara'       => 'Rua que quase não aparece no bairro',
        'curador'        => 'Apontado na conferência',
    ];

    /** Dependem do lote desenhado: podem se resolver no mapa, e não no cadastro. */
    public const DO_MAPA = ['area_errada', 'fracao', 'sem_lote', 'mapa_diferente', 'nada_bate'];

    /** Dependem dos irmãos (mesmo lote, outro final), e não só da própria linha. */
    public const DA_FAMILIA = ['mae_sem_baixa', 'fracao'];

    /** Acima desta parte do bairro, "não cabe" é o padrão do bairro (condomínio), e não erro de digitação. */
    private const PADRAO_DO_BAIRRO = 0.25;

    /**
     * @param  list<array<string,mixed>>  $imoveis  inscricao (15 dígitos), isencao, area, testada, fundo,
     *                                              direito, esquerdo, logradouro — o bairro inteiro
     * @param  array<string, array{desenho:?float, cadastro:float}>  $areas  divergências de área da conferência
     * @param  array<string,true>  $semLote   inscrições ativas sem lote no mapa
     * @param  bool  $conferido    o bairro já foi conferido com o mapa?
     * @return array<string, array{tipo:string, prioridade:int, motivo:string, conferir:string}>
     */
    public static function doBairro(array $imoveis, array $areas = [], array $semLote = [], bool $conferido = false): array
    {
        $ativos = [];
        $familias = [];
        $ruas = [];
        foreach ($imoveis as $x) {
            if (RetratoBci::isencaoAtiva($x['isencao'] ?? null) === false) {
                continue;
            }
            $ativos[$x['inscricao']] = $x;
            $familias[substr($x['inscricao'], 0, 12)][] = $x;
            $rua = trim((string) ($x['logradouro'] ?? ''));
            if ($rua !== '') {
                $ruas[$rua] = ($ruas[$rua] ?? 0) + 1;
            }
        }

        $achados = [];
        $por = function (string $insc, string $tipo, int $prioridade, string $motivo, string $conferir) use (&$achados) {
            $achados[$insc] ??= compact('tipo', 'prioridade', 'motivo', 'conferir');
        };

        // A família: várias partes com as MESMAS medidas são frações do mesmo terreno.
        $comuns = [];
        foreach ($familias as $prefixo => $g) {
            $prefixo = (string) $prefixo;
            $iguais = [];
            foreach ($g as $x) {
                $k = self::chaveDasMedidas($x);
                $iguais[$k] = ($iguais[$k] ?? 0) + 1;
            }
            $repetidas = max($iguais);
            if (count($g) > 2 && $repetidas >= max(3, count($g) * 0.6)) {
                $comuns[$prefixo] = true;
                $faltam = count(array_filter($g, fn ($x) => isset($semLote[$x['inscricao']])));
                if ($faltam) {
                    $por($prefixo . '000', 'fracao', 2, count($g) . ' inscrições com as mesmas medidas, somando '
                        . self::m2(array_sum(array_map(fn ($x) => (float) $x['area'], $g))) . '; ' . $faltam . ' sem lote no mapa',
                        'Registrar as frações ideais do terreno');
                }
                continue;
            }
            $mae = null;
            $partes = [];
            foreach ($g as $x) {
                if (str_ends_with($x['inscricao'], '000')) { $mae = $x; } else { $partes[] = $x; }
            }
            $soma = array_sum(array_map(fn ($x) => (float) $x['area'], $partes));
            if ($mae && count($partes) > 1 && $repetidas === 1 && $soma > 0
                && min(array_map(fn ($x) => (float) $x['area'], $partes)) >= 60
                && (float) $mae['area'] >= $soma * 0.98 && self::perto((float) $mae['area'], self::pelasMedidas($mae))) {
                $por($mae['inscricao'], 'mae_sem_baixa', 2, 'A .000 continua com ' . self::m2((float) $mae['area'])
                    . ' e as outras ' . count($partes) . ' somam ' . self::m2($soma), 'Baixar ou corrigir a área da .000');
            }
        }

        // "Não cabe" em boa parte do bairro é o jeito daquele cadastro (condomínio), não digitação.
        $naoCabem = count(array_filter($ativos, fn ($x) => self::naoCabe($x)));
        $padrao = count($ativos) > 20 && $naoCabem > count($ativos) * self::PADRAO_DO_BAIRRO;

        foreach ($ativos as $insc => $x) {
            $insc = (string) $insc;
            if (isset($achados[$insc])) {
                continue;
            }
            $area = (float) ($x['area'] ?? 0);
            $med = self::pelasMedidas($x);
            $comum = isset($comuns[substr($insc, 0, 12)]);

            if ($area <= 0) {
                $por($insc, 'sem_area', 2, 'Área do terreno zerada ou vazia', 'Preencher a área do terreno');
                continue;
            }
            // Fração: as medidas são do terreno todo, e a área é só a parte dela.
            if (! $comum && ! self::dividePedaco($x, $familias[substr($insc, 0, 12)])) {
                if ($med <= 0) {
                    $por($insc, 'sem_medidas', 2, 'Falta frente, fundo ou algum dos lados', 'Completar as medidas do terreno');
                } elseif (self::digitoTrocado($area, $med)) {
                    $por($insc, 'digito', 1, 'As medidas dão ' . self::m2($med) . ' e o cadastro diz ' . self::m2($area), 'Área do terreno');
                } elseif (self::naoCabe($x)) {
                    $por($insc, 'nao_cabe', $padrao ? 3 : 1, 'Nem o retângulo das maiores medidas (' . self::m2(self::maiorRetangulo($x))
                        . ') chega aos ' . self::m2($area) . ' do cadastro', $padrao
                        ? 'O bairro inteiro é assim: ver como as medidas foram lançadas' : 'Área ou medidas do terreno');
                }
            }
            if (isset($achados[$insc]) || $comum) {
                continue;
            }

            if (isset($semLote[$insc])) {
                $original = str_ends_with($insc, '000');
                $por($insc, 'sem_lote', $original ? 3 : 2, 'Inscrição ativa de ' . self::m2($area) . ' sem lote no mapa',
                    $original ? 'Falta desenhar, ou a inscrição devia estar baixada' : 'É fração ideal, desmembramento ou falta baixar?');
            } elseif (($d = $areas[$insc] ?? null) && $d['desenho'] !== null && abs($d['desenho'] - $area) > 1) {
                $des = (float) $d['desenho'];
                if (self::dividePedaco($x, $familias[substr($insc, 0, 12)])) {
                    $por($insc, 'fracao', 2, 'Tem ' . self::m2($area) . ' e divide com outra inscrição o mesmo terreno de '
                        . self::m2($med), 'É fração ideal das duas? Registrar');
                } elseif ($med > 0 && abs($med - $des) <= max(0.6, $des * 0.001)) {
                    $por($insc, 'area_errada', abs($med - $area) > 20 ? 1 : 2, 'O mapa (' . self::m2($des) . ') bate com as medidas ('
                        . self::m2($med) . '); a área cadastrada, ' . self::m2($area) . ', é que difere', 'Área do terreno');
                } elseif ($med > 0 && abs($med - $area) <= max(1, $area * 0.005)) {
                    $por($insc, 'mapa_diferente', 3, 'Medidas e área do cadastro batem entre si (' . self::m2($area)
                        . '); o desenho tem ' . self::m2($des), 'Planta ou medição: o erro pode ser do mapa');
                } else {
                    $por($insc, 'nada_bate', 3, 'Mapa ' . self::m2($des) . ', medidas ' . ($med > 0 ? self::m2($med) : 'incompletas')
                        . ', área do cadastro ' . self::m2($area), 'Planta ou medição');
                }
            } elseif (! $conferido && $med > 0 && ! self::dividePedaco($x, $familias[substr($insc, 0, 12)])
                && (($area > $med * 1.01 && $area - $med > 1) || $area < $med * 0.8)) {
                // Com o bairro conferido, quem fala da área é a comparação com o desenho.
                $por($insc, 'area_estranha', 3, 'As medidas dão ' . self::m2($med) . ' e o cadastro diz ' . self::m2($area),
                    'Terreno irregular ou área digitada errada');
            }

            $rua = trim((string) ($x['logradouro'] ?? ''));
            if (count($ativos) > 300 && $rua !== '' && $ruas[$rua] <= 2) {
                $por($insc, 'rua_rara', 3, '"' . $rua . '" só aparece em ' . $ruas[$rua]
                    . ($ruas[$rua] === 1 ? ' imóvel' : ' imóveis') . ' deste bairro', 'Rua do imóvel');
            }
        }

        return $achados;
    }

    /** A área que as quatro medidas dão, ou 0 se falta alguma. */
    public static function pelasMedidas(array $x): float
    {
        [$t, $f, $d, $e] = self::medidas($x);

        return $t > 0 && $f > 0 && $d > 0 && $e > 0 ? round(($t + $f) / 2 * ($d + $e) / 2, 2) : 0.0;
    }

    /** O que identifica o estado do imóvel no cadastro: mudou, o tributário mexeu. */
    public static function assinatura(?array $x): string
    {
        return sha1($x === null ? 'ausente' : implode('|', [
            mb_strtolower(trim((string) ($x['isencao'] ?? ''))), number_format((float) ($x['area'] ?? 0), 2, '.', ''),
            ...array_map(fn ($v) => number_format($v, 2, '.', ''), self::medidas($x)), trim((string) ($x['logradouro'] ?? '')),
        ]));
    }

    private static function medidas(array $x): array
    {
        return [(float) ($x['testada'] ?? 0), (float) ($x['fundo'] ?? 0), (float) ($x['direito'] ?? 0), (float) ($x['esquerdo'] ?? 0)];
    }

    private static function chaveDasMedidas(array $x): string
    {
        return implode('|', self::medidas($x));
    }

    private static function maiorRetangulo(array $x): float
    {
        [$t, $f, $d, $e] = self::medidas($x);

        return max($t, $f) * max($d, $e);
    }

    private static function naoCabe(array $x): bool
    {
        return self::pelasMedidas($x) > 0 && (float) $x['area'] > self::maiorRetangulo($x) * 1.01 + 1;
    }

    private static function digitoTrocado(float $area, float $med): bool
    {
        foreach ([10, 100, 0.1, 0.01] as $z) {
            if (abs($area / $med / $z - 1) < 0.03) {
                return true;
            }
        }

        return false;
    }

    /** Tem irmão com as mesmas medidas e a área é só uma parte delas: divide o mesmo pedaço de terra. */
    private static function dividePedaco(array $x, array $familia): bool
    {
        $med = self::pelasMedidas($x);
        if ($med <= 0 || (float) $x['area'] >= $med * 0.9) {
            return false;
        }
        foreach ($familia as $y) {
            if ($y['inscricao'] !== $x['inscricao'] && self::chaveDasMedidas($y) === self::chaveDasMedidas($x)) {
                return true;
            }
        }

        return false;
    }

    private static function perto(float $a, float $b): bool
    {
        return $b > 0 && abs($a - $b) <= max(1, $b * 0.01);
    }

    private static function m2(float $v): string
    {
        return number_format($v, 2, ',', '.') . ' m²';
    }
}
