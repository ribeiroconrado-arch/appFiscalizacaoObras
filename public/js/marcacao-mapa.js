/**
 * MARCAR NO MAPA: por lote, por quadra ou por área (01/01/2027).
 *
 * A mesma barra aparece em três lugares:
 *   mesa  a alteração cadastral, enquanto nenhuma ferramenta foi escolhida;
 *   base  a Curadoria do mapa aberta: marca-se antes e então se
 *         aciona Aplicar zoneamento. Ali ela começa desarmada, e o toque no
 *         lote continua abrindo o balão até se escolher como marcar;
 *   zona  o Aplicar zoneamento aberto (zoneamento-lotes.js), com a marcação dele.
 * Nas duas primeiras os marcados ficam em selState (cadastro.js).
 *
 * O gesto é lido no contêiner do mapa, ANTES do Leaflet: assim ele vale em
 * qualquer aproximação, com ou sem os lotes desenhados, e o balão não abre por
 * baixo. Na mesa, o modo Lote continua sendo o clique de sempre (mapa.js).
 *
 * @typedef {{lote:(p:L.LatLng)=>void, quadra:(p:L.LatLng)=>void, area:(b:L.LatLngBounds)=>void}} DonoDaMarcacao
 */

const marcState = {
  /** nulo: desarmada @type {?('lote'|'quadra'|'area')} */ modo: null,
  /** onde a barra está @type {?('mesa'|'base'|'zona')} */ onde: null,
  /** @type {?{x:number, y:number, area:boolean, moveu:boolean}} */ gesto: null,
  /** dedos na tela: com dois é zoom, não marcação @type {Set<number>} */ dedos: new Set(),
  /** marcações anteriores (mesa e base), para desfazer @type {number[][]} */ antes: [],
  /** @type {number[]} */ ultima: [],
}

/** Quanto o dedo pode tremer e ainda ser um toque. */
const MARC_TREMOR_PX = 6

/** A mesa está aberta e sem ferramenta: o que se marca é do operador. */
function _mesaMarcando() {
  return typeof ehMesaCadastral === 'function' && ehMesaCadastral()
    && document.getElementById('cad-mesa')?.hidden === false
    && selState.modo === 'livre' && !cadModo && !atoState.tipo
}

/** A Curadoria do mapa está aberta, e nenhuma ferramenta dela está usando o mapa. */
function _baseMarcando() {
  return typeof baseDeLotesAberta === 'function' && baseDeLotesAberta() && !!document.getElementById('zv-mesa')
    && !(typeof ruaState !== 'undefined' && ruaState.ativa) && !(typeof ceState !== 'undefined' && ceState.ativo)
    && !(typeof _ferramentaComOClique === 'function' && _ferramentaComOClique())
}

const _ondeMarca = () => typeof zvAberto === 'function' && zvAberto() ? 'zona' : _mesaMarcando() ? 'mesa' : _baseMarcando() ? 'base' : null

/** Quem recebe o gesto agora. Nulo: o mapa funciona como sempre. @returns {?DonoDaMarcacao} */
function _donoDaMarcacao() {
  const onde = _ondeMarca()
  if (onde === 'zona') return ZV_MARCACAO
  return (onde === 'mesa' && marcState.modo !== 'lote') || (onde === 'base' && marcState.modo) ? MESA_MARCACAO : null
}

/** @param {'lote'|'quadra'|'area'} modo */
function marcarPor(modo) {
  // Na base, tocar no que está aceso desarma: o toque volta a abrir o balão.
  marcState.modo = marcState.onde === 'base' && marcState.modo === modo ? null : modo
  if (marcState.modo) mapaState.obj?.closePopup()
  pintarBarraDeMarcacao()
}

/* ── A barra ────────────────────────────────────────────────────────── */

const MARC_MODOS = [
  ['lote', 'Lote', 'Toque em cada lote'],
  ['quadra', 'Quadra', 'Toque num lote para marcar a quadra dele'],
  ['area', 'Área', 'Arraste um retângulo sobre os lotes'],
]

function pintarBarraDeMarcacao() {
  const barra = document.getElementById('marc-barra')
  if (!barra) return
  const onde = _ondeMarca(), naZona = onde === 'zona'
  if (onde !== marcState.onde) {
    marcState.onde = onde
    marcState.antes = []; marcState.ultima = onde && !naZona ? [...selState.ids] : []
    marcState.modo = naZona ? marcState.modo || 'lote' : onde === 'mesa' ? 'lote' : null
  }
  if (onde && !naZona) _anotarMarcacao()
  barra.hidden = !onde
  _arrastoDoMapa()
  if (barra.hidden) return

  const foco = /** @type {?HTMLElement} */ (document.activeElement)?.dataset?.marc
  if (naZona && zvState.etapa === 'conferir') {
    barra.innerHTML = `<div class="marc-modos" role="group" aria-label="Ver no mapa">
        <button type="button" data-marc="hoje" aria-pressed="${!zvState.fica}" onclick="zvVer(false)">Como está hoje</button>
        <button type="button" data-marc="fica" aria-pressed="${zvState.fica}" onclick="zvVer(true)">Como vai ficar</button></div>`
  } else {
    const n = naZona ? zvState.mk.size : selState.ids.size
    const podeVoltar = naZona ? zvState.antes.length : marcState.antes.length
    barra.innerHTML = `<div class="marc-modos" role="group" aria-label="Marcar por">${MARC_MODOS.map(([m, nome, dica]) =>
        `<button type="button" data-marc="${m}" aria-pressed="${marcState.modo === m}" title="${dica}" onclick="marcarPor('${m}')">${nome}</button>`).join('')}</div>
      <span class="marc-conta" role="status">${n ? `${fmtBR(n, 0)} lote${n === 1 ? ' marcado' : 's marcados'}` : 'Nada marcado'}</span>
      <button type="button" data-marc="desfazer" ${podeVoltar ? '' : 'disabled'} onclick="${naZona ? 'zvDesfazer()' : 'desfazerMarcacao()'}">Desfazer</button>
      <button type="button" data-marc="limpar" ${n ? '' : 'disabled'} onclick="${naZona ? 'zvLimpar()' : 'limparSelecaoCadastral()'}">Limpar</button>
      ${onde === 'base' && n ? '<button type="button" class="btn sm primary" data-marc="zona" onclick="abrirZoneamentoEmLotes()">Aplicar zoneamento</button>' : ''}`
  }
  // Redesenhar tirava o foco de quem usa o teclado.
  if (foco) /** @type {?HTMLElement} */ (barra.querySelector(`[data-marc="${foco}"]`))?.focus({ preventScroll: true })
}

/** Na área, o arrasto é do retângulo; fora dela, volta a mover o mapa. */
function _arrastoDoMapa() {
  const mapa = mapaState.obj
  if (!mapa) return
  const area = !!_donoDaMarcacao() && marcState.modo === 'area' && !(typeof zvAberto === 'function' && zvAberto() && zvState.etapa === 'conferir')
  const el = mapa.getContainer()
  if (area === el.classList.contains('marc-area')) return
  el.classList.toggle('marc-area', area)
  area ? mapa.dragging.disable() : mapa.dragging.enable()
}

/* ── O gesto ────────────────────────────────────────────────────────── */

/** No mapa em si, e não num botão ou controle por cima dele. */
const _noDesenho = ev => ev.target === ev.currentTarget || !!ev.target.closest?.('.leaflet-pane')

function _ligarMarcacaoNoMapa(mapa) {
  const el = mapa.getContainer()
  const quadro = document.createElement('div')
  quadro.className = 'marc-quadro'
  quadro.hidden = true
  el.appendChild(quadro)
  const ponto = ev => mapa.mouseEventToContainerPoint(ev)
  const largar = () => { marcState.gesto = null; quadro.hidden = true }

  el.addEventListener('pointerdown', ev => {
    marcState.dedos.add(ev.pointerId)
    if (marcState.dedos.size > 1) { if (marcState.gesto) marcState.gesto.moveu = true; quadro.hidden = true; return }
    if (!_donoDaMarcacao() || !_noDesenho(ev) || ev.button) { largar(); return }
    const p = ponto(ev)
    marcState.gesto = { x: p.x, y: p.y, area: el.classList.contains('marc-area'), moveu: false }
    if (marcState.gesto.area) el.setPointerCapture(ev.pointerId)
  }, true)

  el.addEventListener('pointermove', ev => {
    const g = marcState.gesto
    if (!g || marcState.dedos.size !== 1) return
    const p = ponto(ev)
    if (Math.hypot(p.x - g.x, p.y - g.y) > MARC_TREMOR_PX) g.moveu = true
    if (!g.area || !g.moveu) return
    quadro.hidden = false
    quadro.style.transform = `translate(${Math.min(p.x, g.x)}px, ${Math.min(p.y, g.y)}px)`
    quadro.style.width = Math.abs(p.x - g.x) + 'px'
    quadro.style.height = Math.abs(p.y - g.y) + 'px'
  }, true)

  const soltar = ev => {
    const so = marcState.dedos.size === 1, g = marcState.gesto, dono = _donoDaMarcacao()
    marcState.dedos.delete(ev.pointerId)
    if (ev.type === 'pointercancel') { largar(); return }
    if (g?.area && g.moveu && so && !quadro.hidden && dono) {
      const p = ponto(ev)
      dono.area(L.latLngBounds(mapa.containerPointToLatLng([g.x, g.y]), mapa.containerPointToLatLng(p)))
    }
    quadro.hidden = true      // o gesto fica até o clique, que precisa saber se moveu
  }
  // No documento: o dedo pode ser solto fora do mapa.
  document.addEventListener('pointerup', soltar, true)
  document.addEventListener('pointercancel', soltar, true)

  el.addEventListener('click', ev => {
    const dono = _donoDaMarcacao()
    if (!dono || !_noDesenho(ev)) return
    ev.stopImmediatePropagation()
    const moveu = marcState.gesto?.moveu
    largar()
    if (moveu) return
    const onde = mapa.mouseEventToLatLng(ev)
    marcState.modo === 'quadra' ? dono.quadra(onde) : dono.lote(onde)
  }, true)
  // Dois toques seguidos são dois lotes, e não zoom.
  el.addEventListener('dblclick', ev => { if (_donoDaMarcacao() && _noDesenho(ev)) ev.stopImmediatePropagation() }, true)
}

document.addEventListener('DOMContentLoaded', () => {
  const t = setInterval(() => {
    if (!mapaState?.obj) return
    clearInterval(t)
    _ligarMarcacaoNoMapa(mapaState.obj)
  }, 200)
})

/* ── Geometria ──────────────────────────────────────────────────────── */

/** O ponto está dentro? Anéis em [lng, lat]; furo desconta. @param {number[][][]} aneis */
function pontoNosAneis(lng, lat, aneis) {
  let dentro = false
  for (const a of aneis) {
    for (let i = 0, j = a.length - 1; i < a.length; j = i++) {
      if ((a[i][1] > lat) !== (a[j][1] > lat)
        && lng < (a[j][0] - a[i][0]) * (lat - a[i][1]) / (a[j][1] - a[i][1]) + a[i][0]) dentro = !dentro
    }
  }
  return dentro
}

/** O meio do retângulo que envolve o lote. */
function meioDosAneis(aneis) {
  let o = Infinity, s = Infinity, l = -Infinity, n = -Infinity
  for (const a of aneis) for (const [x, y] of a) { o = Math.min(o, x); l = Math.max(l, x); s = Math.min(s, y); n = Math.max(n, y) }
  return { caixa: [o, s, l, n], lng: (o + l) / 2, lat: (s + n) / 2 }
}

/* ── A mesa e a Curadoria do mapa como donas ───────────────── */

const _aneisDaFeicao = f => f.geometry?.type === 'MultiPolygon' ? f.geometry.coordinates.flat() : f.geometry?.coordinates ?? []

/** O selo do ícone da alteração cadastral só conta o que é dela. */
function _depoisDeMarcar() {
  if (_mesaMarcando()) marcarIndicadorControle('grupo-cadastro', selState.ids.size || null)
  pintarPainelCadastro()
}

/** Marca todos; se todos já estavam marcados, desmarca. Repinta uma vez só. @param {any[]} feicoes */
function _marcarNaMesa(feicoes) {
  const pre = impStatePre()
  const servem = feicoes.filter(f => !pre || Number(f.properties.importacao_id) === pre.id).map(f => f.properties.id)
  if (!servem.length) {
    toast(pre && feicoes.length ? `Na pré-curadoria só entram os lotes da importação nº ${pre.id}.` : lotesNaEscala(mapaState.obj) ? 'Nenhum lote aí.' : 'Aproxime o mapa até ver os lotes.', 'aviso')
    return
  }
  const tirar = servem.every(id => selState.ids.has(id))
  const novos = tirar ? [] : servem.filter(id => !selState.ids.has(id))
  // O teto é das correções da mesa; daqui da base os lotes só vão para o zoneamento.
  if (marcState.onde === 'mesa' && selState.ids.size + novos.length > selState.max) { toast(`Máximo de ${selState.max} lotes por correção.`, 'aviso'); return }
  if (tirar) servem.forEach(id => selState.ids.delete(id))
  else novos.forEach(id => selState.ids.add(id))
  servem.forEach(repintarLote)
  _depoisDeMarcar()
}
const impStatePre = () => (typeof impState !== 'undefined' ? impState.preCuradoria : null)

const _feicoesDoMapa = () => [...mapaState.porId.values()].map(c => c.feature)
const _feicaoEm = p => _feicoesDoMapa().find(f => pontoNosAneis(p.lng, p.lat, _aneisDaFeicao(f)))

/** Só alcança os lotes desenhados no mapa: o zoneamento completa a quadra na lista dele. @type {DonoDaMarcacao} */
const MESA_MARCACAO = {
  lote: p => { const f = _feicaoEm(p); _marcarNaMesa(f ? [f] : []) },
  quadra: p => {
    const q = _feicaoEm(p)?.properties
    _marcarNaMesa(q ? _feicoesDoMapa().filter(f => f.properties.bairro === q.bairro && f.properties.quadra === q.quadra) : [])
  },
  area: b => _marcarNaMesa(_feicoesDoMapa().filter(f => { const m = meioDosAneis(_aneisDaFeicao(f)); return b.contains([m.lat, m.lng]) })),
}

/** A marcação muda por muitos caminhos; aqui se vê o que mudou desde a última pintura. */
function _anotarMarcacao() {
  const agora = [...selState.ids]
  if (agora.length === marcState.ultima.length && agora.every(id => marcState.ultima.includes(id))) return
  marcState.antes.push(marcState.ultima)
  if (marcState.antes.length > 50) marcState.antes.shift()
  marcState.ultima = agora
}

function desfazerMarcacao() {
  const volta = marcState.antes.pop()
  if (!volta) return
  const mexidos = new Set([...selState.ids, ...volta])
  selState.ids.clear()
  volta.forEach(id => selState.ids.add(id))
  marcState.ultima = volta
  mexidos.forEach(repintarLote)
  _depoisDeMarcar()
}

// Na base, Esc solta os marcados e depois desarma. Na captura, antes do Esc geral (mapa.js).
document.addEventListener('keydown', ev => {
  if (ev.key !== 'Escape' || marcState.onde !== 'base' || (!selState.ids.size && !marcState.modo) || document.querySelector('.modal-bg.open')) return
  if (ev.target instanceof Element && ev.target.matches('input, textarea, select')) return
  ev.preventDefault(); ev.stopImmediatePropagation()
  if (selState.ids.size) limparSelecaoCadastral()
  else { marcState.modo = null; pintarBarraDeMarcacao() }
}, true)
