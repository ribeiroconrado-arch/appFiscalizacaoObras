<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * O MINI MAPA DO RELATÓRIO (13/12/2026): a foto de satélite em volta de um
 * ponto, com o marcador no meio, numa imagem só — o papel não tem mapa vivo.
 *
 * São os mesmos quadros de satélite do mapa do sistema (Esri), juntados aqui
 * com o GD. O zoom é 17, o último que a Esri tem em Primavera do Leste
 * (mapa.js › satelite). A imagem fica guardada: o relatório reimpresso não
 * depende da internet, e mostra o mesmo lugar.
 */
class MapaEstatico
{
    private const ZOOM = 17;
    private const LADO = 256;
    private const URL = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/%d/%d/%d';

    /** @return string|null a imagem em data-URI; null se não deu para buscar (o relatório sai com as coordenadas) */
    public function imagem(float $lat, float $lng, int $w = 900, int $h = 240): ?string
    {
        $disco = Storage::disk('private');
        $arq = sprintf('mapas-estaticos/%s.jpg', sha1(sprintf('%.6f|%.6f|%d|%d|%d', $lat, $lng, self::ZOOM, $w, $h)));
        if (! $disco->exists($arq)) {
            try {
                $jpg = $this->montar($lat, $lng, $w, $h);
            } catch (\Throwable $e) {
                report($e);
                $jpg = null;
            }
            if ($jpg === null) {
                return null;
            }
            $disco->put($arq, $jpg);
        }

        return 'data:image/jpeg;base64,' . base64_encode($disco->get($arq));
    }

    private function montar(float $lat, float $lng, int $w, int $h): ?string
    {
        // Mercator: o ponto em pixels do mundo inteiro neste zoom.
        $mundo = self::LADO * 2 ** self::ZOOM;
        $x = ($lng + 180) / 360 * $mundo;
        $s = sin(deg2rad($lat));
        $y = (0.5 - log((1 + $s) / (1 - $s)) / (4 * M_PI)) * $mundo;
        $x0 = $x - $w / 2;
        $y0 = $y - $h / 2;

        $quadros = [];
        for ($i = intdiv((int) $x0, self::LADO); $i * self::LADO < $x0 + $w; $i++) {
            for ($j = intdiv((int) $y0, self::LADO); $j * self::LADO < $y0 + $h; $j++) {
                $quadros["$i/$j"] = [$i, $j];
            }
        }
        $r = Http::pool(fn (Pool $p) => array_map(
            fn ($k, $q) => $p->as($k)->timeout(6)->connectTimeout(4)->get(sprintf(self::URL, self::ZOOM, $q[1], $q[0])),
            array_keys($quadros), $quadros
        ));

        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 226, 230, 226));
        foreach ($quadros as $k => [$i, $j]) {
            $resp = $r[$k] ?? null;
            $t = $resp instanceof \Illuminate\Http\Client\Response && $resp->ok() ? @imagecreatefromstring($resp->body()) : false;
            // Mapa com buraco engana mais do que a falta dele.
            if (! $t) {
                return null;
            }
            imagecopy($img, $t, (int) round($i * self::LADO - $x0), (int) round($j * self::LADO - $y0), 0, 0, self::LADO, self::LADO);
        }
        $this->marcador($img, intdiv($w, 2), intdiv($h, 2));

        ob_start();
        imagejpeg($img, null, 82);

        return ob_get_clean();
    }

    /** A gota vermelha com a ponta no lugar exato. */
    private function marcador(\GdImage $img, int $x, int $y): void
    {
        $branco = imagecolorallocate($img, 255, 255, 255);
        $verm = imagecolorallocate($img, 200, 30, 30);
        imageantialias($img, true);
        foreach ([[$branco, 17, 46], [$verm, 14, 42]] as [$cor, $raio, $alto]) {
            imagefilledpolygon($img, [$x - (int) ($raio * .86), $y - $alto + $raio + 6, $x + (int) ($raio * .86), $y - $alto + $raio + 6, $x, $y], $cor);
            imagefilledellipse($img, $x, $y - 30, $raio * 2, $raio * 2, $cor);
        }
        imagefilledellipse($img, $x, $y - 30, 11, 11, $branco);
    }
}
