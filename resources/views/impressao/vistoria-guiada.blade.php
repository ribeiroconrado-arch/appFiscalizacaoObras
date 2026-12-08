{{--
  RELATÓRIO DA VISTORIA (vistoria por modelo) — refeito em 06/12/2026 ("muito
  feio; mais estruturado; só o cabeçalho padrão dos documentos").

  Mesmo papel das peças (impressao/a4.blade.php): o cabeçalho compacto e a
  faixa do topo dos documentos, Arial 8pt, seções numeradas "1 - TÍTULO" com
  filete. A estrutura:
    1 Identificação · 2 Descrição · 3 Resumo por etapa · 4 Itens verificados
    (tabela por etapa: nº, item, resultado, fotos; o detalhe do "não confere"
    numa linha abaixo) · 5 Constatações e exigências · 6 Documentos
    consultados · 7 Conclusão · assinaturas · 8 Registro fotográfico (as fotos
    numeradas, duas por linha, com a legenda do que provam).

  Tabelas para diagramar, nada de flex nem grid: o dompdf só entende isso.
--}}
@php
  $s = 0;
  $sec = function (string $t) use (&$s) { return (++$s) . ' - ' . $t; };
  $navegador = $navegador ?? false;
  $gps = $v->gps_lat !== null
      ? sprintf('GPS %.6f, %.6f%s', $v->gps_lat, $v->gps_lng, $v->gps_precisao ? ' (±' . $v->gps_precisao . ' m)' : '')
      : null;
  $mapa = $v->mapa_lat !== null ? sprintf('Marcado no mapa %.6f, %.6f', $v->mapa_lat, $v->mapa_lng) : null;
  $refFotos = fn (array $ns) => $ns ? (count($ns) > 1 ? 'Fotos ' : 'Foto ') . implode(', ', $ns) : '';
  $prazo = fn ($p) => $p ? $p . ' dia' . ($p > 1 ? 's' : '') : '—';
  $artigoTxt = fn ($a) => $a['numero'] . ($a['lei'] ? ' da ' . $a['lei'] : '');
  $etapas = collect($grupos)->filter(fn ($g) => $g['conta'] !== null);
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>{{ $titulo }} {{ $numero }}</title>
<style>
  @page { size: A4; margin: 8mm 10mm 14mm 10mm; }
  @if ($navegador)
    @page {
      @bottom-left { content: "pág.: " counter(page) "/" counter(pages); font-family: Arial; font-size: 7pt; color: #555; border-top: 1px solid #bbb; }
      @bottom-right { content: "Relatório de vistoria {{ $numero }}"; font-family: Arial; font-size: 7pt; color: #555; border-top: 1px solid #bbb; }
    }
    @media print { .rodape-a4 { display: none; } }
  @endif

  body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #111; line-height: 1.3; margin: 0; }
  table.pagina { width: 100%; border-collapse: collapse; }
  table.pagina > thead > tr > td, table.pagina > tbody > tr > td { padding: 0; border: 0; }

@include('impressao._cabecalho-css')

  /* O cabeçalho das peças A4 (impressao/a4.blade.php), igual. */
  .cab-brasao { width: 64px; }
  .cab-brasao img { width: 54px; height: auto; }
  .cab-titulo, .cab-num-val { font-size: 14pt; }
  .cab-num-lbl { font-size: 7pt; }
  .cab-orgao { font-size: 8pt; }
  .cab-depto, .cab-end { font-size: 7pt; margin-top: 1px; }
  .cab-selo { font-size: 7pt; }
  @unless ($navegador)
    @page { margin-top: 29mm; }
    .cab-fixo { top: -21mm; height: 20mm; }
  @endunless
  .cab-regua { border-bottom: 1px solid #50565b; }
  .cab-num-lbl, .topo-lbl { font-weight: normal; }
  .cab-num-val, .topo-val { font-weight: bold; }
  table.topo { width: 100%; margin-top: 0; background: #f1f1f1; table-layout: fixed; border-collapse: collapse; }
  table.topo td { padding: 4px 3px; vertical-align: top; }
  .topo-lbl { display: block; font-size: 6pt; }
  .topo-val { font-size: 7pt; }
  .topo-regua { border-bottom: 1px solid #50565b; margin-bottom: 8px; }

  /* Seções */
  .sec { margin-bottom: 6px; }
  .sec-tit { font-size: 8pt; font-weight: bold; text-transform: uppercase;
             border-bottom: 1px solid #d5d5d5; padding: 0 0 5px; margin: 10px 0 5px; page-break-after: avoid; }
  .sec p { margin: 0 0 5px; text-align: left; }
  table.campos { width: 100%; border-collapse: collapse; }
  table.campos td { border: 0; padding: 2px 12px 4px 0; vertical-align: top; }
  table.campos .lbl { display: block; font-size: 6pt; color: #666; text-transform: uppercase; letter-spacing: .04em; }
  .vazio { color: #777; font-style: italic; }

  /* Tabelas de dados (resumo, itens, constatações) */
  table.dados { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
  table.dados th { background: #f5f5f5; border: 1px solid #ddd; padding: 4px 6px; font-size: 6.5pt;
                   text-align: left; text-transform: uppercase; letter-spacing: .03em; font-weight: bold; color: #333; }
  table.dados td { border: 1px solid #ddd; padding: 4px 6px; vertical-align: top; }
  table.dados td.num, table.dados th.num { text-align: center; width: 22px; }
  table.dados td.qt, table.dados th.qt { text-align: center; width: 54px; }
  table.dados tr { page-break-inside: avoid; }
  table.dados tr.total td { font-weight: bold; background: #fafafa; }
  table.dados td.res { width: 150px; }
  table.dados td.ft { width: 62px; color: #555; font-size: 7pt; }
  table.dados tr.detalhe td { border-top: 0; color: #333; font-size: 7.5pt; padding-top: 0; }
  .etapa-tit { font-size: 7.5pt; font-weight: bold; margin: 8px 0 4px; page-break-after: avoid; }
  .etapa-tit span { font-weight: normal; color: #666; }
  /* Sem símbolo: a fonte do PDF não tem o quadradinho e o trocava por "?". */
  .marca-nao { font-weight: bold; text-transform: uppercase; letter-spacing: .02em; }
  .marca-vazio { color: #888; font-style: italic; }
  .det-lbl { font-weight: bold; }
  .det-linha { margin-top: 2px; }
  .nota { font-size: 7pt; color: #777; font-style: italic; }

  /* Conclusão */
  table.conclusao { width: 100%; border-collapse: collapse; background: #f1f1f1; }
  table.conclusao td { padding: 7px 9px; vertical-align: middle; }
  .concl-val { font-size: 11pt; font-weight: bold; }
  .concl-lbl { display: block; font-size: 6pt; color: #666; text-transform: uppercase; letter-spacing: .04em; }

  /* Assinaturas (como nas peças) */
  table.assina { width: 100%; border-collapse: collapse; margin: 14px 0 12px; page-break-inside: avoid; }
  table.assina td { width: 50%; text-align: center; vertical-align: bottom; padding: 18px 22px 2px; border: 0; }
  .assina-img { max-height: 62px; max-width: 100%; width: auto; }
  .assina-vazio { height: 62px; }
  .assina-linha { border-top: 1px solid #111; padding-top: 3px; margin-top: 3px; font-size: 7pt; }
  .assina-em { font-size: 6.5pt; color: #666; }

  /* Registro fotográfico (como os anexos das peças) */
  .sec-fotos { page-break-before: always; }
  table.fotos { width: 100%; table-layout: fixed; border-collapse: collapse; margin-bottom: 10px; page-break-inside: avoid; }
  table.fotos td { width: 50%; border: 1px solid #ddd; padding: 0; vertical-align: top; }
  .foto-img { height: 62mm; text-align: center; padding: 5px; }
  .foto-img img { max-width: 86mm; max-height: 60mm; width: auto; height: auto; }
  .foto-leg { background: #f5f5f5; padding: 4px 8px; font-size: 7pt; }
  .foto-leg b { font-size: 7.5pt; }
  table.fotos td.vago { border: 0; }

  .rodape-a4 { font-size: 7pt; color: #555; border-top: 1px solid #bbb; padding-top: 4px; margin-top: 12px; text-align: right; }
  @unless ($navegador)
    .rodape-a4 { position: fixed; bottom: -8mm; left: 0; right: 0; margin-top: 0; }
  @endunless

@if ($navegador)
  .imp-barra { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 1px solid #ddd; padding: 10px 14px; z-index: 999; }
  .imp-barra button, .imp-barra a { display: inline-block; width: 31%; border: 0; border-radius: 999px; padding: 12px 0; text-align: center;
                      font-size: 15px; font-weight: bold; font-family: Arial, sans-serif; text-decoration: none; cursor: pointer; }
  .imp-fechar, .imp-pdf { background: #ECEFF1; color: #37474F; }
  .imp-print { background: var(--imp-cor, #006B28); color: #fff; }
  body { padding-bottom: 62px; }
  @media print { .imp-barra { display: none; } body { padding-bottom: 0; } }
@endif
</style>
</head>
<body>

@unless ($navegador)
  <footer class="rodape-a4">Relatório de vistoria {{ $numero }}</footer>
@endunless

@include('impressao._pagina-abre', ['numero' => $numero, 'cabecalhoA4Compacto' => true])

      {{-- A faixa do topo das peças, com o que é da vistoria. --}}
      <table class="topo">
        <colgroup><col style="width:11%"><col style="width:31%"><col style="width:19%"><col style="width:19%"><col style="width:20%"></colgroup>
        <tr>
          <td><span class="topo-lbl">Exercício</span><span class="topo-val">{{ $v->exercicio }}</span></td>
          <td><span class="topo-lbl">Vistoria</span><span class="topo-val">{{ $v->versao->nome }}</span></td>
          <td><span class="topo-lbl">Início</span><span class="topo-val">{{ \App\Models\Vg\VgVistoria::local($v->iniciada_em, 'd/m/y H:i') ?? '—' }}</span></td>
          <td><span class="topo-lbl">Conclusão</span><span class="topo-val">{{ \App\Models\Vg\VgVistoria::local($v->concluida_em, 'd/m/y H:i') ?? 'em andamento' }}</span></td>
          <td><span class="topo-lbl">Resultado</span><span class="topo-val">{{ $v->conclusao ?? '—' }}</span></td>
        </tr>
      </table>
      <div class="topo-regua"></div>

      {{-- IDENTIFICAÇÃO --}}
      <div class="sec">
        <div class="sec-tit">{{ $sec('Identificação') }}</div>
        <table class="campos">
          @foreach ($vinculos as $g)
            <tr><td colspan="2"><span class="lbl">{{ $g['rotulo'] }}</span>{!! collect($g['itens'])->map(fn ($x) => e($x))->implode('<br>') !!}</td></tr>
          @endforeach
          @if ($v->local)
            <tr><td colspan="2"><span class="lbl">Local</span>{{ $v->local }}</td></tr>
          @endif
          @if ($v->rapida)
            <tr><td colspan="2"><span class="lbl">Modalidade</span>Vistoria rápida (ronda de rotina) — o roteiro do modelo não foi percorrido; valem os itens constatados e o registro fotográfico.</td></tr>
          @endif
          <tr>
            <td style="width:56%"><span class="lbl">Localização</span>
              @if ($gps || $mapa){!! collect([$gps, $mapa])->filter()->map(fn ($x) => e($x))->implode('<br>') !!}@else<span class="vazio">não exigida por este modelo</span>@endif</td>
            <td><span class="lbl">{{ count($fiscais) > 1 ? 'Fiscais' : 'Fiscal' }}</span>{!! collect($fiscais)->map(fn ($f) => e($f['nome'] . ($f['matricula'] ? ' – mat. ' . $f['matricula'] : '')))->implode('<br>') !!}</td>
          </tr>
        </table>
      </div>

      @if ($v->descricao)
        <div class="sec">
          <div class="sec-tit">{{ $sec('Descrição') }}</div>
          @foreach (preg_split('/\n\s*\n/', trim($v->descricao)) as $par)
            <p>{!! nl2br(e($par)) !!}</p>
          @endforeach
        </div>
      @endif

      {{-- RESUMO POR ETAPA: o retrato da vistoria antes do detalhe. --}}
      @if ($etapas->isNotEmpty())
        <div class="sec">
          <div class="sec-tit">{{ $sec('Resumo') }}</div>
          <table class="dados">
            <tr><th class="num">Nº</th><th>Etapa</th><th class="qt">Itens</th><th class="qt">Confere</th><th class="qt">Não confere</th><th class="qt">Não se aplica</th><th class="qt">Informados</th><th class="qt">Fotos</th></tr>
            @foreach ($etapas as $g)
              @php $c = $g['conta']; $nf = count($g['fotos']) + collect($g['itens'])->sum(fn ($i) => count($i['fotos'])); @endphp
              <tr>
                <td class="num">{{ $g['n'] }}</td><td>{{ $g['titulo'] }}</td>
                <td class="qt">{{ count($g['itens']) }}</td><td class="qt">{{ $c['confere'] ?: '—' }}</td>
                <td class="qt">@if ($c['nao'])<b>{{ $c['nao'] }}</b>@else—@endif</td><td class="qt">{{ $c['na'] ?: '—' }}</td>
                <td class="qt">{{ $c['aferidos'] ?: '—' }}</td><td class="qt">{{ $nf ?: '—' }}</td>
              </tr>
            @endforeach
            @php $t = fn ($k) => $etapas->sum(fn ($g) => $g['conta'][$k]); @endphp
            <tr class="total">
              <td></td><td>Total</td><td class="qt">{{ $etapas->sum(fn ($g) => count($g['itens'])) }}</td>
              <td class="qt">{{ $t('confere') ?: '—' }}</td><td class="qt">{{ $t('nao') ?: '—' }}</td><td class="qt">{{ $t('na') ?: '—' }}</td>
              <td class="qt">{{ $t('aferidos') ?: '—' }}</td><td class="qt">{{ count($registro) ?: '—' }}</td>
            </tr>
          </table>
          @if ($area)
            <table class="campos"><tr><td><span class="lbl">Área para o cálculo da multa</span>{{ $area['rotulo'] }}</td></tr></table>
          @endif
        </div>
      @endif

      {{-- ITENS VERIFICADOS, uma tabela por etapa --}}
      @if (collect($grupos)->sum(fn ($g) => count($g['itens'])))
        <div class="sec">
          <div class="sec-tit">{{ $sec('Itens verificados') }}</div>
          @foreach ($grupos as $g)
            <div class="etapa-tit">{{ $g['n'] }}. {{ $g['titulo'] }}@if (count($g['fotos'])) <span>· {{ $refFotos($g['fotos']) }}</span>@endif</div>
            <table class="dados">
              <tr><th class="num">Item</th><th>Verificação</th><th>Resultado</th><th>Fotos</th></tr>
              @foreach ($g['itens'] as $i)
                @php $temDet = $i['obs'] || ! empty($i['artigos']) || $i['exig'] || $i['nota']; @endphp
                <tr>
                  <td class="num" @if ($temDet) rowspan="2" @endif>{{ $i['n'] }}</td>
                  <td>{{ $i['rotulo'] }}</td>
                  <td class="res">
                    @if ($i['classe'] === 'nao')<span class="marca-nao">{{ $i['res'] }}</span>
                    @elseif ($i['classe'] === 'vazio')<span class="marca-vazio">{{ $i['res'] }}</span>
                    @else{{ $i['res'] }}@endif
                  </td>
                  <td class="ft">{{ $refFotos($i['fotos']) ?: '—' }}</td>
                </tr>
                @if ($temDet)
                  <tr class="detalhe"><td colspan="3">
                    @if ($i['obs'])<div class="det-linha">{!! nl2br(e($i['obs'])) !!}</div>@endif
                    @if (! empty($i['artigos']))<div class="det-linha"><span class="det-lbl">Enquadramento:</span> {{ collect($i['artigos'])->map($artigoTxt)->implode('; ') }}</div>@endif
                    @if ($i['exig'])<div class="det-linha"><span class="det-lbl">Exigência:</span> {{ $i['exig'] }} <span class="det-lbl">· Prazo:</span> {{ $prazo($i['prazo']) }}</div>@endif
                    @if ($i['nota'])<div class="nota">{{ $i['nota'] }}</div>@endif
                  </td></tr>
                @endif
              @endforeach
            </table>
          @endforeach
        </div>
      @endif

      {{-- CONSTATAÇÕES E EXIGÊNCIAS — o que a notificação vai cobrar. --}}
      @if (count($constatacoes))
        <div class="sec">
          <div class="sec-tit">{{ $sec('Constatações e exigências') }}</div>
          <table class="dados">
            <tr><th class="num">Item</th><th>Constatação</th><th>Enquadramento</th><th>Exigência</th><th class="qt">Prazo</th></tr>
            @foreach ($constatacoes as $i)
              <tr>
                <td class="num">{{ $i['n'] }}</td>
                <td><b>{{ $i['rotulo'] }}</b>@if ($i['obs'])<div class="det-linha">{!! nl2br(e($i['obs'])) !!}</div>@endif</td>
                <td>{{ collect($i['artigos'])->map($artigoTxt)->implode('; ') ?: '—' }}</td>
                <td>{{ $i['exig'] ?: '—' }}</td>
                <td class="qt">{{ $prazo($i['prazo']) }}</td>
              </tr>
            @endforeach
          </table>
        </div>
      @endif

      @if ($anexos->count())
        <div class="sec">
          <div class="sec-tit">{{ $sec('Documentos consultados') }}</div>
          <table class="dados">
            @foreach ($anexos as $a)
              <tr><td>{{ $a->nome }}</td><td style="width:42%;color:#555">{{ $a->nome_original }}</td></tr>
            @endforeach
          </table>
        </div>
      @endif

      <div class="sec">
        <div class="sec-tit">{{ $sec('Conclusão') }}</div>
        <table class="conclusao"><tr>
          <td><span class="concl-lbl">Resultado da vistoria</span>
            @if ($v->conclusao)<span class="concl-val">{{ $v->conclusao }}</span>@else<span class="vazio">Vistoria ainda não concluída.</span>@endif</td>
          <td style="width:34%"><span class="concl-lbl">Concluída em</span>{{ \App\Models\Vg\VgVistoria::local($v->concluida_em, 'd/m/Y H:i') ?? '—' }}</td>
        </tr></table>
      </div>

      {{-- Uma assinatura por fiscal, duas por linha; quem não assinou sai com o
           espaço em branco e o nome. --}}
      <table class="assina">
        @foreach (array_chunk($fiscais, 2) as $par)
          <tr>
            @foreach ($par as $f)
              <td>
                @if ($f['assinatura'])<img class="assina-img" src="{{ $f['assinatura'] }}" alt="">@else<div class="assina-vazio"></div>@endif
                <div class="assina-linha">
                  {{ $f['nome'] }}<br>Agente de fiscalização @if ($f['matricula'])– matrícula {{ $f['matricula'] }}@endif
                  <div class="assina-em">{{ $f['em'] ? 'assinado no sistema em ' . $f['em'] : 'aguardando assinatura' }}</div>
                </div>
              </td>
            @endforeach
            @if (count($par) === 1)<td></td>@endif
          </tr>
        @endforeach
      </table>

      {{-- REGISTRO FOTOGRÁFICO: as fotos numeradas, duas por linha. --}}
      @if (count($registro))
        <div class="sec sec-fotos">
          <div class="sec-tit">{{ $sec('Registro fotográfico') }}</div>
          @foreach (array_chunk($registro, 2) as $par)
            <table class="fotos"><tr>
              @foreach ($par as $f)
                <td>
                  <div class="foto-img"><img src="{{ $f['src'] }}" alt=""></div>
                  <div class="foto-leg"><b>Foto {{ $f['n'] }}</b> — {{ $f['legenda'] }}@if ($f['quando']) · {{ $f['quando'] }}@endif</div>
                </td>
              @endforeach
              @if (count($par) === 1)<td class="vago"></td>@endif
            </tr></table>
          @endforeach
        </div>
      @endif

@include('impressao._pagina-fecha')

@if ($navegador)
  @include('impressao._tema-janela')
  <div class="imp-barra">
    <button type="button" class="imp-fechar" onclick="window.close()">Fechar</button>
    <a class="imp-pdf" href="{{ route('vg.relatorio.pdf', $v) }}" target="_blank" rel="noopener">PDF</a>
    <button type="button" class="imp-print" onclick="window.print()">Imprimir</button>
  </div>
@endif

</body>
</html>
