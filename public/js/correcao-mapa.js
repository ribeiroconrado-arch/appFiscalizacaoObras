/**
 * PAINEL DE CORREÇÃO — corrigir as pendências sem perder o lugar.
 *
 * Antes, cada "ver no mapa" da conferência fechava a janela; depois de
 * unificar, desmembrar ou editar, voltar era reabrir a ficha do topo e
 * procurar de novo a pendência. Agora a lista fica num painel no mapa, à
 * direita, enquanto se corrige:
 *
 *   1. escolhe-se a pendência (o lote vem marcado e enquadrado);
 *   2. escolhe-se a correção — o painel oferece as que servem àquele problema;
 *   3. corrige-se com a ferramenta de sempre da alteração cadastral;
 *   4. gravou, a conferência se refaz sozinha: a pendência sai com ✓ e o
 *      painel vai para a próxima. Desistiu, o painel volta na mesma.
 *
 * Serve às duas conferências — a da IMPORTAÇÃO (ficha, importacoes.js) e a do
 * BAIRRO (conferencia-bairro.js) —, que têm o mesmo formato de resultado.
 */

const CORR_TIPOS_DESENHO = {
  invalido: { rotulo: 'Contorno inválido', curto: 'contorno inválido', cor: '#EF9F27' },
  repetido: { rotulo: 'Número repetido no arquivo', curto: 'número repetido', cor: '#EF9F27' },
  etapa: { rotulo: 'Conflito com o mapa (etapa)', curto: 'conflito da etapa', cor: '#E24B4A' },
}

/** As correções que o painel sabe lançar, com o nome do botão. */
const CORR_ACOES = {
  ficha: 'Abrir ficha do lote',
  editar: 'Editar lote', desmembramento: 'Desmembrar', unificacao: 'Unificar', quadra: 'Corrigir quadra',
  numero: 'Informar número', excluir: 'Excluir lote', desenho: 'Desenhar lote', justificar: 'Justificar',
  cadastro: 'É erro do cadastro',
}

const correcaoState = {
  aberto: false,
  /** @type {'importacao'|'bairro'|null} */
  origem: null,
  /** @type {Array<Object>} as pendências abertas, na ordem do painel */
  itens: [],
  /** chave da pendência em que se está */
  atual: null,
  /** @type {Array<Object>} resolvidas nesta sessão do painel (para o ✓ e a contagem) */
  resolvidas: [],
  filtro: null,
  busca: '',
  /** Uma ferramenta lançada daqui está em uso: o painel fica recolhido. */
  emFerramenta: false,
  iniciouEm: 0,
  /** Gravou alguma coisa desde que a ferramenta foi lançada. */
  gravou: false,
  /** A conferência está sendo refeita depois de uma gravação. */
  conferindo: false,
  /** Unificar pede o vizinho marcado antes. */
  esperaUnificar: false,
  /** @type {Map<number, {lat:number, lon:number}>} */
  posicoes: new Map(),
  /** Pintar todas as pendências no mapa, cada tipo na sua cor. Começa DESLIGADO. */
  cores: false,
  /** @type {L.Polygon|null} o véu fora do bairro */
  mascara: null,
  /** @type {L.Polygon|null} a linha do bairro isolado */
  contornoIsolado: null,
}

const correcaoAberta = () => correcaoState.aberto

/** A chave estável de uma pendência — a mesma vinda da janela ou montada aqui. */
function _corrChave(tipo, l) {
  return tipo + '|' + (l.lote_id ? 'l' + l.lote_id : 'i' + (l.inscricao || '') + '|' + (l.quadra ?? '') + '|' + (l.lote ?? ''))
}

/**
 * O painel também mostra os casos do LEVANTAMENTO DE 2022 da importação
 * (origem 'levantamento'): só para ver e, no aplicado, desfazer — não há o
 * que corrigir, nem "resolvidas". Os tipos são os da aba (LEV_TIPOS, importacoes.js).
 */
const _corrLev = () => correcaoState.origem === 'levantamento'
/** A origem é uma importação (a conferência dela ou o levantamento dela). */
const _corrDaImp = () => correcaoState.origem === 'importacao' || _corrLev()

const _corrTipo = t => (typeof CONF_TIPOS !== 'undefined' && CONF_TIPOS[t]) || CORR_TIPOS_DESENHO[t]
  || (t.startsWith('lev_') && typeof LEV_TIPOS !== 'undefined' && LEV_TIPOS[t.slice(4)]
    ? { rotulo: LEV_TIPOS[t.slice(4)].rotulo, curto: LEV_TIPOS[t.slice(4)].rotulo.toLowerCase(), cor: LEV_TIPOS[t.slice(4)].cor } : null)
  || { rotulo: t, curto: t, cor: '#888' }

// ── AS PENDÊNCIAS, DE ONDE ELAS VÊM ──────────────────────────

function _corrMontar() {
  const lista = []
  const junta = (tipo, itens) => (itens || []).forEach(l => lista.push({ ...l, tipo, chave: _corrChave(tipo, l) }))

  if (_corrLev()) {
    // Cada caso aponta para o lote novo (aplicado) ou para o de antes (os demais).
    const i = correcaoState.imp || impState.atual
    ;(i?.levantamento?.itens || [])
      .forEach(c => {
        const t = _levTipo(c)
        lista.push({ tipo: 'lev_' + t, chave: c.chave, caso: c, quadra: c.quadra, lote: (c.lotes || []).join(' + '),
          inscricao: (c.inscricoes || [])[0] || '',
          lote_id: (t === 'desm' || t === 'unif' ? c.novos?.[0]?.lote_id : c.lote_ids?.[0]) || null })
      })
  } else if (correcaoState.origem === 'importacao') {
    // A cópia do painel: outra ferramenta abrindo larga a importação (sairDaCuradoria).
    const i = correcaoState.imp || impState.atual
    const c = i?.conferencia_cadastro || {}
    const p = i?.pendencias_desenho || { invalidos: [], repetidos: [] }
    junta('invalido', p.invalidos)
    junta('repetido', p.repetidos)
    junta('etapa', p.etapa)
    junta('area_diferente', c.area_diferente)
    junta('nao_encontrados', c.nao_encontrados)
    junta('inativos', c.inativos)
    junta('sem_inscricao', c.sem_inscricao)
    junta('sem_lote', c.sem_lote)
  } else {
    const r = confState.resultado || {}
    const aberta = (tipo, l) => !_confJustificada(tipo, l)
    junta('area_diferente', (r.area_diferente || []).filter(l => aberta('area_diferente', l)))
    for (const t of ['nao_encontrados', 'inativos', 'sem_inscricao', 'sem_lote']) junta(t, (r[t] || []).filter(l => aberta(t, l)))
  }
  // A LISTA TODA em ordem de quadra e, dentro dela, de lote — sem separar por
  // tipo (pedido dele, 04/11/2026): o filtro de cima é que separa. O sort é
  // estável, então o mesmo lote com duas pendências mantém a ordem dos tipos.
  return lista.sort(_corrPorQuadraELote)
}

/** Quadra, depois lote: pelo número (12 antes de 100) e, empatado, pelo texto (80 antes de 80A; 4 antes de 4A). */
function _corrPorQuadraELote(a, b) {
  const num = v => parseInt(String(v ?? '').match(/\d+/)?.[0] ?? '', 10)
  const cmp = (x, y) => {
    const nx = num(x), ny = num(y)
    if (Number.isNaN(nx) !== Number.isNaN(ny)) return Number.isNaN(nx) ? 1 : -1   // sem número vai para o fim
    return (nx - ny || 0) || String(x ?? '').localeCompare(String(y ?? ''), 'pt-BR', { numeric: true })
  }
  return cmp(a.quadra, b.quadra) || cmp(a.lote, b.lote)
}

/** As pendências que o filtro e a pesquisa deixam à vista. */
function _corrVisiveis(incluirResolvidas = false) {
  const termos = _jtNorm(correcaoState.busca).split(/\s+/).filter(Boolean)
  const resolvidas = correcaoState.filtro === 'resolvidas'
  if (resolvidas && !incluirResolvidas) return []
  return (resolvidas ? correcaoState.resolvidas : correcaoState.itens).filter(it => {
    if (!resolvidas && correcaoState.filtro && it.tipo !== correcaoState.filtro) return false
    if (!termos.length) return true
    const texto = _jtNorm(`${it.inscricao || ''} q ${it.quadra ?? ''} l ${it.lote ?? ''} ${_corrTipo(it.tipo).curto} ${(it.caso?.inscricoes || []).join(" ")} ${it.caso?.motivo || ""}`)
    return termos.every(t => texto.includes(t))
  })
}

const _corrItem = () => correcaoState.itens.find(it => it.chave === correcaoState.atual) || null

// ── O QUE FAZER COM CADA PENDÊNCIA ───────────────────────────

/** A frase do problema e, logo depois, o que fazer. */
function _corrFrase(it) {
  if (it.tipo === 'invalido') return 'O contorno deste lote se cruza. Corrija os cantos com Editar lote, ou exclua e desenhe de novo.'
  if (it.tipo === 'repetido') return `O arquivo trazia dois lotes ${esc(it.lote)} na quadra ${esc(it.quadra)}: este entrou sem número. Informe o número certo, ou exclua o que sobrou.`
  if (it.tipo === 'etapa') return `O arquivo da etapa trazia o lote ${esc(it.lote ?? '—')} na quadra ${esc(it.quadra ?? '—')}, mas ${esc(it.detalhe)}: ele entrou sem número. Informe o número certo, ajuste o desenho ou exclua.`
  if (it.tipo === 'area_diferente') {
    if (it.fracao || it.fracoes) return esc(_confProblema(it))
    const cad = Number(it.area_cadastro) || 0, dif = Number(it.diferenca) || 0
    const rel = cad ? Math.abs(dif) / cad : 0
    const dica = rel > 0.3 && dif > 0 ? 'O desenho está bem maior que o cadastro: pode haver um lote vizinho junto. Desmembre.'
      : rel > 0.3 && dif < 0 ? 'O desenho está bem menor que o cadastro: pode faltar uma parte. Unifique com o vizinho ou edite os cantos.'
        : 'A diferença é pequena: ajuste os cantos com Editar lote.'
    return `${_confAreas(it)}. ${dica}`
  }
  return esc(_confProblema(it))
}

/** As correções que servem ao problema — a primeira é a recomendada. */
function _corrSugestoes(it) {
  const imp = correcaoState.origem === 'importacao'
  const justificar = imp ? [] : [...(it.inscricao ? ['cadastro'] : []), 'justificar']
  const cadastro = imp ? [] : ['cadastro']
  switch (it.tipo) {
    case 'area_diferente': {
      if (it.fracao || it.fracoes) return ['ficha', ...cadastro]
      const cad = Number(it.area_cadastro) || 0, dif = Number(it.diferenca) || 0
      const rel = cad ? Math.abs(dif) / cad : 0
      return rel > 0.3 && dif > 0 ? ['desmembramento', 'editar', 'unificacao', ...cadastro]
        : rel > 0.3 && dif < 0 ? ['unificacao', 'editar', 'desmembramento', ...cadastro]
          : ['editar', 'desmembramento', 'unificacao', ...cadastro]
    }
    case 'nao_encontrados':
    case 'sem_inscricao': return [...(imp ? ['numero'] : []), 'editar', 'quadra', ...justificar]
    case 'inativos': return ['desmembramento', 'unificacao', 'editar', ...justificar]
    case 'sem_lote': return ['desenho', ...justificar]
    case 'invalido': return ['editar', 'excluir']
    case 'repetido': return ['numero', 'excluir']
    case 'etapa': return ['numero', 'editar', 'excluir']
  }
  return ['editar']
}

// ── ABRIR, IR, FECHAR ────────────────────────────────────────

/**
 * Abre o painel. Chamado da ficha da importação ou da conferência do bairro,
 * com a pendência escolhida (ou a primeira).
 *
 * @param {'importacao'|'bairro'} origem
 * @param {string} [chave]
 */
async function abrirCorrecao(origem, chave) {
  const daImp = origem === 'importacao' || origem === 'levantamento'
  const mudou = correcaoState.origem !== origem
    || (daImp && correcaoState.impId !== impState.atual?.id)
    || (origem === 'bairro' && correcaoState.bairro !== confState.bairro)
  correcaoState.origem = origem
  correcaoState.impId = daImp ? impState.atual?.id : null
  correcaoState.imp = daImp ? impState.atual : null
  correcaoState.bairro = origem === 'bairro' ? confState.bairro : null
  if (mudou) { correcaoState.resolvidas = []; correcaoState.filtro = null; correcaoState.busca = ''; correcaoState.posicoes.clear() }
  correcaoState.itens = _corrMontar()
  correcaoState.atual = chave && correcaoState.itens.some(it => it.chave === chave) ? chave
    : (correcaoState.itens.some(it => it.chave === correcaoState.atual) ? correcaoState.atual : correcaoState.itens[0]?.chave ?? null)
  correcaoState.aberto = true
  correcaoState.emFerramenta = false
  correcaoState.conferindo = false
  correcaoState.esperaUnificar = false

  const rolavel = document.querySelector(daImp ? '#m-importacoes .jt-rolagem' : '#m-conferencia .jt-rolagem')
  if (rolavel) correcaoState.rolagemFicha = rolavel.scrollTop

  if (daImp) {
    fecharImportacoes()
    // Os lotes da importação só existem no mapa com a camada de revisão ligada.
    if (!camadaLigada('nao-publicados')) ligarCamada('nao-publicados', true)
    // A barra da importação sai: quem fala da importação agora é o painel.
    impState.noMapa = false
  } else {
    fModalBtn('m-conferencia')
    confState.noMapa = true
    confState.soFoco = false
    confState.filtro = null
    if (!camadaLigada('conferencia')) ligarCamada('conferencia', true)
  }
  if (typeof irPara === 'function') irPara('mapa')
  document.body.classList.add('com-correcao')
  _corrIsolar()
  _corrRepintar()
  if (daImp) pintarBarraImportacao()
  else pintarBarraConferencia()
  _corrPintar()
  const it = _corrItem()
  if (it) await _corrIr(it)
}

/** Fecha o painel. A pendência em que se estava fica guardada para a volta. */
function fecharCorrecao(semBarra = false) {
  if (!correcaoState.aberto) return
  correcaoState.aberto = false
  correcaoState.emFerramenta = false
  document.body.classList.remove('com-correcao')
  const p = document.getElementById('corr-painel')
  if (p) p.hidden = true
  _corrSoltar()
  _corrRepintar()
  if (correcaoState.origem === 'bairro') {
    confState.noMapa = false
    repintarConferencia()
    pintarBarraConferencia()
  } else {
    if (!impState.atual && correcaoState.imp) impState.atual = correcaoState.imp
    if (semBarra || !_impEmAndamento(impState.atual)) return
    // De volta, a barra da importação (com o "‹ Ficha") reaparece.
    impState.noMapa = true
    pintarBarraImportacao()
  }
}

/**
 * FECHAR O PAINEL É VOLTAR À JANELA de onde se veio — a ficha da importação
 * ou a conferência do bairro —, no mesmo ponto da lista, com o mesmo filtro e
 * a mesma pesquisa, e sem barra nenhuma sobrando no mapa.
 */
async function voltarAFichaDaCorrecao() {
  // A régua da alteração cadastral foi aberta pela correção: sai junto. Um
  // lote desenhado e não gravado é perguntado antes (fecharMesaPeloUsuario).
  if (typeof desenhoPendente !== 'undefined' && desenhoPendente) {
    confirmarAcao({
      titulo: 'Descartar o lote desenhado?',
      mensagem: 'O contorno desenhado ainda não foi gravado. Voltar à lista descarta o desenho.',
      textoBtn: 'Descartar e voltar', perigo: true,
      onConfirm: () => { desenhoPendente = null; voltarAFichaDaCorrecao() },
    })
    return
  }
  const origem = correcaoState.origem
  _corrFecharMesa()
  fecharCorrecao(true)
  const daImp = origem === 'importacao' || origem === 'levantamento'
  if (daImp) {
    if (impState.preCuradoria) sairPreCuradoria()
    impState.noMapa = false
    pintarBarraImportacao()
    if (correcaoState.impId) await abrirImportacao(correcaoState.impId)
  } else if (origem === 'bairro') {
    await abrirConferenciaBairro(correcaoState.bairro)
  }
  const rolagem = correcaoState.rolagemFicha || 0
  setTimeout(() => {
    const q = document.querySelector(daImp ? '#m-importacoes .jt-rolagem' : '#m-conferencia .jt-rolagem')
    if (q) q.scrollTop = rolagem
  }, 60)
}

/** Fecha a mesa (tela grande) ou o painel de cadastro (celular) que a correção abriu. */
function _corrFecharMesa() {
  const mesa = document.getElementById('cad-mesa')
  if (typeof ehMesaCadastral === 'function' && ehMesaCadastral()) {
    if (mesa && !mesa.hidden && typeof fecharMesaPeloUsuario === 'function') fecharMesaPeloUsuario()
  } else if (document.getElementById('grupo-cadastro')?.classList.contains('aberto') && typeof fecharPaineisMapa === 'function') {
    fecharPaineisMapa()
  }
}

/** Leva o mapa até a pendência e deixa o lote marcado, pronto para a ferramenta. */
async function _corrIr(it) {
  correcaoState.atual = it.chave
  correcaoState.esperaUnificar = false
  _corrPintar()
  _corrRepintar()
  const imp = _corrDaImp()
  // A alteração cadastral aberta: é dela que saem as ferramentas. O
  // levantamento só mostra — e a importação dele pode já estar publicada.
  if (_corrLev()) {
    if (!impState.atual && correcaoState.imp) impState.atual = correcaoState.imp
  } else if (imp) {
    // Outra ferramenta pode ter largado a importação no caminho: o painel a devolve.
    if (!impState.atual && correcaoState.imp) impState.atual = correcaoState.imp
    _ligarPreCuradoria(impState.atual)
    _abrirMesaDaCuradoria()
  } else if (typeof garantirPainelCadastroAberto === 'function') {
    garantirPainelCadastroAberto()
  }
  // Com a mesa já aberta de antes, a marcação podia estar desarmada: o clique
  // no vizinho abria o balão em vez de juntá-lo à seleção.
  if (!_corrLev() && typeof selecaoLivreNaMesa === 'function' && !selecaoAtiva()
      && !cadModo && !atoState.tipo) selecaoLivreNaMesa()
  if (!imp) {
    // As cores da conferência acendem a pendência em que se está.
    const i = confState.itens.findIndex(x => _corrChave(x.tipo, x) === it.chave)
    if (i >= 0) confState.idx = i
    repintarConferencia()
  }

  if (!it.lote_id) {
    // Sem lote (o imóvel do cadastro que falta desenhar): vai à quadra.
    const q = String(it.quadra ?? '').replace(/^0+/, '') || '0'
    const c = confState.resultado?.centros_quadras?.[q]
    if (!imp && c) mapaState.obj?.setView(c, ZOOM_DO_LOTE)
    else if (imp && impState.atual?.extensao) {
      const e = impState.atual.extensao
      mapaState.obj?.fitBounds([[e.sul, e.oeste], [e.norte, e.leste]], { padding: [30, 30] })
    }
    if (typeof limparSelecaoCadastral === 'function') limparSelecaoCadastral()
    return
  }

  try {
    const id = Number(it.lote_id)
    let pos = correcaoState.posicoes.get(id)
    if (!pos) {
      const r = await fetch('/api/imoveis/' + id, { headers: { Accept: 'application/json' } })
      const d = await r.json()
      if (!r.ok) throw new Error(d.message || 'Lote não encontrado.')
      pos = { lat: d.lat, lon: d.lon }
      correcaoState.posicoes.set(id, pos)
    }
    if (pos.lat && pos.lon) mapaState.obj?.setView([pos.lat, pos.lon], ZOOM_DO_LOTE)
    await destacarLoteQuandoCarregar(id)
    if (correcaoState.atual !== it.chave) return   // já se foi para outra
    const camada = mapaState.porId?.get(id)
    if (camada && typeof alternarSelecao === 'function' && !_corrLev()) {
      limparSelecaoCadastral()
      alternarSelecao(camada.feature, camada)
    }
  } catch (e) {
    toast(e.message, 'err')
  }
}

function _corrPasso(d) {
  if (correcaoState.filtro === 'resolvidas') return
  const vis = _corrVisiveis()
  if (!vis.length) return
  const i = vis.findIndex(it => it.chave === correcaoState.atual)
  _corrIr(vis[(i + d + vis.length) % vis.length])
}

function _corrIrPara(chave) {
  const it = correcaoState.itens.find(x => x.chave === chave)
  if (it) _corrIr(it)
}

function _corrFiltrar(tipo) {
  correcaoState.filtro = tipo && correcaoState.filtro !== tipo ? tipo : null
  _corrRepintar()
  const vis = _corrVisiveis()
  if (tipo !== 'resolvidas' && vis.length && !vis.some(it => it.chave === correcaoState.atual)) _corrIr(vis[0])
  else _corrPintar()
}

function _corrBuscar(campo) {
  correcaoState.busca = campo.value
  _corrPintarLista()
}

// ── CORRIGIR ─────────────────────────────────────────────────

/** Lança a ferramenta da correção escolhida, com o lote da pendência marcado. */
function corrigirCom(acao) {
  const it = _corrItem()
  if (!it) return
  const imp = correcaoState.origem === 'importacao'
  const lancar = () => {
    correcaoState.emFerramenta = true
    correcaoState.gravou = false
    correcaoState.iniciouEm = Date.now()
    _corrPintar()
  }
  switch (acao) {
    case 'ficha':
      _confAbrirFicha(Number(it.lote_id))
      return
    case 'editar':
      lancar()
      PranchetaCad.abrir('edicao', [Number(it.lote_id)], null, null, {
        quadra: it.quadra, numero_lote: it.lote,
        // Área diferente: a prancheta mostra quanto falta ou sobra para a do cadastro.
        areaAlvo: it.tipo === 'area_diferente' ? Number(it.area_cadastro) : undefined,
      }).catch(e => { correcaoState.emFerramenta = false; _corrPintar(); toast(e.message, 'err') })
      return
    case 'desenho':
      lancar()
      // A prancheta abre NA QUADRA da pendência, com quadra e lote já preenchidos
      // (sem isto valia o lote mais perto do centro do mapa — uma quadra qualquer).
      modoCadastral('desenho', { bairro: imp ? correcaoState.imp?.bairro : correcaoState.bairro, quadra: it.quadra, numero_lote: it.lote })
      toast('Desenhe o lote que falta. Ao gravar, a conferência se refaz sozinha.', 'aviso')
      return
    case 'numero':
      // Uma pergunta só, numa janela: o painel não precisa recolher.
      numerarLoteDaPreCuradoria()
      return
    case 'excluir':
      if (imp) { excluirLotesDaPreCuradoria(); return }
      lancar(); acionarFerramenta('apagar')
      return
    case 'cadastro':
      apontarErroDoCadastro(it.inscricao)
      return
    case 'justificar':
      _confJustificar(it.tipo, _confChave(it.tipo, it))
      return
    case 'unificacao':
      // Unificar pede o vizinho: com um lote só, o painel ensina o passo.
      if (typeof selState === 'undefined' || selState.ids.size < 2) {
        correcaoState.esperaUnificar = true
        _corrPintar()
        return
      }
      lancar(); acionarFerramenta('unificacao')
      return
    default:
      lancar(); acionarFerramenta(acao)
  }
}

// ── A VOLTA DAS FERRAMENTAS ──────────────────────────────────

/** Alguma ferramenta da alteração cadastral ainda está em uso? */
function _corrFerramentaEmUso() {
  return (typeof cadModo !== 'undefined' && !!cadModo)
    || (typeof atoState !== 'undefined' && !!atoState.tipo)
    || (typeof PranchetaCad !== 'undefined' && PranchetaCad.ativa?.())
    || (typeof desmMesa !== 'undefined' && !!desmMesa.ativa)
}

let _corrEncerrarTimer = null
document.addEventListener('ferramenta-encerrada', () => {
  if (!correcaoState.aberto || !correcaoState.emFerramenta) return
  // O próprio lançamento às vezes larga o modo anterior: isso não é a volta.
  if (Date.now() - correcaoState.iniciouEm < 700) return
  clearTimeout(_corrEncerrarTimer)
  _corrEncerrarTimer = setTimeout(() => {
    if (_corrFerramentaEmUso()) return
    correcaoState.emFerramenta = false
    if (correcaoState.gravou) {
      // Gravou: a conferência se refaz (abaixo) e o painel decide para onde ir.
      correcaoState.conferindo = true
      _corrPintar()
      return
    }
    // Desistiu: volta na mesma pendência, com o lote marcado de novo.
    const it = _corrItem()
    _corrPintar()
    if (it) _corrIr(it)
  }, 500)
})

let _corrRecarregarTimer = null
document.addEventListener('lotes-alterados', () => {
  if (!correcaoState.aberto) return
  // Só conta como correção o que veio de uma ferramenta lançada daqui.
  if (correcaoState.emFerramenta || Date.now() - correcaoState.iniciouEm < 15000) correcaoState.gravou = true
  if (correcaoState.origem !== 'importacao') return   // o bairro se reconfere sozinho (conferencia-bairro.js)
  clearTimeout(_corrRecarregarTimer)
  _corrRecarregarTimer = setTimeout(async () => {
    try {
      const id = correcaoState.impId
      if (!id) return
      let i = await _impPedir('/api/importacoes/' + id)
      if (await _impReconferirSePreciso(i)) i = await _impPedir('/api/importacoes/' + id)
      impState.atual = i
      correcaoState.imp = i
      _corrAtualizar()
    } catch { /* fica a lista de antes */ }
  }, 1600)
})

// A conferência do bairro foi refeita (ou uma pendência justificada).
document.addEventListener('conferencia-atualizada', () => {
  if (correcaoState.aberto && correcaoState.origem === 'bairro') _corrAtualizar()
})

/**
 * Depois de a conferência mudar: o que saiu da lista foi resolvido. Se a
 * pendência em que se estava saiu, o painel vai para a próxima.
 */
function _corrAtualizar() {
  const antes = correcaoState.itens
  const atual = _corrItem()
  const posicao = Math.max(0, _corrVisiveis().findIndex(it => it.chave === correcaoState.atual))
  correcaoState.itens = _corrMontar()
  const ficaram = new Set(correcaoState.itens.map(it => it.chave))
  const sairam = antes.filter(it => !ficaram.has(it.chave))
  correcaoState.resolvidas.push(...sairam.filter(it => !correcaoState.resolvidas.some(r => r.chave === it.chave)))
  correcaoState.conferindo = false

  if (atual && !ficaram.has(atual.chave)) {
    toast(`Q ${atual.quadra ?? '—'} · L ${atual.lote ?? '—'}: resolvida.`)
    const vis = _corrVisiveis()
    const prox = vis[Math.min(posicao, vis.length - 1)]
    if (prox) { _corrIr(prox); return }
    correcaoState.atual = null
    toast(correcaoState.itens.length ? 'Não há mais pendências neste filtro.' : 'Nenhuma pendência em aberto. Tudo conferido.')
  } else if (atual && correcaoState.gravou) {
    toast('Gravado, mas a pendência continua: confira a medida ou tente outra correção.', 'aviso')
  }
  correcaoState.gravou = false
  _corrPintar()
  _corrRepintar()
}

// ── O PAINEL ─────────────────────────────────────────────────

function _corrPainel() {
  let p = document.getElementById('corr-painel')
  if (!p) {
    p = document.createElement('aside')
    p.id = 'corr-painel'
    p.className = 'corr-painel'
    p.setAttribute('aria-label', 'Painel de correção')
    document.getElementById('t-mapa')?.appendChild(p)
  }
  return p
}

function _corrPintar() {
  const p = _corrPainel()
  p.hidden = !correcaoState.aberto
  if (!correcaoState.aberto) return
  const it = _corrItem()
  const total = correcaoState.itens.length + correcaoState.resolvidas.length
  const feitas = correcaoState.resolvidas.length
  const nome = _corrDaImp()
    ? (correcaoState.imp?.bairro || 'Importação') : (confState.oficial || confState.bairro || 'Bairro')
  const lev = _corrLev()
  p.classList.toggle('recolhido', correcaoState.emFerramenta)

  const cabeca = `
    <div class="corr-cab">
      <div class="corr-tit"><b>${lev ? 'Levantamento de 2022' : 'Correção cadastral'}</b>
        <button type="button" class="corr-x" onclick="voltarAFichaDaCorrecao()" title="Fechar e voltar à lista" aria-label="Fechar e voltar à lista">&#10005;</button></div>
    </div><div class="corr-nome">${esc(nome)}</div>`

  if (correcaoState.emFerramenta) {
    p.innerHTML = `${cabeca}
      <div class="corr-recolhido">
        <div>Corrigindo <b>Q ${esc(it?.quadra ?? '—')} · L ${esc(it?.lote ?? '—')}</b>. Termine na ferramenta, ou cancele: o painel volta sozinho.</div>
      </div>`
    return
  }

  const contaTipo = {}
  for (const x of correcaoState.itens) contaTipo[x.tipo] = (contaTipo[x.tipo] || 0) + 1
  // Filtros compactos: um segundo clique volta a mostrar todas as pendências.
  const cartao = (t, n) => {
    const at = correcaoState.filtro === t
    return `<button type="button" class="corr-filtro-btn" aria-pressed="${at}"
      title="${at ? 'Mostrar todas' : 'Mostrar só estas'}" onclick="_corrFiltrar(${jsArg(t)})">${esc(t === 'resolvidas' ? 'Resolvidas' : _corrTipo(t).curto)}<b>${n}</b></button>`
  }
  const cartoes = Object.entries(contaTipo).map(([t, n]) => cartao(t, n)).join('') + (lev ? '' : cartao('resolvidas', feitas))

  p.innerHTML = `${cabeca}
    <div class="corr-progresso">
      ${lev ? `<span><b>${correcaoState.itens.length}</b> caso${correcaoState.itens.length === 1 ? '' : 's'} nesta importação</span>` : `
      <span>${correcaoState.conferindo ? 'Conferindo de novo…' : `<b>${feitas}</b> de ${total} resolvida${total === 1 ? '' : 's'}`}</span>
      <div class="corr-barra" role="progressbar" aria-label="Pendências resolvidas" aria-valuemin="0" aria-valuemax="${total || 1}" aria-valuenow="${feitas}"><i style="width:${total ? Math.round(feitas * 100 / total) : 0}%"></i></div>`}
      <label class="corr-cores" title="Pinta no mapa os ${lev ? 'casos' : 'pendências'} do filtro atual, com uma cor por tipo">
        <input type="checkbox" id="corr-cores" ${correcaoState.cores ? 'checked' : ''} onchange="_corrAlternarCores(this.checked)"> Cores ${lev ? 'dos casos' : 'das pendências'} no mapa</label>
    </div>
    <div class="corr-filtros" aria-label="Tipos de pendência">${cartoes}</div>
    <label class="jt-busca corr-busca" for="corr-busca">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      <input type="search" id="corr-busca" placeholder="Pesquisar quadra, lote ou inscrição" autocomplete="off" value="${esc(correcaoState.busca)}" oninput="_corrBuscar(this)">
    </label>
    <div class="corr-conteudo"><div class="corr-lista" id="corr-lista"></div>
    <section class="corr-detalhe" id="corr-detalhe" aria-label="Pendência selecionada" aria-live="polite" hidden></section></div>
    <div class="corr-pe">
      <span class="corr-nav">
        <button type="button" class="btn sm" onclick="_corrPasso(-1)" title="Pendência anterior">&#8249; Anterior</button>
        <button type="button" class="btn sm" onclick="_corrPasso(1)" title="Próxima pendência">Próxima &#8250;</button>
      </span>
      <button type="button" class="btn sm" onclick="voltarAFichaDaCorrecao()">Voltar à lista</button>
    </div>`
  _corrPintarLista()
}

function _corrPintarLista() {
  const lista = document.getElementById('corr-lista')
  if (!lista) return
  const vis = _corrVisiveis(true)
  const resolvidas = correcaoState.filtro === 'resolvidas'
  const linha = it => {
    const t = _corrTipo(it.tipo)
    const medida = it.tipo === 'area_diferente' && it.diferenca != null
      ? `${it.diferenca > 0 ? '+' : '−'}${fmtNum(Math.abs(it.diferenca))} m²` : esc(t.curto)
    if (resolvidas) return `<div class="corr-item feita"><span>Q ${esc(it.quadra ?? '—')} · L ${esc(it.lote ?? '—')}</span><small>Resolvida</small></div>`
    const atual = it.chave === correcaoState.atual
    return `<button type="button" class="corr-item${atual ? ' atual' : ''}" ${atual ? 'id="corr-atual"' : ''} aria-pressed="${atual}" onclick="_corrIrPara(${jsArg(it.chave)})">
      <i style="background:${t.cor}"></i><span>Q ${esc(it.quadra ?? '—')} · L ${esc(it.lote ?? '—')}</span><small>${medida}</small></button>`
  }
  lista.innerHTML = vis.length ? vis.map(linha).join('')
    : `<div class="corr-vazio">${resolvidas ? 'Nenhuma pendência resolvida com esta pesquisa.' : correcaoState.itens.length ? 'Nenhuma pendência com este filtro ou pesquisa.' : 'Nenhuma pendência em aberto.'}</div>`
  const detalhe = document.getElementById('corr-detalhe')
  const it = !resolvidas && vis.find(x => x.chave === correcaoState.atual)
  if (detalhe) {
    detalhe.hidden = !it
    detalhe.innerHTML = ''
    if (it && it.caso) {
      // Um caso do levantamento: o que o cadastro diz e o que foi feito.
      const c = it.caso, tl = it.tipo.slice(4)
      const novos = (c.novos || []).map(n => `<b>${esc(n.lote)}</b> <span class="mono">${esc(n.inscricao || '')}</span>`).join(' · ')
      const feito = tl === 'nao' ? esc(c.motivo || '—')
        : (c.tipo === 'desmembrado' ? `Dividido em ${(c.novos || []).length}: ` : 'Unificados em ') + novos
          + (tl === 'desfeito' ? ` <span class="imp-sub">(desfeito${c.desfeito_em ? ' em ' + esc(c.desfeito_em) : ''})</span>` : '')
      detalhe.innerHTML = `<div class="corr-item-topo"><b>Q ${esc(it.quadra ?? '—')} · Lote ${esc(it.lote || '—')}</b></div>
      <div class="corr-tipo">${c.tipo === 'desmembrado' ? 'Desmembrado' : 'Unificado'} · ${esc(_corrTipo(it.tipo).rotulo)}</div>
      ${(c.inscricoes || []).length ? `<div class="imp-sub mono">${c.inscricoes.map(esc).join('<br>')}</div>` : ''}
      <p class="corr-frase">${feito}</p>
      ${c.cadastro ? `<p class="corr-frase imp-sub">Cadastro: ${esc(c.cadastro)}</p>` : ''}
      ${c.aviso ? `<p class="corr-dica">${esc(c.aviso)}</p>` : ''}
      ${tl === 'desm' || tl === 'unif' || tl === 'nao' ? `<div class="corr-acoes"><button type="button" class="btn sm" onclick="${tl === 'nao' ? 'descartarLevantamento' : 'desfazerLevantamento'}(${Number(correcaoState.impId)}, ${jsArg(c.chave)}, ${jsArg(`Q ${it.quadra ?? '—'} · L ${it.lote || '—'}`)})">${tl === 'nao' ? 'Descartar' : 'Desfazer'}</button></div>` : ''}`
    } else if (it) {
      const t = _corrTipo(it.tipo), sug = _corrSugestoes(it)
      const m2 = v => v == null || !Number.isFinite(Number(v)) ? '—' : `${fmtNum(Number(v))} m²`
      const areas = it.tipo === 'area_diferente' && !it.soma_fracoes ? `<div class="corr-medidas"><div><span>${it.fracao ? 'Fração ideal' : 'No desenho'}</span><b>${m2(it.area_desenho)}</b></div><div><span>No cadastro</span><b>${m2(it.area_cadastro)}</b></div><div><span>Diferença</span><b>${it.diferenca > 0 ? '+' : ''}${m2(it.diferenca)}</b></div></div>` : ''
      detalhe.innerHTML = `<div class="corr-item-topo"><b>Q ${esc(it.quadra ?? '—')} · Lote ${esc(it.lote ?? '—')}</b></div>
      <div class="corr-tipo">${esc(t.rotulo)}${it.inscricao ? ` · <span class="mono">${esc(it.inscricao)}</span>` : ''}</div>
      ${areas}<p class="corr-frase">${areas ? _corrFrase(it).replace(`${_confAreas(it)}. `, '') : _corrFrase(it)}</p>
      ${correcaoState.esperaUnificar ? '<p class="corr-dica">Toque no lote vizinho para marcá-lo junto (aparece em laranja) e toque em <b>Unificar</b> de novo.</p>' : ''}
      <div class="corr-acoes">${sug.map((a, i) => `<button type="button" class="btn sm${i === 0 ? ' primary' : ''}" onclick="corrigirCom(${jsArg(a)})">${CORR_ACOES[a]}</button>`).join('')}</div>`
    }
  }
  document.querySelectorAll('#corr-painel .corr-nav button').forEach(b => { b.disabled = resolvidas || !vis.length })
  const atual = document.getElementById('corr-atual')
  if (atual) lista.scrollTop = Math.max(0, atual.offsetTop - lista.offsetTop - lista.clientHeight / 2 + atual.clientHeight / 2)
}

// ── O BAIRRO ISOLADO E AS CORES ──────────────────────────────

/**
 * ISOLA O BAIRRO: o que fica fora do contorno dele é coberto por um véu escuro
 * que também segura o clique — dá para ver os vizinhos, mas não marcar um lote
 * de outro loteamento por engano. Sem contorno gerado (importação ainda não
 * salva), vale a área ocupada pelos lotes.
 */
function _corrIsolar() {
  _corrSoltar()
  const mapa = mapaState.obj
  if (!mapa) return
  const imp = _corrDaImp()
  const nome = imp ? correcaoState.imp?.bairro : correcaoState.bairro
  const f = typeof contornoState !== 'undefined' ? contornoState.dados?.features?.find(x => x.properties?.nome === nome) : null
  let aneis = null
  if (f) {
    const paraLatLng = anel => anel.map(([lon, lat]) => [lat, lon])
    aneis = (f.geometry.type === 'MultiPolygon' ? f.geometry.coordinates.flat() : f.geometry.coordinates).map(paraLatLng)
  } else {
    const e = imp ? correcaoState.imp?.extensao : null
    let b = e ? L.latLngBounds([[e.sul, e.oeste], [e.norte, e.leste]]) : null
    if (!b && !imp) {
      const centros = Object.values(confState.resultado?.centros_quadras || {})
      if (centros.length) b = L.latLngBounds(centros)
    }
    if (!b) return
    b = b.pad(0.08)
    aneis = [[b.getSouthWest(), b.getNorthWest(), b.getNorthEast(), b.getSouthEast()].map(p => [p.lat, p.lng])]
  }
  if (!mapa.getPane('isolar')) {
    // Acima dos lotes (400) e das quadras (440), abaixo da linha dos bairros (450).
    // SURDO: o painel não recebe clique; só a área PINTADA da máscara recebe
    // (abaixo). Ele tinha, pelo mapa em canvas, uma tela do tamanho do mapa
    // que ficava ali depois de fechada a correção, vazia e por cima dos lotes:
    // nenhum lote respondia ao clique até recarregar a página (19/10/2026).
    const pane = mapa.createPane('isolar')
    pane.style.zIndex = 445
    pane.style.pointerEvents = 'none'
  }
  // A máscara em SVG, e não no canvas do mapa: no SVG só a parte pintada
  // recebe o clique — fora do bairro ele é barrado; no buraco (o bairro) passa
  // direto para o lote. No canvas, a tela inteira barrava, buraco inclusive.
  correcaoState.svgIsolar ||= L.svg({ pane: 'isolar', padding: 0.5 })
  const mundo = [[-90, -360], [-90, 360], [90, 360], [90, -360]]
  correcaoState.mascara = L.polygon([mundo, ...aneis], {
    pane: 'isolar', renderer: correcaoState.svgIsolar, stroke: false, fillColor: '#0F172A', fillOpacity: .42,
    interactive: true, bubblingMouseEvents: false,
  }).addTo(mapa)
  correcaoState.mascara.on('click', e => L.DomEvent.stop(e))
  correcaoState.contornoIsolado = L.polygon(aneis, {
    pane: 'isolar', renderer: correcaoState.svgIsolar, color: '#FACC15', weight: 2.5, opacity: .95, fill: false, interactive: false,
  }).addTo(mapa)
}

function _corrSoltar() {
  correcaoState.mascara?.remove()
  correcaoState.contornoIsolado?.remove()
  correcaoState.mascara = correcaoState.contornoIsolado = null
}

function _corrAlternarCores(ligar) {
  correcaoState.cores = !!ligar
  _corrRepintar()
}

/** Repinta os lotes (e, no bairro, os selos "N sem lote"). */
function _corrRepintar() {
  if (correcaoState.origem === 'bairro' && typeof repintarConferencia === 'function') { repintarConferencia(); return }
  mapaState.camadas?.forEach(c => c.setStyle(estiloColorido(c.feature)))
}

/**
 * A cor de um lote com o painel aberto — chamada por corDaConferencia.
 * Cores desligadas: nada é pintado (o lote em que se está já vem marcado).
 * Ligadas: cada pendência na cor do tipo; a de agora, com a borda branca.
 */
function corDaCorrecao(f) {
  if (!correcaoState.cores) return null
  const id = Number(f.properties.id)
  const it = _corrVisiveis().find(x => Number(x.lote_id) === id)
  if (!it) return null
  const cor = _corrTipo(it.tipo).cor
  const atual = it.chave === correcaoState.atual
  return { color: atual ? '#FFFFFF' : cor, weight: atual ? 3.2 : 2, opacity: 1, fillColor: cor, fillOpacity: atual ? .7 : .45 }
}
