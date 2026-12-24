<?php

namespace App\Console\Commands;

use App\Services\RastreadorDeLeis;
use Illuminate\Console\Command;

class RastrearLeis extends Command
{
    protected $signature = 'cadastro:rastrear-leis';

    protected $description = 'Procura na Câmara e no Dioprima o que mexe no zoneamento e nas leis cadastradas';

    public function handle(RastreadorDeLeis $svc): int
    {
        $saida = self::SUCCESS;
        foreach (['a Câmara' => fn () => $svc->rastrear(), 'o Dioprima' => fn () => $svc->rastrearDiario(1000)['avisos']] as $onde => $rodar) {
            try {
                $n = $rodar();
                $this->info(ucfirst($onde) . ': ' . ($n ? "{$n} aviso(s) novo(s)." : 'nada novo.'));
            } catch (\Throwable $e) {
                $this->error("Não foi possível consultar {$onde}: " . $e->getMessage());
                $saida = self::FAILURE;
            }
        }
        foreach ($svc->comAviso() as $l) {
            $this->line("{$l->data}  {$l->titulo} [{$l->situacao}; {$l->motivo}]\n            {$l->ementa}\n            " . $svc::endereco($l));
        }

        foreach ($svc->edicoesIlegiveis() as $e) {
            $this->warn("Não lida: {$e->titulo} ({$e->erro})  {$e->url}");
        }

        return $saida;
    }
}
