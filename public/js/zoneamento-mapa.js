/**
 * ZONEAMENTO NO MAPA (24/12/2026) — camada que se LIGA para consultar.
 *
 * Decisão dele: não fica fixa. O mapa sempre abre sem ela (camadas-mapa.js não
 * a lembra), e é o primeiro item do painel Camadas. A tinta é leve, com o
 * contorno na cor, para o lote (ou o telhado, no satélite) continuar à vista.
 *
 * O servidor funde os lotes vizinhos de mesma zona de cada quadra num desenho
 * só, então a cidade inteira cabe na camada e ela vale em qualquer aproximação. Lote com
 * mais de uma zona sai listrado, com as cores das duas: o sistema não escolhe.
 * Não recebe clique: o lote por baixo continua abrindo o balão.
 * Servidor: GET /api/mapa/zoneamento (ZoneamentoDosLotes::daCidade).
 */

const znState = {
  /** @type {?{zonas:Object<string,?string>, ressalvas:string[], features:any[]}} */ dados: null,
  /** @type {L.GeoJSON|null} */ camada: null,
  /** @type {L.LayerGroup|null} */ siglas: null,
  /** @type {?string} zona isolada na legenda; '' = sem zona */ foco: null,
  /** legenda recolhida: a camada continua ligada */ recolhida: false,
  pedido: 0,
  /** o desenho e a versão dele @type {?Promise<?{d:any, versao:string}>} */ guardado: null,
  conferidoEm: 0,
  /** conferindo por trás */ conferindo: false,
  /** a barra só aparece depois deste instante (performance.now) */ barraDesde: 0,
  /** @type {any} */ espera: null,
}

registrarCamada({
  id: 'zoneamento', grupo: 'Zoneamento', rotulo: 'Zoneamento', padrao: false,
  aoMudar: ligada => {
    if (!ligada) { _apagarZoneamento(); return }
    if (camadaLigada('etapas')) ligarCamada('etapas', false)   // as duas pintam a quadra
    carregarZoneamentoDoMapa()
  },
})

/** Onde cada fase termina na barra. Sem nada a refazer, o download começa logo depois da conferência. */
const PCT_CONFERIDO = 50, PCT_REFEITO = 75, PCT_BAIXADO = 80

/** Por quanto tempo uma conferência vale: religar a camada logo depois não pergunta de novo. */
const ZN_CONFERIDO_VALE = 2 * 60 * 1000

/**
 * Pinta na hora o último desenho guardado e só depois confere se algo mudou: a
 * conferência passa por todos os lotes e leva segundos. A barra aparece se
 * demorar, ou na primeira vez, quando não há nada guardado.
 * @param {boolean} [mudou] uma zona ou um lote acabou de ser gravado: confere já
 */
async function carregarZoneamentoDoMapa(mudou = false) {
  const mapa = mapaState?.obj
  if (!mapa || !camadaLigada('zoneamento')) return
  const vez = ++znState.pedido
  const desistiu = () => vez !== znState.pedido || !camadaLigada('zoneamento')   // desligada (ou pedida de novo) no meio
  znState.barraDesde = performance.now() + 400
  const demorou = setTimeout(() => { if (!desistiu() && !znState.camada) _progressoDoZoneamento('Baixando as zonas…', 0) }, 450)
  try {
    if (!(mudou && znState.camada)) {
      let g = await _zoneamentoGuardado()
      if (desistiu()) return
      if (!g) {
        clearTimeout(demorou)
        znState.barraDesde = 0
        _progressoDoZoneamento('Conferindo as zonas…', 0)
        g = await _baixarZoneamento(desistiu)
        if (!g || desistiu()) return
        znState.guardado = Promise.resolve(g)
        znState.conferidoEm = Date.now()
      }
      await _pintarZoneamento(g, mapa, desistiu)
      if (desistiu()) return
      if (!document.getElementById('zn-carga')?.hidden) {
        _progressoDoZoneamento('Escrevendo as siglas…', 100)
        // O canvas pinta no quadro seguinte, e a barra ainda precisa de um instante para se ver cheia.
        await new Promise(r => setTimeout(r, 300))
      }
    }
  } catch (e) {
    if (desistiu()) return
    console.error(e)
    toast('Não foi possível carregar o zoneamento.', 'err')
    ligarCamada('zoneamento', false)
    return
  } finally {
    clearTimeout(demorou)
    if (vez === znState.pedido) _progressoDoZoneamento()
  }
  if (!desistiu() && (mudou || Date.now() - znState.conferidoEm > ZN_CONFERIDO_VALE)) await _conferirZoneamento(mapa, desistiu, mudou)
}

/**
 * O último desenho que o servidor guardou, ou o que já está aqui. Null: ainda não há.
 * @returns {Promise<?{d:any, versao:string}>}
 */
function _zoneamentoGuardado() {
  znState.guardado ??= (async () => {
    const r = await fetch('/api/mapa/zoneamento?guardado=1', { headers: { Accept: 'application/json' } })
    if (!r.ok) throw new Error(`zoneamento: ${r.status}`)
    return r.status === 204 ? null : { d: await r.json(), versao: r.headers.get('X-Versao') || '' }
  })()
  const pedido = znState.guardado
  pedido.then(g => { if (!g && znState.guardado === pedido) znState.guardado = null },
    () => { if (znState.guardado === pedido) znState.guardado = null })   // falhou: a próxima tenta de novo
  return pedido
}

/** Por trás, com o mapa livre: repinta só se o servidor disser que mudou. */
async function _conferirZoneamento(mapa, desistiu, mudou) {
  znState.barraDesde = Infinity
  znState.conferindo = true
  _legendaDoZoneamento()
  try {
    const g = await _baixarZoneamento(desistiu, (await znState.guardado)?.versao)
    if (desistiu()) return
    if (g) {
      znState.guardado = Promise.resolve(g)
      await _pintarZoneamento(g, mapa, desistiu)
      if (desistiu()) return
    }
    znState.conferidoEm = Date.now()
  } catch (e) {
    if (desistiu()) return
    console.error(e)
    if (mudou) toast('A mudança foi gravada, mas a pintura do zoneamento não atualizou. Desligue e ligue o zoneamento.', 'err')
  } finally {
    if (!desistiu()) { znState.conferindo = false; _legendaDoZoneamento() }
  }
}

/**
 * Baixa medindo desde o começo: quase toda a espera é o servidor conferindo (e, depois
 * de lançar uma lei, refazendo) as zonas, e ele conta o andamento uma linha por vez.
 * A última linha traz o tamanho; dali em diante vem o desenho.
 * @param {string} [tenho] a versão que já está no mapa: se for a mesma, devolve null
 */
async function _baixarZoneamento(desistiu, tenho = '') {
  const r = await fetch('/api/mapa/zoneamento?andamento=1&tenho=' + encodeURIComponent(tenho), { headers: { Accept: 'application/json' } })
  if (!r.ok || !r.body) throw new Error(`zoneamento: ${r.status}`)
  const leitor = r.body.getReader(), partes = []
  let linhas = new Uint8Array(0), total = 0, lido = 0, base = PCT_CONFERIDO, versao = ''
  const receber = pedaco => {
    partes.push(pedaco); lido += pedaco.length
    _progressoDoZoneamento('Baixando as zonas…', base + (PCT_BAIXADO - base) * Math.min(1, lido / total))
  }
  for (;;) {
    const { done, value } = await leitor.read()
    if (done) break
    if (desistiu()) { leitor.cancel(); return null }
    if (total) { receber(value); continue }
    const junto = new Uint8Array(linhas.length + value.length)
    junto.set(linhas); junto.set(value, linhas.length); linhas = junto
    for (let fim; !total && (fim = linhas.indexOf(10)) >= 0; linhas = linhas.slice(fim + 1)) {
      const aviso = JSON.parse(new TextDecoder().decode(linhas.subarray(0, fim)))
      if (aviso.erro) throw new Error('zoneamento: o servidor parou no meio')
      if (aviso.igual) { leitor.cancel(); return null }
      if (aviso.tamanho) { total = aviso.tamanho; versao = aviso.versao; continue }
      const parte = aviso.feitos / aviso.total
      if (aviso.fase === 'refazer') {
        base = PCT_REFEITO
        _progressoDoZoneamento(`Refazendo o desenho: ${aviso.feitos} de ${aviso.total} ${aviso.total === 1 ? 'bairro' : 'bairros'}…`,
          PCT_CONFERIDO + (PCT_REFEITO - PCT_CONFERIDO) * parte)
      } else _progressoDoZoneamento('Conferindo as zonas…', PCT_CONFERIDO * parte)
    }
    if (total && linhas.length) receber(linhas)
  }
  if (!total || lido !== total) throw new Error(`zoneamento: vieram ${lido} de ${total} bytes`)
  return { d: JSON.parse(await new Blob(partes).text()), versao }
}

/** Desenha aos poucos, para a barra andar e a página não travar; a camada velha só sai com a nova pronta. */
async function _pintarZoneamento({ d }, mapa, desistiu) {
  if (!mapa.getPane('zoneamento')) {
    const p = mapa.createPane('zoneamento')
    p.style.zIndex = 442            // acima dos lotes e das quadras, abaixo do contorno do bairro e dos números
    p.style.pointerEvents = 'none'
  }
  const camada = L.geoJSON(null, { pane: 'zoneamento', interactive: false, style: _estiloDaArea })
  for (let i = 0, t = performance.now(); i < d.features.length; i++) {
    camada.addData(d.features[i])
    if (performance.now() - t < 40) continue
    _progressoDoZoneamento('Pintando o mapa…', PCT_BAIXADO + (95 - PCT_BAIXADO) * i / d.features.length)
    await new Promise(r => setTimeout(r))
    if (desistiu()) return
    t = performance.now()
  }
  _progressoDoZoneamento('Pintando o mapa…', 95)
  await new Promise(r => setTimeout(r))
  if (desistiu()) return
  znState.camada?.remove()
  znState.dados = d
  znState.camada = camada.addTo(mapa)
  _legendaDoZoneamento()
  clearTimeout(znState.espera)
  _desenharSiglas()
}

/** A barra sobre o mapa. Sem `texto`, libera o mapa. */
function _progressoDoZoneamento(texto, pct) {
  const caixa = document.getElementById('zn-carga')
  if (!caixa) return
  if (texto && performance.now() < znState.barraDesde) return
  caixa.hidden = !texto
  if (!texto) return
  const barra = caixa.querySelector('.fundo-prog-barra')
  document.getElementById('zn-carga-texto').textContent = texto
  document.getElementById('zn-carga-pct').textContent = `${Math.round(pct)}%`
  barra.style.width = `${pct}%`
  document.getElementById('zn-carga-prog').setAttribute('aria-valuenow', String(Math.round(pct)))
}

/** Depois de mudar a zona de um lote na ficha. */
function recarregarZoneamentoDoMapa() {
  znState.conferidoEm = 0
  if (camadaLigada('zoneamento')) carregarZoneamentoDoMapa(true)
}

// Lote corrigido no mapa (limparLotesDoMapa, app.js): a tinta acompanha o
// contorno novo. Com espera: a conferência passa pela cidade inteira, e uma
// correção pode recarregar os lotes mais de uma vez. Desligada, só fica
// anotado: ao religar, confere de novo.
let _znLotesTimer = null
document.addEventListener('lotes-alterados', () => {
  znState.conferidoEm = 0
  clearTimeout(_znLotesTimer)
  _znLotesTimer = setTimeout(recarregarZoneamentoDoMapa, 1500)
})

/** Troca de fundo (fundo-cadastral.js): tinta cheia no cadastral, leve no satélite. */
function repintarZoneamento() {
  znState.camada?.setStyle(_estiloDaArea)
}

function _apagarZoneamento() {
  znState.pedido++
  _progressoDoZoneamento()
  znState.camada?.remove(); znState.camada = null
  znState.siglas?.remove(); znState.siglas = null
  znState.dados = null
  znState.foco = null
  znState.recolhida = false
  znState.conferindo = false
  const leg = document.getElementById('zn-legenda')
  if (leg) leg.hidden = true
}

/* ── Cores ──────────────────────────────────────────────────────────── */

/**
 * A paleta do mapa de zoneamento de Nova York (ZoLa), escolhida por ele em
 * 24/12/2026: residência em amarelo, comércio em vermelho, serviço e indústria
 * em roxo, verde no verde. O que Nova York não tem ganhou um tom vizinho.
 */
const COR_DA_ZONA = {
  ZR1: '#FFF7A6', ZR2: '#FFF153', ZR3: '#FFEA00',
  ZC1: '#FFA89C', ZC2: '#F76E67', ZCA: '#E50000',
  ZS1: '#F3B3FF', ZS2: '#E187F3', ZS3: '#CF5CE6',
  ZECS: '#E88BC0',   // exclusiva de comércio e serviços: entre o vermelho e o roxo
  ZI1: '#A63CC4', ZI2: '#8A2BAA',
  ZREC: '#FBC27A', ZREC6: '#F5A94D', ZREC7: '#E88F2A',
  ZQU1: '#BFE3F5', ZQU2: '#8FCBEA',
  ZEIA: '#78D271', 'ÁREA VERDE': '#78D271', OUC: '#9A9A9A',
}
const MATIZ_DA_FAMILIA = { ZRU: 200, ZI: 285, ZE: 100, ZER: 45, ZEIA: 115, ZEIP: 30, ZEIS: 25, ZEI: 270, ZEIC: 340, ZEII: 260, ZC: 5, ZR: 54, ZS: 290, ZQU: 200, ZREC: 32 }

/** @param {string} zona */
function corDaZona(zona) {
  if (COR_DA_ZONA[zona]) return COR_DA_ZONA[zona]
  const m = /^([A-Z]+)(?:[ -]+[A-Z])?(\d*)/.exec(zona)
  let matiz = MATIZ_DA_FAMILIA[m?.[1]]
  if (matiz === undefined) { matiz = 0; for (const c of zona) matiz = (matiz * 31 + c.charCodeAt(0)) % 360 }
  // Número maior, tom mais escuro: ZRU1, ZRU2 e ZRU3 são parentes, mas se distinguem.
  return `hsl(${matiz}, 65%, ${70 - ((Number(m?.[2] || 1) - 1) % 7) * 6}%)`
}

const _listras = new Map()
/** Listras com as cores das zonas do lote. O mapa é em canvas, que aceita um padrão no lugar da cor. */
function _listrasDas(zonas) {
  const chave = zonas.join('|')
  if (!_listras.has(chave)) {
    const lado = 8, t = document.createElement('canvas')
    t.width = t.height = lado * zonas.length
    const c = t.getContext('2d'), n = t.width
    // Faixas a 45° que emendam nas bordas do quadro.
    for (let i = -zonas.length; i < zonas.length; i++) {
      c.fillStyle = corDaZona(zonas[(i + zonas.length) % zonas.length])
      c.beginPath()
      c.moveTo(i * lado, 0); c.lineTo((i + 1) * lado, 0)
      c.lineTo((i + 1) * lado + n, n); c.lineTo(i * lado + n, n)
      c.fill()
    }
    _listras.set(chave, c.createPattern(t, 'repeat'))
  }
  return _listras.get(chave)
}

const _temFoco = zonas => znState.foco === null || (znState.foco === '' ? !zonas.length : zonas.includes(znState.foco))

const _pintadoNaFerramenta = p => typeof zvPinta === 'function' && zvPinta(p.bairro)

/** Área fundida pinta com `nonzero`: senão, onde dois lotes se sobrepõem um pouco ficaria um buraco. */
const _estiloDaArea = f => ({ ..._estiloZona(f.properties), fillRule: f.geometry.type === 'Polygon' ? 'nonzero' : 'evenodd' })

function _estiloZona(p) {
  const sat = typeof fundoCadastral === 'function' && !fundoCadastral()
  // O bairro aberto em Aplicar zoneamento é pintado lá, lote a lote.
  if (!_temFoco(p.zonas) || _pintadoNaFerramenta(p)) return { stroke: false, fill: false }
  if (!p.zonas.length) {
    return { stroke: true, color: '#6B7280', weight: 1.2, opacity: .9, dashArray: '4 3', fill: znState.foco === '', fillColor: '#6B7280', fillOpacity: .4 }
  }
  const varias = p.zonas.length > 1
  const cor = corDaZona(p.zonas[0])
  return {
    stroke: true, color: cor, weight: 1.5, opacity: sat ? 1 : .9, dashArray: null,
    fill: true, fillColor: varias ? _listrasDas(p.zonas) : cor, fillOpacity: sat ? .28 : .4,
  }
}

/* ── As siglas sobre as áreas ───────────────────────────────────────── */

function _desenharSiglas() {
  const mapa = mapaState.obj
  znState.siglas?.remove(); znState.siglas = null
  if (nivelDoMapa(mapa) === 'municipio') return
  const vista = mapa.getBounds()
  // Os números de quadra e os nomes de bairro já escritos: a sigla desvia deles.
  const quadro = mapa.getContainer().getBoundingClientRect()
  const postas = [...mapa.getContainer().querySelectorAll('.rot-quadra, .rot-bairro')].map(e => {
    const c = e.getBoundingClientRect()
    return { x: c.left + c.width / 2 - quadro.left, y: c.top + c.height / 2 - quadro.top, larg: c.width, alt: c.height }
  }).filter(c => c.larg)
  const marcas = []
  const candidatas = znState.dados.features.map(f => f.properties)
    .filter(p => p.zonas.length && _temFoco(p.zonas) && !_pintadoNaFerramenta(p) && vista.contains(p.rotulo))
    .sort((a, b) => b.n - a.n)
  for (const p of candidatas) {
    const texto = p.zonas.join(' + ')
    const pt = mapa.latLngToContainerPoint(p.rotulo)
    const larg = texto.length * 10 + 6
    // Acima do número do lote; senão, abaixo. Onde não cabe, a cor já diz: melhor faltar sigla do que empilhar.
    const dy = [-23, 23].find(d => !postas.some(o =>
      Math.abs(o.x - pt.x) < (o.larg + larg) / 2 + 4 && Math.abs(o.y - pt.y - d) < (o.alt + 20) / 2 + 3))
    if (dy === undefined) continue
    postas.push({ x: pt.x, y: pt.y + dy, larg, alt: 20 })
    marcas.push(L.marker(p.rotulo, {
      pane: 'zoneamentoSiglas', interactive: false, keyboard: false,
      icon: L.divIcon({ className: 'zn-sigla', iconSize: [larg, 20], iconAnchor: [larg / 2, 10 - dy],
        html: `<span>${esc(texto)}</span>` }),
    }))
  }
  if (!mapa.getPane('zoneamentoSiglas')) {
    const p = mapa.createPane('zoneamentoSiglas')
    p.style.zIndex = 643
    p.style.pointerEvents = 'none'
  }
  znState.siglas = L.layerGroup(marcas).addTo(mapa)
}

/* ── A legenda: só as zonas à vista ─────────────────────────────────── */

function _legendaDoZoneamento() {
  const leg = document.getElementById('zn-legenda')
  if (!leg || !znState.camada) return
  const vista = mapaState.obj.getBounds()
  const conta = {}
  let varias = 0
  znState.camada.eachLayer(l => {
    const p = l.feature.properties
    if (!vista.intersects(l.getBounds())) return
    for (const z of p.zonas.length ? p.zonas : ['']) conta[z] = (conta[z] || 0) + p.n
    if (p.zonas.length > 1) varias += p.n
  })
  // A isolada continua na lista mesmo fora da vista: é por ela que se desfaz.
  if (znState.foco !== null) conta[znState.foco] ??= 0
  const lotes = n => `${fmtBR(n, 0)} lote${n === 1 ? '' : 's'}`
  const ordem = Object.keys(conta).sort((a, b) => (a === '') - (b === '') || a.localeCompare(b, 'pt-BR', { numeric: true }))
  // Recolhida, só o título: ela não desliga a camada, quem desliga é o painel Camadas.
  const rec = znState.recolhida
  leg.classList.toggle('recolhida', rec)
  const topo = `<button type="button" class="et-topo zn-topo" aria-expanded="${!rec}" title="${rec ? 'Abrir' : 'Minimizar'} a legenda" onclick="recolherLegendaDoZoneamento()">
      <b>${rec && znState.foco !== null ? `Zoneamento: só ${esc(znState.foco || 'sem zona')}` : 'Zoneamento à vista'}</b>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${rec ? 'm6 15 6-6 6 6' : 'm6 9 6 6 6-6'}"/></svg></button>`
  leg.innerHTML = rec ? topo : topo
    + (ordem.map(z => `<button type="button" class="et-item${znState.foco === z ? ' sel' : ''}${znState.foco !== null && znState.foco !== z ? ' apagado' : ''}"
        data-zona="${esc(z)}" aria-pressed="${znState.foco === z}" onclick="isolarZona(this.dataset.zona)">
        <i ${z ? `style="background:${corDaZona(z)}"` : 'class="zn-sem"'}></i>
        <span><b>${esc(z || 'Sem zona lançada')}</b><small>${z && znState.dados.zonas[z] ? esc(znState.dados.zonas[z]) + ' · ' : ''}${lotes(conta[z])}</small></span>
      </button>`).join('') || '<small class="zn-nota">Nenhum lote nesta parte do mapa.</small>')
    + (znState.conferindo ? '<small class="zn-nota" role="status">Conferindo se algo mudou…</small>' : '')
    + (varias ? `<small class="zn-nota">Listrado: ${lotes(varias)} com mais de uma zona.</small>` : '')
    + znState.dados.ressalvas.map(r => `<small class="zn-nota">${esc(r)}</small>`).join('')
  leg.hidden = false
}

function recolherLegendaDoZoneamento() {
  znState.recolhida = !znState.recolhida
  _legendaDoZoneamento()
  /** @type {?HTMLElement} */ const topo = document.querySelector('#zn-legenda .zn-topo')
  topo?.focus({ preventScroll: true })   // o botão foi redesenhado
}

/** Clique na legenda: só aquela zona no mapa; de novo, todas. */
function isolarZona(zona) {
  znState.foco = znState.foco === zona ? null : zona
  repintarZoneamento()
  _aoMoverZoneamento()
}

function _aoMoverZoneamento() {
  if (!znState.camada) return
  _legendaDoZoneamento()
  // Depois dos números de quadra, que chegam um instante após o movimento.
  clearTimeout(znState.espera)
  znState.espera = setTimeout(() => { if (znState.camada) _desenharSiglas() }, 250)
}

document.addEventListener('DOMContentLoaded', () => {
  const t = setInterval(() => {
    if (!mapaState?.obj) return
    clearInterval(t)
    mapaState.obj.on('moveend', _aoMoverZoneamento)
    if (camadaLigada('zoneamento')) carregarZoneamentoDoMapa()      // ligada antes de o mapa existir
    // Deixa baixado para quando ligar; em economia de dados, só baixa se pedir.
    else if (!/** @type {any} */ (navigator).connection?.saveData) setTimeout(() => { _zoneamentoGuardado().catch(() => { }) }, 3000)
  }, 200)
})
