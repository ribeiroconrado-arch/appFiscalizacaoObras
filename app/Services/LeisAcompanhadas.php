<?php

namespace App\Services;

use App\Models\Legislacao;
use App\Models\Parametro;
use Illuminate\Support\Str;

/**
 * O QUE INTERESSA A CADA MÓDULO (24/12/2026).
 *
 * Diz, pela ementa de uma lei, decreto ou projeto, se ele mexe numa lei
 * cadastrada em Parâmetros > Legislação, trata de assunto do módulo ou traz uma
 * das palavras que o administrador pôs no campo do rastreador, na mesma aba. São
 * regras de texto, calibradas com todas as leis da Câmara: não há IA aqui, e
 * por isso o aviso pede leitura em vez de dizer o que mudou.
 */
final class LeisAcompanhadas
{
    /** Assuntos de cada módulo, em texto sem acento e minúsculo. */
    private const ASSUNTOS = [
        'obras' => '/codigo de obras|\bedifica(cao|coes)\b|habite-se|alvara de construcao|(licenca|licenciamento) (de|para) (obra|construc)'
            . '|construcoes? (irregular|clandestin)|regularizacao (de |das )?(edific|constru|obra|fundiaria)|\bcalcadas?\b|passeios? publicos?'
            . '|\bcondominios?\b|\bmuros?\b|projetos? (arquitetonic|de construc)|\bdemolic|(desmembramento|desdobro|fracionamento) d|fiscaliza\w+ (de|das) obras/',
        'posturas' => '/codigo de posturas|posturas municipais|perturbacao|sossego|poluicao (sonora|visual)|\bruidos?\b|som automotivo|sonoriza'
            . '|fogos de artificio|ambulante|comercio eventual|food ?truck|feiras? livres?|\bresiduos\b|entulho|\blixo\b|cacamba'
            . '|limpeza (de|dos) (terreno|lote|imove)|terrenos? baldios?|queimada|outdoor|publicidade (em|visual|sonora|ao ar livre)'
            . '|alvara de (funcionamento|localizacao)|horario de funcionamento|animais (soltos|de grande)|maus[- ]tratos|\bbares\b'
            . '|ocupacao d[eo]\w* (calcada|passeio|espaco publico|logradouro)/',
    ];

    private const UPF = '/\bupf\b|unidade padrao fiscal/';

    /** Estão em quase toda ementa: como critério, avisariam de tudo. */
    private const GENERICAS = ['lei', 'leis', 'lei municipal', 'decreto', 'projeto', 'projeto de lei', 'artigo', 'artigos', 'municipal', 'municipio',
        'prefeitura', 'primavera', 'primavera do leste', 'mato grosso', 'dispoe', 'dispoe sobre', 'altera', 'outras providencias', 'providencias'];

    private const TIPOS = ['lei' => 'Lei', 'lc' => 'Lei Complementar', 'decreto' => 'Decreto'];

    /** @var list<array{id:int,modulo:string,tipo:string,numero:int,ano:?int,rotulo:string}>|null */
    private ?array $referencias = null;

    /**
     * Os números das leis ativas. Um cadastro pode ter mais de um:
     * "Lei 1.420/14 e Dec. 1.450/14".
     */
    public function referencias(): array
    {
        return $this->referencias ??= Legislacao::where('ativa', true)->orderBy('id')->get()
            ->flatMap(fn (Legislacao $l) => array_map(
                fn (array $r) => ['id' => $l->id, 'modulo' => $l->modulo] + $r,
                self::numeros((string) $l->numero, (string) $l->nome, (int) $l->ano ?: null),
            ))->all();
    }

    /** As palavras do administrador. @return list<string> */
    public static function palavras(string $modulo): array
    {
        return json_decode((string) Parametro::get("rastreador_palavras.$modulo", '[]'), true) ?: [];
    }

    /** @param list<string> $palavras */
    public static function gravarPalavras(string $modulo, array $palavras): void
    {
        $unicas = [];
        foreach ($palavras as $p) {
            $unicas[self::simples($p)] ??= Str::squish($p);
        }
        Parametro::set("rastreador_palavras.$modulo", json_encode(array_values($unicas), JSON_UNESCAPED_UNICODE));
    }

    /** Por que a palavra não serve de critério; null quando serve. */
    public static function recusa(string $palavra): ?string
    {
        $t = self::simples($palavra);

        return match (true) {
            strlen(preg_replace('/[^a-z]/', '', $t)) < 3 => "“{$palavra}” é curta demais: use pelo menos três letras.",
            in_array($t, self::GENERICAS, true)          => "“{$palavra}” aparece em quase toda lei. Use uma palavra mais específica.",
            default                                      => null,
        };
    }

    /** Palavra inteira, sem ligar para acento nem maiúscula, no singular ou no plural. */
    private static function traz(string $simples, string $palavra): bool
    {
        $partes = array_map(fn ($p) => match (true) {
            str_ends_with($p, 'ao')                                => preg_quote(substr($p, 0, -2), '/') . '(?:ao|aos|oes|aes)',
            strlen($p) > 3 && (bool) preg_match('/[aeou]l$/', $p)  => preg_quote(substr($p, 0, -1), '/') . '(?:l|is)',
            strlen($p) > 3 && str_ends_with($p, 'm')               => preg_quote(substr($p, 0, -1), '/') . '(?:m|ns)',
            default                                                => preg_quote($p, '/') . '(?:e?s)?',
        }, explode(' ', self::simples($palavra)));

        return (bool) preg_match('/(?<![a-z0-9])' . implode('[\s-]+', $partes) . '(?![a-z0-9])/', $simples);
    }

    /** Muda quando muda uma lei ou uma palavra: é hora de olhar para trás. */
    public function digital(): string
    {
        $this->referencias = null;

        return sha1(json_encode([self::ASSUNTOS, $this->referencias(), array_map(self::palavras(...), array_keys(self::ASSUNTOS))]));
    }

    /** @return list<array{tipo:string,numero:int,ano:?int,rotulo:string}> */
    public static function numeros(string $numero, string $nome, ?int $ano): array
    {
        $achados = [];
        $por = function (string $tipo, string $n, ?int $ano) use (&$achados) {
            $n = (int) str_replace('.', '', $n);
            $achados["$tipo-$n"] ??= ['tipo' => $tipo, 'numero' => $n, 'ano' => $ano,
                'rotulo' => self::TIPOS[$tipo] . ' ' . number_format($n, 0, '', '.') . ($ano ? "/$ano" : '')];
        };
        foreach ([$numero, $nome] as $t) {
            $t = self::simples($t);
            preg_match_all('~(\d[\d.]*)\s*/\s*(\d{4}|\d{2})\b~', $t, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $a = (int) $x[2][0];
                $por(self::tipo(substr($t, 0, $x[1][1])) ?? 'lei', $x[1][0], $a > 99 ? $a : ($a < 50 ? 2000 + $a : 1900 + $a));
            }
        }
        // "1.420" ou "Lei nº 723", com o ano no campo próprio.
        if (! $achados && preg_match('/\d[\d.]*/', $t = self::simples($numero), $m, PREG_OFFSET_CAPTURE)) {
            $por(self::tipo(substr($t, 0, $m[0][1])) ?? 'lei', $m[0][0], $ano);
        }

        return array_values($achados);
    }

    /**
     * As leis cadastradas que a ementa cita, e se ela diz que as altera.
     *
     * @return list<array{id:int,modulo:string,rotulo:string,altera:bool}>
     */
    public function citadas(string $ementa): array
    {
        $t = self::simples($ementa);
        preg_match_all('/(?<![\d.\/])\d{1,3}(?:\.\d{3})+(?!\d)|(?<![\d.\/])\d+(?![\d]|\.\d)/', $t, $m, PREG_OFFSET_CAPTURE);
        $achadas = [];
        foreach ($m[0] as [$n, $pos]) {
            $antes = substr($t, 0, $pos);
            // O número da lei vem depois de "lei nº", e não de "de" (que é o dia) nem de "art.".
            if (! preg_match('/(?:\bn[^a-z0-9\s]{0,2}o?\.?|\bleis?|\blc|complementar(?:es)?|municipa(?:l|is)|ordinarias?|\bdecretos?|\bdec\.?|\be|,)\s*$/', $antes)
                || ! ($tipo = self::tipo($antes))) {
                continue;
            }
            $ano = preg_match('~^\s*/\s*(\d{4}|\d{2})\b|^.{0,32}?\b((?:19|20)\d\d|[12]\.\d{3})\b~', substr($t, $pos + strlen($n), 44), $a)
                ? (int) str_replace('.', '', $a[2] ?? $a[1]) : null;
            foreach ($this->referencias() as $r) {
                $anoBate = $ano !== null && $r['ano'] !== null && ($ano === $r['ano'] || $ano === $r['ano'] % 100);
                // A numeração das leis é corrida: acima de 100, ano diferente é erro de digitação da ementa.
                if ($r['numero'] === (int) str_replace('.', '', $n) && $r['tipo'] === $tipo && ($anoBate || $r['numero'] >= 100)) {
                    $altera = (bool) preg_match('/alter|revog|nova reda|acresc|inclu|modific|suprim|adicion|inser|retific|substitu|prorrog|reajust|corrig/', substr($antes, -220));
                    $k = $r['id'] . $r['rotulo'];
                    $achadas[$k] = ['id' => $r['id'], 'modulo' => $r['modulo'], 'rotulo' => $r['rotulo'], 'altera' => $altera || ($achadas[$k]['altera'] ?? false)];
                }
            }
        }

        return array_values($achadas);
    }

    /** @return array<string,string> módulo => por que interessa a ele */
    public function interesse(string $ementa): array
    {
        $t = self::simples($ementa);
        $motivos = [];
        foreach (self::ASSUNTOS as $modulo => $regra) {
            $citadas = array_filter($this->citadas($ementa), fn ($c) => $c['modulo'] === $modulo);
            $palavras = array_filter(self::palavras($modulo), fn ($p) => self::traz($t, $p));
            $motivo = match (true) {
                $citadas !== [] => implode('. ', array_unique(array_map(fn ($c) => ($c['altera'] ? 'Altera ou revoga a ' : 'Cita a ')
                    . $c['rotulo'] . ', cadastrada na Legislação', $citadas))),
                $palavras !== [] => 'Traz ' . implode(' e ', array_map(fn ($p) => "“{$p}”", $palavras)) . ', do campo de palavras do rastreador',
                (bool) preg_match(self::UPF, $t) => 'Trata da UPF, que é a base das multas',
                (bool) preg_match($regra, $t)    => 'Assunto ligado a ' . config("modulos.$modulo.rotulo", $modulo),
                default                          => null,
            };
            if ($motivo) {
                $motivos[$modulo] = str_replace('a Decreto', 'o Decreto', $motivo);
            }
        }

        return $motivos;
    }

    /** O tipo do ato cujo número vem logo a seguir; null para artigo, anexo e lei de fora do município. */
    private static function tipo(string $antes): ?string
    {
        if (! preg_match('/.*\b(leis? complementar(?:es)?|lc|leis?|decretos?|dec)\b(.*)$/s', $antes, $m)
            || strlen($m[2]) > 90 || preg_match('/\bart|paragrafo|inciso|anexo|federal|estadual/', $m[2])) {
            return null;
        }

        return match (true) {
            str_contains($m[1], 'compl'), $m[1] === 'lc' => 'lc',
            str_starts_with($m[1], 'dec')                => 'decreto',
            default                                      => str_contains($m[2], 'complementar') ? 'lc' : 'lei',
        };
    }

    private static function simples(string $t): string
    {
        return Str::squish(Str::lower(Str::ascii(strtr($t, ['º' => 'o', '°' => 'o', 'ª' => 'a']))));
    }
}
