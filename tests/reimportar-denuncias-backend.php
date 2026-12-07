<?php
// Diagnóstico local, numa transação DESFEITA no fim: rodar de novo a
// importação de denúncias do Posturas traz o que é novo lá sem desfazer o que
// foi feito aqui.
//
//   php tests/reimportar-denuncias-backend.php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Posturas\Importacao\ClienteSupabase;
use App\Posturas\Importacao\ImportadorPosturas;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $c, string $o): void { global $ok; if (! $c) { throw new RuntimeException('FALHOU: ' . $o); } $ok++; echo "  ok  {$o}\n"; }

class SupabaseDeMentira extends ClienteSupabase
{
    public array $linhas = [];
    public function __construct() {}
    public function todas(string $tabela, string $select = '*', ?string $ordem = null): array { return $this->linhas; }
}

$den = fn (string $id, string $prot, array $x = []) => $x + [
    'id' => $id, 'protocolo' => $prot, 'data' => '2026-11-20T22:10', 'agente' => 'Fulano de Teste', 'matricula' => '1',
    'logradouro' => 'RUA TESTE', 'numero' => '10', 'bairro' => 'CENTRO', 'fonte_sonora' => 'Residência',
    'tratativa' => null, 'obs' => null, 'logs' => [], 'criado_em' => '2026-11-21T01:10:00+00:00', 'atualizado_em' => '2026-11-21T01:10:00+00:00',
];
$log = fn (string $ts, string $acao) => ['ts' => $ts, 'agente' => 'X', 'mat' => '', 'acao' => $acao, 'mudancas' => []];
$aqui = fn (string $id) => DB::table('denuncias')->where('origem_id', $id)->first();

DB::beginTransaction();
try {
    $sb = new SupabaseDeMentira();
    $u = 'teste-reimp-';
    $sb->linhas = [$den($u . 'a', 'ZZ9001-0'), $den($u . 'b', 'ZZ9002-1'), $den($u . 'c', 'ZZ9003-2'), $den($u . 'd', 'ZZ9004-3')];
    (new ImportadorPosturas($sb))->importar(['denuncias']);
    confere(DB::table('denuncias')->where('origem_id', 'like', $u . '%')->count() === 4, 'primeira carga: 4 denúncias');

    // Aqui: b é editada (tratativa) e d é cancelada — cada uma com seu log.
    DB::table('denuncias')->where('origem_id', $u . 'b')->update(['tratativa' => 'Notificado', 'updated_at' => now(),
        'logs' => json_encode([$log('2026-12-01T10:00:00-04:00', 'EDIÇÃO')])]);
    DB::table('denuncias')->where('origem_id', $u . 'd')->update(['tratativa' => 'Cancelado', 'updated_at' => now(),
        'logs' => json_encode([$log('2026-12-01T11:00:00-04:00', 'CANCELAMENTO')])]);
    $loteAntes = DB::table('denuncias')->where('origem_id', $u . 'a')->value('lote_id');

    // Lá: a ganha observação; d também é editada lá (conflito); e é nova.
    $sb->linhas = [
        $den($u . 'a', 'ZZ9001-0', ['obs' => 'LANÇADO DEPOIS', 'tratativa' => 'Orientado', 'atualizado_em' => '2026-12-02T12:00:00+00:00',
            'logs' => [$log('2026-12-02T08:00:00', 'EDIÇÃO')]]),
        $den($u . 'b', 'ZZ9002-1'),
        $den($u . 'c', 'ZZ9003-2'),
        $den($u . 'd', 'ZZ9004-3', ['tratativa' => 'Orientado', 'atualizado_em' => '2026-12-02T13:00:00+00:00', 'logs' => [$log('2026-12-02T09:00:00', 'EDIÇÃO')]]),
        $den($u . 'e', 'ZZ9005-4', ['data' => '2026-12-02T23:30']),
    ];
    $imp = new ImportadorPosturas($sb);
    $imp->importar(['denuncias']);
    $rel = $imp->relatorio['denuncias'];

    confere($aqui($u . 'e') !== null, 'a denúncia nova lá entra');
    confere($aqui($u . 'a')->obs === 'LANÇADO DEPOIS' && $aqui($u . 'a')->tratativa === 'Orientado', 'a mudada só lá recebe o que foi lançado');
    confere($aqui($u . 'a')->lote_id === $loteAntes, 'o lote apontado aqui não é mexido');
    confere($aqui($u . 'b')->tratativa === 'Notificado', 'a editada aqui fica como está');
    confere($aqui($u . 'd')->tratativa === 'Cancelado', 'a cancelada aqui continua cancelada, mesmo mudada lá');
    confere($rel['novos'] === 1 && $rel['atualizados'] === 1 && $rel['ignorados'] === 3, 'relatório: 1 nova, 1 atualizada, 3 sem mudança');
    confere((bool) collect($imp->avisos)->first(fn ($a) => str_contains($a, 'ZZ9004-3') && str_contains($a, 'E no Posturas')), 'o conflito sai no aviso');
    confere((bool) collect($imp->avisos)->first(fn ($a) => str_contains($a, 'ZZ9002-1') && str_contains($a, 'ficaram como estão')), 'a mantida sai no aviso');

    $imp = new ImportadorPosturas($sb);
    $imp->importar(['denuncias']);
    confere($imp->relatorio['denuncias']['atualizados'] === 0 && $imp->relatorio['denuncias']['novos'] === 0, 'rodar de novo não muda nada');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
}
