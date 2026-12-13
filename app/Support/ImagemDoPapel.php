<?php

namespace App\Support;

/**
 * A FOTO NO TAMANHO DO PAPEL (13/12/2026): o PDF levava a foto inteira
 * (1600 px) para caber num quadro de 6 cm, e um relatório de 30 fotos passava
 * de 15 MB. Aqui ela é reduzida à largura em que será impressa.
 */
final class ImagemDoPapel
{
    /** Bytes da imagem → JPEG reduzido. O que o GD não abrir volta como veio. */
    public static function reduzir(string $bytes, int $lado, int $qualidade = 74): string
    {
        $o = @imagecreatefromstring($bytes);
        if (! $o) {
            return $bytes;
        }
        $w = imagesx($o);
        $h = imagesy($o);
        $e = min(1, $lado / max($w, $h));
        $nw = max(1, (int) round($w * $e));
        $nh = max(1, (int) round($h * $e));
        $n = imagecreatetruecolor($nw, $nh);
        imagefill($n, 0, 0, imagecolorallocate($n, 255, 255, 255));   // PNG transparente sobre branco
        imagecopyresampled($n, $o, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($n, null, $qualidade);

        return ob_get_clean() ?: $bytes;
    }
}
