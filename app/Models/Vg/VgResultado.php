<?php

namespace App\Models\Vg;

use Illuminate\Support\Str;

/**
 * OS RESULTADOS DA VISTORIA (13/12/2026) — um lugar só para a lista e para o
 * que cada um quer dizer.
 *
 * A vistoria guarda a conclusão por escrito, como o fiscal a escolheu: registro
 * antigo continua dizendo o que dizia. O que o resto do sistema precisa — a
 * cor, o status do imóvel, o "Regular" que libera ato cadastral — é a SITUAÇÃO,
 * e ela é lida das palavras, aqui.
 *
 *   irregular    "irregular", "não apto", "não deferido"/"indeferido",
 *                "procedente" (a denúncia confirmou o problema);
 *   acompanhar   "com ressalvas", "em acompanhamento", "pendente…";
 *   não localiz. "não localizado";
 *   regular      "regular", "apto…", "deferido", "resolvido", "improcedente",
 *                "não constatado";
 *   acompanhar   qualquer outra — na dúvida, não se diz regular.
 */
final class VgResultado
{
    /**
     * Os resultados que toda vistoria do módulo oferece, além dos do modelo.
     * Só em Posturas (pedido de 13/12/2026); em Obras valem os do modelo.
     */
    public const PADRAO = [
        'posturas' => ['Regular', 'Irregular', 'Pendente de atendimento', 'Apto', 'Não apto', 'Deferido', 'Não deferido', 'Resolvido'],
    ];

    public static function situacao(?string $conclusao): string
    {
        $c = self::chave($conclusao);

        return match (true) {
            str_contains($c, 'ressalva') || str_contains($c, 'acompanhamento') || str_starts_with($c, 'pendente') => 'em_acompanhamento',
            str_contains($c, 'nao localizado') => 'nao_localizado',
            str_contains($c, 'irregular') || str_starts_with($c, 'nao apto') || $c === 'nao deferido' || $c === 'indeferido' || $c === 'procedente' => 'irregular',
            $c === 'regular' || str_starts_with($c, 'apto') || in_array($c, ['deferido', 'resolvido', 'improcedente', 'nao constatado'], true) => 'regular',
            default => 'em_acompanhamento',
        };
    }

    /**
     * O que o fiscal pode escolher: primeiro os do modelo, depois os do módulo.
     * "não apto" e "Não Apto" são o mesmo resultado, e vale a escrita do modelo.
     *
     * @param  list<string>  $doModelo
     * @return list<array{nome:string, situacao:string, do_modelo:bool}>
     */
    public static function opcoes(string $modulo, array $doModelo): array
    {
        $vistos = [];
        foreach ([[$doModelo, true], [self::PADRAO[$modulo] ?? [], false]] as [$lista, $doModeloMesmo]) {
            foreach ($lista as $nome) {
                $vistos[self::chave($nome)] ??= ['nome' => $nome, 'situacao' => self::situacao($nome), 'do_modelo' => $doModeloMesmo];
            }
        }

        return array_values($vistos);
    }

    private static function chave(?string $s): string
    {
        return Str::of((string) $s)->ascii()->lower()->squish()->value();
    }
}
