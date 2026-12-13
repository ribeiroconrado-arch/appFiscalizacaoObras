{{--
  ORDEM DE SERVIÇO — layout oficial A4.

  Escrito no mesmo subconjunto de CSS que o layout do documento (a4.blade.php):
  tabelas para diagramar, nada de flexbox nem grid, fontes seguras. O motivo é
  o dompdf, que gera o PDF e não entende layout moderno. O cabeçalho repetido
  vem de <thead>, que funciona nos dois motores — no navegador, position:fixed
  reservaria espaço só na primeira página e cobriria o conteúdo da segunda.

  A ordem responde, nesta sequência: o que se determina, a quem, quando, e
  quem tomou ciência. É a sequência de uma delegação — e é por ela que se cobra
  depois.
--}}
@php
  $navegador = $navegador ?? false;
  $n = 0;
  $sec = function (string $titulo) use (&$n) { return (++$n) . ' – ' . $titulo; };
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Ordem de Serviço {{ $os->numeroFormatado() }}</title>
<style>
  @page { size: A4; margin: 8mm 10mm 10mm 10mm; }

  body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 10.5px; color: #111;
         line-height: 1.45; margin: 0; }

  table.pagina { width: 100%; border-collapse: collapse; }
  /* O `>` até o `td` é obrigatório: sem ele, "qualquer td dentro do invólucro"
     alcança as células de TODAS as tabelas aninhadas — e, por ter mais
     elementos no seletor, vence as regras próprias delas. Era o que zerava, em
     silêncio, a moldura e o respiro da faixa do topo, da tabela de dias e dos
     campos de assinatura: o CSS estava escrito, e nunca chegava a valer. */
  table.pagina > thead > tr > td, table.pagina > tbody > tr > td { padding: 0; border: 0; }

@include('impressao._cabecalho-css')

  .sec { margin-bottom: 9px; }
  .sec-tit { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .04em;
             border-bottom: 1px solid #111; padding-bottom: 2px; margin-bottom: 4px; }
  .txt { text-align: justify; white-space: pre-wrap; }

  /* Os dias marcados em tabela: uma agenda se confere linha a linha, e o
     horário tem de ficar embaixo do horário. */
  .dias { width: 100%; border-collapse: collapse; }
  .dias th, .dias td { border: 1px solid #bbb; padding: 3px 5px; font-size: 9.5px; }
  .dias th { background: #eee; text-align: left; font-size: 8px; text-transform: uppercase;
             letter-spacing: .04em; }
  .dias .dia { width: 90px; font-weight: bold; }
  .dias .hora { width: 120px; }

  /* ── Ciência dos designados ──
     Uma linha por fiscal, cada uma com o seu campo de assinatura: a ordem
     pode ser dada a três e recebida por dois, e o papel tem de mostrar isso. */
  .ciencia { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
  /* O espaço entre as assinaturas vem do PADDING das células, e não de borda
     nem de `border-spacing`: o dompdf desenha padding sem discutir, e é o que
     separa uma linha de assinatura da seguinte. Sem isso as linhas ficavam
     encostadas — o nome de um assinante colado na linha do outro, que num
     documento de duas ou três assinaturas parece uma coisa só.

     Sem borda na célula, também: o retângulo em volta competia com a linha
     preta da assinatura, que é a única marca que precisa ser vista ali.

     A altura pode ser justa porque o traço vem aparado do banco
     (App\Services\Assinatura) — não há mais margem invisível empurrando a
     rubrica para o meio de um retângulo grande. */
  .ciencia td { border: 0; padding: 20px 28px 4px; vertical-align: bottom;
                text-align: center; width: 50%; height: 70px; }
  /* A primeira linha não precisa do respiro de cima: quem a separa é o título
     da seção, logo acima. */
  .ciencia tr:first-child td { padding-top: 6px; }
  .ciencia .nome { font-size: 9.5px; font-weight: bold; }
  .ciencia .papel { font-size: 8px; color: #666; text-transform: uppercase; letter-spacing: .04em; }
  /* A linha centrada e sem encostar na margem, como a do auto de infração
     (a4.blade.php): assinatura é bloco, e bloco que vai de ponta a ponta da
     folha some no meio do resto. */
  .ciencia .linha { border-top: 1px solid #111; padding-top: 2px;
                    font-size: 8px; color: #666; text-align: center; }
  /* Sem `margin-top` fixo na linha: era ele que segurava a assinatura no alto
     e deixava o vão. A imagem ocupa a altura e a linha vem logo abaixo dela.
     `width:auto` mantém a proporção do traço em qualquer um dos dois limites. */
  .ciencia img.assina { max-height: 52px; max-width: 100%; width: auto;
                        display: block; margin: 0 auto -1px; }
  /* Quem ainda não assinou: o vão que a assinatura ocuparia, para as duas
     colunas fecharem na mesma altura. */
  .ciencia .vao { height: 42px; }
  .ciencia .quando { font-size: 8px; color: #444; }

  .rodape { margin-top: 10px; border-top: 1px solid #bbb; padding-top: 4px;
            font-size: 7.5px; color: #666; text-align: center; }
  .vazio { color: #666; font-style: italic; }
@if ($navegador)
  .imp-barra { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 1px solid #ddd; padding: 10px 14px; text-align: center; z-index: 999; }
  .imp-barra button { width: 48%; border: 0; border-radius: 999px; padding: 12px 0; font-size: 15px; font-weight: bold; font-family: Arial, sans-serif; cursor: pointer; }
  .imp-fechar { background: #ECEFF1; color: #37474F; }
  .imp-print { background: var(--imp-cor, #006B28); color: #fff; }
  body { padding-bottom: 62px; }
  @media print { .imp-barra { display: none; } body { padding-bottom: 0; } }
@endif
</style>
@if ($navegador)
  {{-- A janela de impressão se abre sozinha: quem clicou em "imprimir" já
       disse o que queria, e um segundo clique no diálogo é só atrito. --}}
  <script>window.addEventListener('load', () => window.print())</script>
@endif
</head>
<body>

@include('impressao._pagina-abre', ['titulo' => 'ORDEM DE SERVIÇO', 'numero' => $os->numeroFormatado()])

      <table class="topo">
        <tr>
          <td><span class="topo-lbl">Exercício</span>
              <span class="topo-val">{{ $os->ano ?? '—' }}</span></td>
          <td><span class="topo-lbl">Emitida em</span>
              <span class="topo-val">{{ $os->created_at?->format('d/m/y H:i') }}</span></td>
          <td><span class="topo-lbl">Natureza</span>
              <span class="topo-val">{{ \App\Models\OrdemServico::NATUREZAS[$os->natureza] ?? '—' }}</span></td>
          <td><span class="topo-lbl">Prioridade</span>
              <span class="topo-val">{{ \App\Models\OrdemServico::PRIORIDADES[$os->prioridade] ?? '—' }}</span></td>
          <td><span class="topo-lbl">Situação</span>
              <span class="topo-val">{{ $os->situacaoTag()['texto'] }}</span></td>
        </tr>
      </table>
      <div class="topo-regua"></div>

      <div class="sec">
        <div class="sec-tit">{{ $sec('Objeto') }}</div>
        <div class="txt">{{ $os->objeto }}</div>
      </div>

      @if ($os->descricao)
        <div class="sec">
          <div class="sec-tit">{{ $sec('Detalhamento') }}</div>
          <div class="txt">{{ $os->descricao }}</div>
        </div>
      @endif

      @if ($os->lote || $os->protocolo)
        <div class="sec">
          <div class="sec-tit">{{ $sec('Referências') }}</div>
          @if ($os->lote)
            <div>Imóvel: Quadra {{ $os->lote->quadra ?? '—' }} · Lote {{ $os->lote->numero_lote ?? '—' }}
                 — {{ $os->lote->bairroOficial() }}</div>
            {{-- Documento: o nome OFICIAL do bairro; o do desenho é só do mapa. --}}
          @endif
          @if ($os->protocolo)
            <div>Protocolo: {{ $os->protocolo->numero }}</div>
          @endif
        </div>
      @endif

      <div class="sec">
        <div class="sec-tit">{{ $sec('Período de execução') }}</div>
        @if ($os->regime === 'dias' && $os->jornadas->count())
          <table class="dias">
            <tr><th class="dia">Dia</th><th class="hora">Horário</th><th>Observação</th></tr>
            @foreach ($os->jornadas as $j)
              <tr>
                <td class="dia">{{ $j->data->format('d/m/Y') }}</td>
                <td class="hora">
                  @if ($j->hora_inicio && $j->hora_fim)
                    {{ substr($j->hora_inicio, 0, 5) }} às {{ substr($j->hora_fim, 0, 5) }}
                  @elseif ($j->hora_inicio)
                    a partir das {{ substr($j->hora_inicio, 0, 5) }}
                  @elseif ($j->hora_fim)
                    até às {{ substr($j->hora_fim, 0, 5) }}
                  @else
                    <span class="vazio">sem horário marcado</span>
                  @endif
                </td>
                <td>{{ $j->observacao }}</td>
              </tr>
            @endforeach
          </table>
        @else
          <div>{{ ucfirst($os->quandoRotulo()) }}</div>
        @endif
      </div>

      {{-- A CIÊNCIA é o que transforma a ordem em delegação: sem ela, na hora
           de cobrar, "não fiquei sabendo" não se distingue de "fiquei e não
           fiz". Quem assinou pelo sistema aparece com o traço e a data; quem
           não assinou recebe a linha para assinar no papel. --}}
      <div class="sec">
        <div class="sec-tit">{{ $sec('Ciência dos designados') }}</div>
        <table class="ciencia">
          @foreach ($os->fiscais->chunk(2) as $par)
            <tr>
              @foreach ($par as $f)
                <td>
                  @if ($f->pivot->assinatura)
                    <img class="assina" src="{{ $f->pivot->assinatura }}" alt="">
                  @else
                    <div class="vao"></div>
                  @endif
                  <div class="linha">
                    <span class="nome">{{ $f->name }}</span>
                    @if ($f->matricula)<span class="papel"> · matrícula {{ $f->matricula }}</span>@endif
                    <div class="quando">
                      @if ($f->pivot->ciencia_em)
                        Ciência em {{ \Illuminate\Support\Carbon::parse($f->pivot->ciencia_em)->format('d/m/Y H:i') }},
                        pelo sistema
                      @else
                        Data: ____/____/________
                      @endif
                    </div>
                  </div>
                </td>
              @endforeach
              @if ($par->count() === 1)<td></td>@endif
            </tr>
          @endforeach
        </table>
      </div>

      @if ($os->encerramento)
        <div class="sec">
          <div class="sec-tit">{{ $sec('Encerramento') }}</div>
          <div class="txt">{{ $os->encerramento }}</div>
          @if ($os->encerrada_em)
            <div class="quando">Registrado em {{ $os->encerrada_em->format('d/m/Y H:i') }}</div>
          @endif
        </div>
      @endif

      <div class="sec">
        <div class="sec-tit">{{ $sec('Determinação') }}</div>
        <table class="ciencia">
          <tr>
            <td>
              {{-- A assinatura de quem DETERMINA é o que transforma um pedido
                   em ordem: é dela que o fiscal se vale se depois perguntarem
                   por que ele estava ali. --}}
              @if ($os->assinatura_emitente)
                <img class="assina" src="{{ $os->assinatura_emitente }}" alt="">
              @else
                <div class="vao"></div>
              @endif
              <div class="linha">
                <span class="nome">{{ $os->emitente?->name ?? '—' }}</span>
                @if ($os->emitente?->matricula)
                  <span class="papel"> · matrícula {{ $os->emitente->matricula }}</span>
                @endif
                <span class="papel"> · coordenação</span>
                <div class="quando">
                  Emitida em {{ $os->created_at?->format('d/m/Y H:i') }}
                  @if ($os->assinada_em)
                    · assinada em {{ $os->assinada_em->format('d/m/Y H:i') }}, pelo sistema
                  @endif
                </div>
              </div>
            </td>
            <td></td>
          </tr>
        </table>
      </div>

      @if ($rodape)
        <div class="rodape">{!! implode(' &nbsp;·&nbsp; ', array_map('e', $rodape)) !!}</div>
      @endif

@include('impressao._pagina-fecha')

@if ($navegador)
  @include('impressao._tema-janela')
  <div class="imp-barra">
    <button type="button" class="imp-fechar" onclick="fecharImpressao()">Fechar</button>
    <button type="button" class="imp-print" onclick="window.print()">Imprimir</button>
  </div>
@endif
</body>
</html>
