<?php

namespace App\Console\Commands;

use App\Models\Lote;
use App\Services\ZoneamentoDosLotes;
use Illuminate\Console\Command;

/**
 * Sem arquivo, confere: por bairro, quantos lotes ativos têm uma zona, mais de
 * uma ou nenhuma. Com arquivo, carrega a lei no molde de
 * database/data/zoneamento-lei-497-1998.csv.
 */
class Zoneamento extends Command
{
    protected $signature = 'cadastro:zoneamento
        {arquivo? : CSV da lei a carregar}
        {--lei= : nome da lei, como aparece na ficha}
        {--data= : data da lei (AAAA-MM-DD); a mais nova vence}
        {--ressalva= : aviso mostrado na ficha}
        {--bairro= : confere só este bairro do desenho}';

    protected $description = 'Carrega uma lei de zoneamento ou confere quantos lotes têm zona';

    public function handle(ZoneamentoDosLotes $svc): int
    {
        if ($arquivo = $this->argument('arquivo')) {
            if (! $this->option('lei') || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->option('data'))) {
                $this->error('Informe --lei e --data=AAAA-MM-DD.');

                return self::FAILURE;
            }
            try {
                $n = $svc->carregarLei($arquivo, $this->option('lei'), $this->option('data'), $this->option('ressalva'));
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("{$n} regras gravadas.");
        }

        $conta = [];
        Lote::ativos()->when($this->option('bairro'), fn ($q, $b) => $q->where('bairro', $b))
            ->chunkById(500, function ($lotes) use (&$conta, $svc) {
                foreach ($lotes as $l) {
                    $conta[$l->bairro] ??= [0, 0, 0];
                    $conta[$l->bairro][min(2, count($svc->siglas($l)))]++;
                }
            }, 'lotes.id', 'id');
        ksort($conta);
        $this->table(['Bairro', 'Uma zona', 'Mais de uma', 'Sem zona'],
            array_map(fn ($b, $c) => [$b, $c[1], $c[2], $c[0]], array_keys($conta), $conta));

        return self::SUCCESS;
    }
}
