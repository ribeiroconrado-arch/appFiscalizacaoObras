<?php
// Diagnóstico local explícito: tudo roda dentro de uma transação que é
// DESFEITA no fim. Exige um bairro com lotes ativos já ligado a um código do
// cadastro (Parâmetros → Bairros).
//
//   php tests/conferencia-area-backend.php
//
// Cobre a divergência de ÁREA na conferência com o cadastro: a inscrição casa,
// mas a área do desenho tem de ser EXATAMENTE a "Área Terreno" do cadastro (ao
// centésimo de m²). A diferença não impede nada — entra na lista de
// divergências, e some quando o desenho é corrigido.

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Cadastro\BairrosDoDesenho;
use App\Cadastro\FonteDoCadastro;
use App\Cadastro\RetratoBci;
use App\Models\Lote;
use App\Services\ConferenciaComCadastro;
use App\Support\InscricaoImobiliaria;
use Illuminate\Support\Facades\DB;

$ok = 0;
function confere(bool $cond, string $o_que): void {
    global $ok;
    if (! $cond) { throw new RuntimeException('FALHOU: ' . $o_que); }
    $ok++;
    echo "  ok  {$o_que}\n";
}

$bairros = new BairrosDoDesenho();
$campos = ['id', 'bairro', 'quadra', 'numero_lote', 'desmembramento', 'inscricao_imobiliaria', 'inscricao_montada', 'importacao_id', 'area_gis_m2'];

// Um bairro ligado ao cadastro, com pelo menos quatro lotes de inscrição montável e área.
$bairro = null; $lotes = collect();
foreach (array_keys($bairros->codigos()) as $chave) {
    $nome = DB::table('lotes')->where('situacao', 'ativo')->distinct()->pluck('bairro')
        ->first(fn ($b) => BairrosDoDesenho::chave((string) $b) === $chave);
    if (! $nome) { continue; }
    $lotes = DB::table('lotes')->where('situacao', 'ativo')->where('bairro', $nome)->whereNotNull('area_gis_m2')->limit(400)->get($campos)
        ->map(fn ($l) => [$l, InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l))])
        ->filter(fn ($p) => $p[1] !== null)->unique(fn ($p) => $p[1])->values();
    if ($lotes->count() >= 4) { $bairro = $nome; break; }
}
if (! $bairro) { throw new RuntimeException('Sem bairro ligado ao cadastro, com lotes, para o teste local.'); }

/** Um cadastro de mentira: devolve as linhas que o teste montar. */
$fonte = new class implements FonteDoCadastro {
    public array $linhas = [];
    public function consultar(Lote $l): ?RetratoBci { return null; }
    public function porQueVazio(Lote $l): string { return ''; }
    public function nome(): string { return 'exportacao'; }
    public function imoveisDoBairro(string $c): iterable { return $this->linhas; }
    public function proprietarios(Lote $l): array { return []; }
    public function situacao(Lote $l): array { return ['inscricoes' => [], 'carga_id' => null, 'em' => null, 'alterado_em' => null, 'ausente_desde' => null]; }
};
$linha = fn (object $l, string $insc, ?float $area) => ['inscricao' => $insc, 'quadra' => $l->quadra, 'lote' => $l->numero_lote,
    'isencao' => 'Normal', 'area_terreno_m2' => $area, 'endereco' => null];

// O centésimo só é divergência em lote de medidas INTEIRAS; no de medidas
// quebradas é arredondamento (26/10/2026). Um de cada, pela geometria real.
$quebrada = function (object $l): bool {
    $gj = DB::table('lotes')->where('id', $l->id)->selectRaw('ST_AsGeoJSON(geom) g')->value('g');
    return ConferenciaComCadastro::temMedidaQuebrada(App\Support\GeometriaPlana::projetar(json_decode($gj, true)['coordinates'][0]));
};
$iInteira = $lotes->search(fn ($p) => ! $quebrada($p[0]));
$iQuebrada = $lotes->search(fn ($p) => $quebrada($p[0]));
if ($iInteira === false || $iQuebrada === false || $lotes->count() < 5) {
    throw new RuntimeException('O bairro do teste precisa de lotes de medidas inteiras e quebradas.');
}
$resto = $lotes->except([$iInteira, $iQuebrada])->values();

DB::beginTransaction();
try {
    [$igual, $inscIgual]       = $resto[0];   // área idêntica à do cadastro
    [$centavo, $inscCentavo]   = $lotes[$iInteira];   // um centésimo de diferença, medidas inteiras
    [$arred, $inscArred]       = $lotes[$iQuebrada];  // 0,02 m², medidas quebradas: arredondamento
    [$maior, $inscMaior]       = $resto[1];   // cadastro bem maior
    [$semArea, $inscSemArea]   = $resto[2];   // cadastro não informa a área

    // Área do desenho com casas além do centésimo: o que conta é o valor arredondado.
    DB::table('lotes')->where('id', $igual->id)->update(['area_gis_m2' => 360.004]);
    DB::table('lotes')->where('id', $centavo->id)->update(['area_gis_m2' => 250.00]);
    DB::table('lotes')->where('id', $maior->id)->update(['area_gis_m2' => 300.50]);
    DB::table('lotes')->where('id', $arred->id)->update(['area_gis_m2' => 231.21]);
    $fonte->linhas = [
        $linha($igual, $inscIgual, 360.00),
        $linha($centavo, $inscCentavo, 250.01),
        $linha($arred, $inscArred, 231.23),
        $linha($maior, $inscMaior, 312.00),
        $linha($semArea, $inscSemArea, null),
    ];

    echo "Conferir: a área tem de ser exata\n";
    $svc = app(ConferenciaComCadastro::class);
    $r = $svc->conferirBairro($bairro, $fonte, 'Cadastro de teste');
    $dif = collect($r['area_diferente'])->keyBy('lote_id');
    confere($r['casaram'] === 5, 'os cinco lotes casam pela inscrição');
    confere(! $dif->has($arred->id) && $r['area_arredondamento'] === 1,
        'medidas quebradas: 0,02 m² é arredondamento — não é divergência, e conta à parte');
    confere(! $dif->has($igual->id), 'área igual ao centésimo (360,004 e 360,00) NÃO é divergência');
    confere($dif->has($centavo->id) && $dif[$centavo->id]['diferenca'] === -0.01
        && $dif[$centavo->id]['area_desenho'] === 250.0 && $dif[$centavo->id]['area_cadastro'] === 250.01,
        'medidas inteiras: um centésimo de m² já é divergência, com as duas áreas e a diferença');
    confere($dif->has($maior->id) && $dif[$maior->id]['diferenca'] === -11.5, 'diferença grande também, com o valor certo');
    confere(! $dif->has($semArea->id) && $r['sem_area_no_cadastro'] === 1, 'cadastro sem a área do terreno: não compara, e conta à parte');
    $outros = count($r['nao_encontrados']) + count($r['inativos']) + count($r['sem_lote']) + count($r['sem_inscricao']);
    confere($r['total_divergencias'] === $outros + 2, 'as duas diferenças de área entram no total de divergências');

    echo "Corrigir o desenho resolve, sem precisar da planilha\n";
    DB::table('lotes')->where('id', $centavo->id)->update(['area_gis_m2' => 250.01]);
    DB::table('lotes')->where('id', $maior->id)->update(['area_gis_m2' => 305.00]);
    $rv = $svc->revisarBairro($bairro);
    $dif = collect($rv['area_diferente'])->keyBy('lote_id');
    confere(! $dif->has($centavo->id), 'lote acertado para a área do cadastro sai da lista');
    confere($dif->has($maior->id) && $dif[$maior->id]['area_desenho'] === 305.0 && $dif[$maior->id]['diferenca'] === -7.0,
        'lote ainda diferente continua, com a área de agora');
    confere($rv['total_divergencias'] === $r['total_divergencias'] - 1, 'e o total cai em um');

    echo "Variação de área aceitável\n";
    // O lote "maior" está 7,00 m² abaixo do cadastro (305,00 contra 312,00).
    $temMaior = fn (array $res) => collect($res['area_diferente'])->contains('lote_id', $maior->id);
    $r5 = $svc->comTolerancia(5.0, 'm2')->conferirBairro($bairro, $fonte, 'Cadastro de teste');
    confere($temMaior($r5) && $r5['tolerancia_area'] === ['valor' => 5.0, 'unidade' => 'm2'],
        'com 5 m² de variação, 7 m² de diferença ainda é divergência — e a variação fica guardada');
    confere(! $temMaior($svc->comTolerancia(8.0, 'm2')->conferirBairro($bairro, $fonte, 'Cadastro de teste')), 'com 8 m², deixa de ser');
    confere($temMaior($svc->comTolerancia(2.0, 'pct')->conferirBairro($bairro, $fonte, 'Cadastro de teste')),
        'em %: 2% de 312 m² são 6,24 m², e 7 m² passa disso');
    confere(! $temMaior($svc->comTolerancia(3.0, 'pct')->conferirBairro($bairro, $fonte, 'Cadastro de teste')), 'com 3% (9,36 m²), cabe');
    $r0 = $svc->comTolerancia(0.0, 'm2')->conferirBairro($bairro, $fonte, 'Cadastro de teste');
    confere($temMaior($r0) && $r0['tolerancia_area']['valor'] === 0.0, 'variação zero volta a exigir a área exata');

    echo "A área que vale para o lote é a do cadastro\n";
    $codigo = ltrim((string) $r0['codigo_bairro'], '0');
    // Pela INSCRIÇÃO do lote (17/11/2026), como a ficha.
    $loteMaior = DB::table('lotes')->where('id', $maior->id)->first();
    $inscMaior = InscricaoImobiliaria::normalizar((new App\Cadastro\BairrosDoDesenho())->inscricaoDe($loteMaior));
    DB::table('cadastro_externo_imoveis')->where('inscricao', $inscMaior)->delete();
    Illuminate\Support\Facades\Cache::forget('cadastro:areas-por-inscricao:' . $codigo);
    $areas = new App\Cadastro\AreaOficial();
    confere($areas->doCadastro($loteMaior) === null && $areas->doLote($loteMaior) === 305.0, 'lote sem imóvel no cadastro: vale a área do desenho');
    DB::table('cadastro_externo_imoveis')->insert(['inscricao' => $inscMaior, 'codigo_bairro' => $r0['codigo_bairro'],
        'quadra' => $maior->quadra, 'lote' => $maior->numero_lote, 'area_terreno_m2' => 312.00, 'created_at' => now(), 'updated_at' => now()]);
    Illuminate\Support\Facades\Cache::forget('cadastro:areas-por-inscricao:' . $codigo);
    $areas = new App\Cadastro\AreaOficial();
    confere($areas->doCadastro($loteMaior) === 312.0 && $areas->doLote($loteMaior) === 312.0, 'com imóvel no cadastro: vale a área do cadastro, e não a do desenho');

    // Quadra com letra: o desenho diz "80A", o cadastro grava 801 na inscrição e na coluna.
    $insc801 = InscricaoImobiliaria::montar($r0['codigo_bairro'], '801', 77);
    DB::table('cadastro_externo_imoveis')->insert(['inscricao' => $insc801, 'codigo_bairro' => $r0['codigo_bairro'],
        'quadra' => '801', 'lote' => '77', 'area_terreno_m2' => 444.44, 'created_at' => now(), 'updated_at' => now()]);
    Illuminate\Support\Facades\Cache::forget('cadastro:areas-por-inscricao:' . $codigo);
    $comLetra = (object) ['bairro' => $loteMaior->bairro, 'quadra' => '80/A', 'numero_lote' => '77', 'area_gis_m2' => 440.0];
    confere((new App\Cadastro\AreaOficial())->doCadastro($comLetra) === 444.44, 'quadra "80/A" do desenho acha o imóvel 801 do cadastro');
    Illuminate\Support\Facades\Cache::forget('cadastro:areas-por-inscricao:' . $codigo);

    echo "Inscrição principal com fração própria e soma das unidades\n";
    $partes = DB::table('lotes')->where('bairro', $bairro)->where('situacao', 'ativo')
        ->whereNull('terreno_id')->whereNull('condominio')->whereNull('fracao_ideal_m2')
        ->whereNotExists(fn ($q) => $q->from('lotes as u')->whereColumn('u.terreno_id', 'lotes.id'))
        ->get($campos)->map(fn ($l) => [$l, InscricaoImobiliaria::normalizar($bairros->inscricaoDe($l))])
        ->filter(fn ($p) => $p[1] !== null && ctype_digit((string) $p[0]->numero_lote))
        ->unique(fn ($p) => $p[1])->take(4)->values();
    confere(count($partes) === 4, 'quatro lotes disponíveis para o cenário de frações');
    [$principal] = $partes[0];
    $terreno = DB::table('lotes')->where('id', $principal->id);
    $terreno->update(['area_gis_m2' => 240, 'area_matricula_m2' => null, 'fracao_ideal_m2' => 60]);
    foreach ($partes->slice(1) as [$u]) {
        DB::table('lotes')->where('id', $u->id)->update(['terreno_id' => $principal->id, 'fracao_ideal_m2' => 60]);
    }
    $fonte->linhas = $partes->map(fn ($p) => $linha($p[0], $p[1], 60))->all();
    $svc->comTolerancia(0.18, 'pct');
    $rodar = fn () => $svc->conferirBairro($bairro, $fonte, 'Teste de frações');
    confere(!$rodar()['area_diferente'], 'principal e três unidades de 60 m² fecham com 240 m²');
    $fonte->linhas[0]['area_terreno_m2'] = 60.10;
    confere(!$rodar()['area_diferente'], 'a tolerância percentual incide sobre a fração da inscrição');
    $fonte->linhas[0]['area_terreno_m2'] = 59.5;
    $aviso = $rodar()['area_diferente'][0];
    confere($aviso['fracao'] && $aviso['area_desenho'] === 60.0 && $aviso['diferenca'] === 0.5,
        'uma diferença na principal compara a fração com sua inscrição');
    foreach ([70.25, 70.25, 90.15, 90.15] as $i => $m2) {
        DB::table('lotes')->where('id', $partes[$i][0]->id)->update(['fracao_ideal_m2' => $m2]);
        $fonte->linhas[$i]['area_terreno_m2'] = $m2;
    }
    $avisos = $rodar()['area_diferente'];
    confere(count($avisos) === 1 && $avisos[0]['soma_fracoes']['soma'] === 320.8
        && $avisos[0]['diferenca'] === 80.8 && $avisos[0]['area_cadastro'] === 70.25,
        'o excesso de frações continua visível uma única vez, mesmo com todas as inscrições certas');
    $rev = app(ConferenciaComCadastro::class)->revisarBairro($bairro);
    confere($rev['tolerancia_area'] === ['valor' => 0.18, 'unidade' => 'pct']
        && $rev['area_diferente'][0]['diferenca'] === 80.8, 'revisão preserva tolerância e saldo');
    $terreno->update(['area_matricula_m2' => 320.8]);
    confere(!$svc->revisarBairro($bairro)['area_diferente'], 'revisão usa a matrícula quando informada');
    $terreno->update(['fracao_ideal_m2' => null, 'area_matricula_m2' => null, 'area_gis_m2' => 250.55]);
    $fonte->linhas[0]['isencao'] = 'Inativo';
    $fonte->linhas[0]['area_terreno_m2'] = 250.55;
    $semPropria = $rodar();
    confere(!$semPropria['area_diferente'] && !$semPropria['inativos'],
        'principal inativa sem fração própria continua representando o terreno completo');

    echo "\n{$ok} verificações passaram.\n";
} finally {
    DB::rollBack();
}
