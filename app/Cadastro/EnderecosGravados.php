<?php

namespace App\Cadastro;

use App\Support\InscricaoImobiliaria;
use Illuminate\Support\Facades\DB;

/**
 * O endereço do imóvel (rua, número e bairro), GRAVADO no lote a partir do
 * cadastro municipal (01/12/2026, pedido dele).
 *
 * O lote vem do desenho, que não tem rua. O imóvel do cadastro é achado pela
 * INSCRIÇÃO — a mesma da aba BCI (BairrosDoDesenho::inscricaoDe) —, e o
 * endereço dele fica em `endereco_logradouro`, `endereco_numero` e
 * `endereco_bairro`, como o cadastro escreve: o tipo da rua (R., AV.) continua
 * completado só na leitura (TipoDoLogradouro), ver doLote().
 *
 * `endereco_inscricao` é a inscrição para a qual o endereço foi conferido. É o
 * que impede o lote que mudou de quadra ou de número de seguir com o endereço
 * do imóvel anterior, e o que dispensa reconferir a cada abertura do mapa:
 *   - achou imóvel com endereço → grava os três juntos (nunca um pedaço de um
 *     imóvel com um pedaço de outro);
 *   - não achou, e a inscrição é a mesma → fica o último endereço conhecido;
 *   - não achou, e a inscrição mudou → apaga: era de outro imóvel.
 *
 * Quem chama: o fim da carga mensal (todos os lotes), a inscrição regravada
 * (InscricoesGravadas) e o mapa, para o que estiver desatualizado.
 *
 * Vai por DB::table, e não pelo modelo, pela razão de InscricoesGravadas: são
 * milhares de linhas, e a causa já está na trilha.
 */
class EnderecosGravados
{
    /** O que se lê do lote: as partes da inscrição e o endereço atual. */
    private const CAMPOS = ['id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'inscricao_imobiliaria',
        'inscricao_montada', 'endereco_logradouro', 'endereco_numero', 'endereco_bairro', 'endereco_inscricao'];

    public function __construct(private ?BairrosDoDesenho $bairros = null)
    {
        $this->bairros ??= new BairrosDoDesenho();
    }

    /**
     * Confere e grava o endereço dos lotes dados (todos, se nulo).
     *
     * @param  array<int,int>|null  $ids
     * @return int quantos lotes mudaram
     */
    public function gravar(?array $ids = null): int
    {
        $total = 0;
        if ($ids !== null) {
            foreach (array_chunk(array_values(array_unique($ids)), 1000) as $parte) {
                $total += $this->conferir(DB::table('lotes')->whereIn('id', $parte)->get(self::CAMPOS));
            }

            return $total;
        }
        DB::table('lotes')->select(self::CAMPOS)->chunkById(1000, function ($linhas) use (&$total) {
            $total += $this->conferir($linhas);
        });

        return $total;
    }

    /**
     * Dos lotes já lidos (com `endereco_inscricao`), os que a inscrição atual
     * ainda não conferiu. Só compara, não vai ao banco.
     *
     * @param  iterable<object>  $linhas
     * @return array<int,int> ids
     */
    public function desatualizados(iterable $linhas): array
    {
        $ids = [];
        foreach ($linhas as $l) {
            $insc = $this->inscricao($l);
            if ($insc !== null && $insc !== $l->endereco_inscricao) {
                $ids[] = (int) $l->id;
            }
        }

        return $ids;
    }

    /**
     * O endereço a mostrar, com o tipo da rua completado. Endereço conferido
     * para outra inscrição não é deste imóvel, e não sai.
     *
     * @return array{logradouro:?string, numero_predial:?string, endereco_bairro:?string}
     */
    public function doLote(object $l): array
    {
        $insc = $this->inscricao($l);
        if ($insc !== null && $insc !== ($l->endereco_inscricao ?? null)) {
            return ['logradouro' => null, 'numero_predial' => null, 'endereco_bairro' => null];
        }

        return [
            'logradouro'      => $l->endereco_logradouro === null ? null
                : TipoDoLogradouro::completar($l->endereco_logradouro, $l->endereco_bairro, $insc === null ? null : substr($insc, 2, 3)),
            'numero_predial'  => $l->endereco_numero,
            'endereco_bairro' => $l->endereco_bairro,
        ];
    }

    private function inscricao(object $l): ?string
    {
        return InscricaoImobiliaria::normalizar($this->bairros->inscricaoDe($l));
    }

    /** @param iterable<object> $linhas */
    private function conferir(iterable $linhas): int
    {
        $porId = [];
        foreach ($linhas as $l) {
            // Sem inscrição não há o que conferir: fica o que se sabia.
            if (($insc = $this->inscricao($l)) !== null) {
                $porId[(int) $l->id] = [$l, $insc];
            }
        }
        $cadastro = $this->cadastro(array_column($porId, 1));

        $mudou = [];
        foreach ($porId as $id => [$l, $insc]) {
            $novo = $cadastro[$insc] ?? ($l->endereco_inscricao === $insc
                ? [$l->endereco_logradouro, $l->endereco_numero, $l->endereco_bairro]
                : [null, null, null]);
            $novo[] = $insc;
            if ($novo !== [$l->endereco_logradouro, $l->endereco_numero, $l->endereco_bairro, $l->endereco_inscricao]) {
                $mudou[$id] = $novo;
            }
        }
        $this->persistir($mudou);

        return count($mudou);
    }

    /**
     * @param  array<int,string>  $inscricoes  15 dígitos
     * @return array<string, array{0:?string,1:?string,2:?string}> só as que têm endereço
     */
    private function cadastro(array $inscricoes): array
    {
        if (! $inscricoes) {
            return [];
        }
        $achados = [];
        // Presente antes do ausente: se a inscrição está gravada com e sem
        // pontos, vale a que continua na planilha.
        $linhas = DB::table('cadastro_externo_imoveis')->whereIn('insc_digitos', array_values(array_unique($inscricoes)))
            ->orderByRaw('ausente_desde_carga_id IS NOT NULL')->orderBy('id')
            ->get(['insc_digitos', 'logradouro', 'numero_predial', 'nome_bairro']);
        foreach ($linhas as $c) {
            $rua = self::texto($c->logradouro);
            // Endereço é a RUA. Só o bairro não localiza, e o número sozinho
            // não quer dizer nada.
            if ($rua === null) {
                continue;
            }
            $numero = self::texto($c->numero_predial);
            if ($numero !== null && ctype_digit($numero)) {
                $numero = ltrim($numero, '0') ?: null;   // "0000" é sem número
            }
            $achados[$c->insc_digitos] ??= [$rua, $numero, self::texto($c->nome_bairro)];
        }

        return $achados;
    }

    private static function texto(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' || $v === '-' ? null : $v;
    }

    /** @param array<int, array{0:?string,1:?string,2:?string,3:string}> $porId */
    private function persistir(array $porId): void
    {
        foreach (array_chunk($porId, 500, true) as $parte) {
            $sets = $bind = [];
            foreach (['endereco_logradouro', 'endereco_numero', 'endereco_bairro', 'endereco_inscricao'] as $i => $coluna) {
                $casos = '';
                foreach ($parte as $id => $valores) {
                    $casos .= ' WHEN ? THEN ?';
                    array_push($bind, $id, $valores[$i]);
                }
                $sets[] = "{$coluna} = CASE id{$casos} END";
            }
            $ids = array_keys($parte);
            // `updated_at` não muda: o lote é o mesmo, quem mudou foi o cadastro.
            DB::update('UPDATE lotes SET ' . implode(', ', $sets)
                . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [...$bind, ...$ids]);
        }
    }
}
