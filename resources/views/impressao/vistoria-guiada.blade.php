{{--
  RELATÓRIO DA VISTORIA (vistoria por modelo) — refeito em 13/12/2026: a
  PRIMEIRA PÁGINA responde sozinha o que foi a vistoria, e o detalhe vem
  depois, compacto.

  Abertura:  dados com o mini mapa ao lado · resultado e parecer · itens
             irregulares com as fotos. O que não couber segue na página
             seguinte, sob "Itens irregulares (continuação)".
  Em seguida, sem pular de folha: todos os itens em duas colunas, documentos
             consultados, as demais fotos em miniatura e as assinaturas.

  Toda folha repete o cabeçalho das peças com a linha de identificação da
  vistoria, e "Página X de Y" no pé (no PDF, PaginacaoDocumentoA4).

  Tabelas para diagramar, nada de flex nem grid: o dompdf só entende isso.
--}}
@php
  $s = 0;
  $sec = function (string $t) use (&$s) { return (++$s) . ' - ' . $t; };
  $navegador = $navegador ?? false;
  $refFotos = fn (array $ns) => $ns ? (count($ns) > 1 ? 'Fotos ' : 'Foto ') . implode(', ', $ns) : '';
  $prazo = fn ($p) => $p ? $p . ' dia' . ($p > 1 ? 's' : '') : '—';
  $artigoTxt = fn ($a) => $a['numero'] . ($a['lei'] ? ' da ' . $a['lei'] : '');
  $hora = fn ($d) => \App\Models\Vg\VgVistoria::local($d, 'd/m/Y H:i');
  // A cor do resultado acompanha a da etiqueta na tela: verde, vermelho, amarelo.
  [$corTxt, $corFundo, $corBorda] = match (true) {
      ! $v->conclusao            => ['#555', '#f1f1f1', '#bbb'],
      $situacao === 'regular'    => ['#14532d', '#e8f5ec', '#2e7d4f'],
      $situacao === 'irregular'  => ['#7f1d1d', '#fdecec', '#b91c1c'],
      default                    => ['#713f12', '#fdf6dd', '#b7860b'],
  };
  // "Rua X, 10 — Centro" e "Rua X, 10 – Centro" são o mesmo endereço.
  $soLetras = fn ($t) => preg_replace('/[^a-z0-9]/', '', mb_strtolower(\Illuminate\Support\Str::ascii((string) $t)));
  $identificacao = collect([$v->versao->nome, $hora($v->iniciada_em ?? $v->created_at), $endereco, $v->conclusao])->filter()->implode('  ·  ');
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
      @bottom-left { content: "Página " counter(page) " de " counter(pages); font-family: Arial; font-size: 7pt; color: #555; border-top: 1px solid #bbb; }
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
    @page { margin-top: 38mm; }
    .cab-fixo { top: -30mm; height: 29mm; }
  @endunless
  .cab-regua { border-bottom: 1px solid #50565b; }
  .cab-num-lbl { font-weight: normal; }
  .cab-num-val { font-weight: bold; }
  /* A linha que identifica a vistoria em toda folha: uma só, cortada se longa. */
  .cab-ident { font-size: 7pt; color: #333; background: #f1f1f1; padding: 3px 5px; white-space: nowrap; overflow: hidden; margin-bottom: 8px; }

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
  table.dados.duas { table-layout: fixed; }
  table.dados tr.medida td { padding: 0; height: 0; border: 0; font-size: 0; line-height: 0; }
  table.dados.duas td.num { width: auto; padding-left: 2px; padding-right: 2px; color: #555; }
  table.dados tr.etapa td { background: #f1f3f2; padding: 3px 6px; page-break-after: avoid; }
  table.dados tr.etapa span { color: #555; font-size: 7pt; }
  .tit-conta { font-weight: normal; text-transform: none; color: #666; font-size: 7pt; }
  .det { margin-top: 2px; color: #333; font-size: 7pt; }
  table.dados tr { page-break-inside: avoid; }
  /* Sem símbolo: a fonte do PDF não tem o quadradinho e o trocava por "?". */
  .marca-nao { font-weight: bold; text-transform: uppercase; letter-spacing: .02em; }
  .marca-vazio { color: #888; font-style: italic; }
  .det-lbl { font-weight: bold; }
  .det-linha { margin-top: 2px; }
  .nota { font-size: 7pt; color: #777; font-style: italic; }

  /* Dados à esquerda, mini mapa à direita */
  table.lado { width: 100%; border-collapse: collapse; }
  table.lado td.lado-dados { width: 62%; padding: 0 12px 0 0; vertical-align: top; border: 0; }
  table.lado td.lado-mapa { width: 38%; padding: 2px 0 0; vertical-align: top; border: 0; }
  .lado-mapa .lbl { display: block; font-size: 6pt; color: #666; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 2px; }
  .lado-mapa img { width: 71mm; height: auto; display: block; border: 1px solid #bbb; }
  .mapa-leg { font-size: 6.5pt; color: #444; margin-top: 3px; }
  .mapa-leg span { color: #777; }

  /* Resultado e parecer */
  .resultado { border-left: 4px solid {{ $corBorda }}; background: {{ $corFundo }}; padding: 4px 10px 5px; margin-bottom: 6px; }
  .resultado .lbl { font-size: 6.5pt; color: #555; text-transform: uppercase; letter-spacing: .04em; }
  .resultado b { font-size: 12pt; margin-left: 8px; color: {{ $corTxt }}; }

  /* Itens irregulares. O título que se REPETE ao virar a página é o <thead>
     ("continuação"); na primeira vez, .irr-tit o cobre com o título limpo. */
  .irr-tit { position: relative; z-index: 5; background: #fff; height: 17px; margin: 10px 0 -17px; font-size: 8pt; font-weight: bold;
             text-transform: uppercase; border-bottom: 1px solid #d5d5d5; page-break-after: avoid; }
  table.irr { width: 100%; border-collapse: collapse; }
  table.irr th { height: 17px; padding: 0; text-align: left; vertical-align: top; font-size: 8pt; text-transform: uppercase; border-bottom: 1px solid #d5d5d5; }
  table.irr td { padding: 6px 0 5px; border-bottom: 1px solid #e5e5e5; vertical-align: top; }
  table.irr tr { page-break-inside: avoid; }
  table.irr td.irr-c { width: 50%; padding-right: 8px; }
  .irr-rot { font-size: 8.5pt; font-weight: bold; }
  table.mini { border-collapse: collapse; margin-top: 4px; }
  table.irr table.mini td, table.mini td { border: 0; padding: 0 5px 5px 0; vertical-align: top; }
  table.mini img { display: block; border: 1px solid #ccc; }
  .mini-leg { font-size: 6.5pt; color: #555; margin-top: 2px; }

  /* Assinaturas (como nas peças) */
  table.assina { width: 100%; border-collapse: collapse; margin: 6px 0 0; page-break-inside: avoid; }
  table.assina td { width: 50%; text-align: center; vertical-align: bottom; padding: 6px 22px 2px; border: 0; }
  .assina-img { max-height: 62px; max-width: 100%; width: auto; }
  .assina-vazio { height: 44px; }
  .assina-linha { border-top: 1px solid #111; padding-top: 3px; margin-top: 3px; font-size: 7pt; }
  .assina-em { font-size: 6.5pt; color: #666; }

  .rodape-a4 { font-size: 7pt; color: #555; border-top: 1px solid #bbb; padding-top: 4px; margin-top: 12px; text-align: right; }
  @unless ($navegador)
    .rodape-a4 { position: fixed; bottom: -4.7mm; left: 0; right: 0; margin-top: 0; }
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

      {{-- ═══ PÁGINA 1 ═══ --}}
      <div class="sec">
        <div class="sec-tit" style="margin-top:0">{{ $sec('Dados da vistoria') }}</div>
        {{-- Os dados à esquerda e o mini mapa à direita: a folha de abertura
             responde tudo sem gastar uma faixa inteira com o mapa. --}}
        <table class="lado"><tr>
          <td class="lado-dados">
            <table class="campos">
              <colgroup><col style="width:50%"><col style="width:50%"></colgroup>
              <tr>
                <td><span class="lbl">Protocolo da vistoria</span><b>{{ $v->numeroFormatado() }}</b></td>
                <td><span class="lbl">Data e hora</span>{{ $hora($v->iniciada_em) ?? 'não iniciada' }}</td>
              </tr>
              <tr><td colspan="2"><span class="lbl">Tipo de vistoria</span>{{ $v->versao->nome }}@if ($v->rapida) (rápida, sem o roteiro)@endif</td></tr>
              <tr><td colspan="2"><span class="lbl">Endereço</span>@if ($endereco){{ $endereco }}@else<span class="vazio">não informado</span>@endif
                @if ($v->local && $soLetras($v->local) !== $soLetras($endereco))<br>{{ $v->local }}@endif</td></tr>
              <tr>
                <td><span class="lbl">Responsável ou empresa</span>@if ($responsavel){{ $responsavel['nome'] }}@if ($responsavel['documento'])<br>{{ $responsavel['documento'] }}@endif @else<span class="vazio">não identificado</span>@endif</td>
                <td><span class="lbl">{{ count($fiscais) > 1 ? 'Fiscais' : 'Fiscal' }}</span>{!! collect($fiscais)->map(fn ($f) => e($f['nome'] . ($f['matricula'] ? ' – mat. ' . $f['matricula'] : '')))->implode('<br>') !!}</td>
              </tr>
              @foreach (array_chunk($vinculos, 2) as $par)
                <tr>@foreach ($par as $g)<td @if (count($par) === 1) colspan="2" @endif><span class="lbl">{{ $g['rotulo'] }}</span>{!! collect($g['itens'])->map(fn ($x) => e($x))->implode('<br>') !!}</td>@endforeach</tr>
              @endforeach
              @if ($v->descricao)<tr><td colspan="2"><span class="lbl">Descrição</span>{!! nl2br(e(trim($v->descricao))) !!}</td></tr>@endif
              @if ($area)<tr><td colspan="2"><span class="lbl">Área para o cálculo da multa</span>{{ $area['rotulo'] }}</td></tr>@endif
            </table>
          </td>
          <td class="lado-mapa">
            <span class="lbl">Localização</span>
            @if ($ponto)
              @if ($mapaImg)<img src="{{ $mapaImg }}" alt="Mapa do local da vistoria">@endif
              <div class="mapa-leg">{{ $porGps ? 'GPS' : 'Ponto no mapa' }}: <b>{{ sprintf('%.6f, %.6f', $ponto['lat'], $ponto['lng']) }}</b>@if ($porGps && $v->gps_precisao) (±{{ $v->gps_precisao }} m)@endif
                @if ($mapaImg)<span> · © Esri</span>@else<span> · imagem do mapa indisponível</span>@endif</div>
            @else
              <span class="vazio">GPS não registrado.</span>
            @endif
          </td>
        </tr></table>
      </div>

      <div class="sec">
        <div class="sec-tit">{{ $sec('Parecer') }}</div>
        <div class="resultado"><span class="lbl">Resultado da vistoria</span><b>{{ $v->conclusao ?? 'Vistoria ainda não concluída' }}</b></div>
        @foreach (array_filter(preg_split('/\n\s*\n/', trim($v->parecer ?? ''))) as $par)
          <p>{!! nl2br(e($par)) !!}</p>
        @endforeach
      </div>

      @php $numIrr = $sec('Itens irregulares'); @endphp
      @if (count($irregulares))
        <div class="irr-tit">{{ $numIrr }}</div>
        <table class="irr">
          <thead><tr><th colspan="2">{{ $numIrr }} (continuação)</th></tr></thead>
          <tbody>
          {{-- Dois por linha: cabem mais problemas com foto na primeira folha. --}}
          @foreach (array_chunk($irregulares, 2) as $dupla)
            <tr>
              @foreach ($dupla as $i)
              <td class="irr-c">
                <div class="irr-rot">{{ $i['n'] }}. {{ $i['rotulo'] }}</div>
                @if ($i['obs'])<div class="det-linha">{!! nl2br(e($i['obs'])) !!}</div>@endif
                @if (! empty($i['artigos']))<div class="det-linha"><span class="det-lbl">Enquadramento:</span> {{ collect($i['artigos'])->map($artigoTxt)->implode('; ') }}</div>@endif
                @if ($i['exig'])<div class="det-linha"><span class="det-lbl">Exigência:</span> {{ $i['exig'] }} <span class="det-lbl">· Prazo:</span> {{ $prazo($i['prazo']) }}</div>@endif
                @foreach (array_chunk($i['imagens'], 2) as $fila)
                  <table class="mini"><tr>
                    @foreach ($fila as $f)
                      <td><img src="{{ $f['src'] }}" alt="" style="max-width:{{ count($i['imagens']) > 1 ? 43 : 60 }}mm;max-height:{{ count($i['imagens']) > 1 ? 30 : 34 }}mm"><div class="mini-leg">Foto {{ $f['n'] }} · {{ $f['quando'] }}</div></td>
                    @endforeach
                  </tr></table>
                @endforeach
              </td>
              @endforeach
              @if (count($dupla) === 1)<td class="irr-c"></td>@endif
            </tr>
          @endforeach
          </tbody>
        </table>
      @else
        <div class="sec"><div class="sec-tit">{{ $numIrr }}</div><p class="vazio">Nenhum item irregular.</p></div>
      @endif

      {{-- ═══ O RELATÓRIO COMPLETO ═══
           Segue na mesma folha, sem quebra forçada: vistoria curta cabe inteira
           em uma página. --}}
      {{-- ITENS VERIFICADOS: uma tabela só, em duas colunas, lida de cima para
           baixo em cada etapa. A linha da etapa traz a contagem (era a tabela
           "Resumo") e as fotos dela. --}}
      @php $total = collect($grupos)->sum(fn ($g) => count($g['itens'])); @endphp
      @if ($total)
        <div class="sec">
          <div class="sec-tit">{{ $sec('Itens verificados') }} <span class="tit-conta">{{ $total }} {{ $total > 1 ? 'itens' : 'item' }}@if (count($registro)) · {{ count($registro) }} foto{{ count($registro) > 1 ? 's' : '' }}@endif</span></div>
          <table class="dados duas">
            {{-- As larguras vão numa linha sem altura: a primeira linha de verdade
                 junta as seis colunas, e o dompdf as dividiria por igual. --}}
            <tr class="medida"><td style="width:4%"></td><td style="width:29%"></td><td style="width:17%"></td><td style="width:4%"></td><td style="width:29%"></td><td style="width:17%"></td></tr>
            @foreach ($grupos as $g)
              @php
                $c = $g['conta'];
                $contas = $c ? array_filter([
                    $c['confere'] ? $c['confere'] . ($c['confere'] > 1 ? ' conferem' : ' confere') : null,
                    $c['nao'] ? $c['nao'] . ($c['nao'] > 1 ? ' não conferem' : ' não confere') : null,
                    $c['na'] ? $c['na'] . ' não se aplica' : null,
                    $c['sem'] ? $c['sem'] . ' sem resposta' : null,
                ]) : [];
                $metade = (int) ceil(count($g['itens']) / 2);
              @endphp
              <tr class="etapa"><td colspan="6"><b>{{ $g['n'] }}. {{ $g['titulo'] }}</b>@if ($contas || count($g['fotos'])) <span>· {{ implode(' · ', array_filter([...$contas, $refFotos($g['fotos'])])) }}</span>@endif</td></tr>
              @for ($k = 0; $k < $metade; $k++)
                <tr>
                  @foreach ([$g['itens'][$k], $g['itens'][$metade + $k] ?? null] as $i)
                    @if (! $i)
                      <td colspan="3"></td>
                    @else
                      @php
                        // O irregular já está inteiro acima; aqui só a referência.
                        $naCapa = in_array($i['n'], $itensNaCapa, true);
                        // Resposta comprida (texto livre) desce para baixo da pergunta.
                        $longo = mb_strlen($i['res']) > 45;
                        $ref = $refFotos($i['fotos']);
                      @endphp
                      <td class="num">{{ $i['n'] }}</td>
                      <td @if ($longo) colspan="2" @endif>{{ $i['rotulo'] }}
                        @if ($longo)<div class="det-linha"><b>{!! nl2br(e($i['res'])) !!}</b>@if ($ref) <span class="nota">· {{ $ref }}</span>@endif</div>@endif
                        @if (! $naCapa)
                          @if ($i['obs'])<div class="det">{!! nl2br(e($i['obs'])) !!}</div>@endif
                          @if (! empty($i['artigos']))<div class="det"><b>Enquadramento:</b> {{ collect($i['artigos'])->map($artigoTxt)->implode('; ') }}</div>@endif
                          @if ($i['exig'])<div class="det"><b>Exigência:</b> {{ $i['exig'] }} <b>· Prazo:</b> {{ $prazo($i['prazo']) }}</div>@endif
                          @if ($i['nota'])<div class="nota">{{ $i['nota'] }}</div>@endif
                        @endif
                      </td>
                      @if (! $longo)
                      <td>
                        @if ($i['classe'] === 'nao')<span class="marca-nao">{{ $i['res'] }}</span>
                        @elseif ($i['classe'] === 'vazio')<span class="marca-vazio">{{ $i['res'] }}</span>
                        @else{{ $i['res'] }}@endif
                        @if ($ref)<div class="nota">{{ $ref }}</div>@endif
                      </td>
                      @endif
                    @endif
                  @endforeach
                </tr>
              @endfor
            @endforeach
          </table>
        </div>
      @endif

      @if ($anexos->count())
        <div class="sec">
          <div class="sec-tit">{{ $sec('Documentos consultados') }}</div>
          <table class="campos"><colgroup><col style="width:50%"><col style="width:50%"></colgroup>
            @foreach ($anexos->chunk(2) as $par)
              <tr>@foreach ($par as $a)<td><b>{{ $a->nome }}</b>@if ($a->nome_original)<br><span class="nota">{{ $a->nome_original }}</span>@endif</td>@endforeach @if ($par->count() === 1)<td></td>@endif</tr>
            @endforeach
          </table>
        </div>
      @endif

      @if (count($demaisFotos))
        <div class="sec">
          <div class="sec-tit">{{ $sec(count($irregulares) ? 'Demais fotos' : 'Fotos') }}</div>
          @foreach (array_chunk($demaisFotos, 4) as $fila)
            <table class="mini" style="page-break-inside:avoid"><tr>
              @foreach ($fila as $f)
                <td style="width:46mm"><img src="{{ $f['src'] }}" alt="" style="max-width:45mm;max-height:28mm"><div class="mini-leg"><b>Foto {{ $f['n'] }}</b> · {{ $f['legenda'] }}@if ($f['quando']) · {{ $f['quando'] }}@endif</div></td>
              @endforeach
            </tr></table>
          @endforeach
        </div>
      @endif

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

@include('impressao._pagina-fecha')

@if ($navegador)
  @include('impressao._tema-janela')
  <div class="imp-barra">
    <button type="button" class="imp-fechar" onclick="fecharImpressao()">Fechar</button>
    <a class="imp-pdf" href="{{ route('vg.relatorio.pdf', $v) }}" target="_blank" rel="noopener">PDF</a>
    <button type="button" class="imp-print" onclick="window.print()">Imprimir</button>
  </div>
@endif

</body>
</html>
