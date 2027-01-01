/**
 * APLICAR ZONEAMENTO EM VÁRIOS LOTES, com o mapa à vista (01/01/2027).
 *
 * Painel na lateral, e não janela: os lotes se marcam no mapa (marcacao-mapa.js:
 * lote, quadra ou área) ou na lista de quadras, e um lado acompanha o outro.
 *
 * Fica SÓ na Curadoria do mapa (as ferramentas de importação), que tem acesso restrito (decisão
 * dele, 01/01/2027). Com ela aberta dá para marcar os lotes antes e então
 * acionar a ferramenta, ou abri-la e marcar aqui.
 *
 * O bairro aberto é desenhado por este arquivo, inteiro e na cor da zona de
 * cada lote: assim a marcação vale em qualquer aproximação, e a conferência
 * mostra no mapa como está e como vai ficar. Podem ficar vários bairros abertos.
 *
 * De início só recebe quem está sem zona, que é o caso comum e não passa por
 * cima do que a lei já diz. Nada é gravado sem a conferência, e a gravação só
 * passa se o total continuar o mesmo.
 * Servidor: ZoneamentoController (bairros, bairro, area, previaVarios, salvarVarios).
 *
 * @typedef {{id:number, bairro:string, quadra:string, lote:string, zonas:string[], lei?:string[], aneis:number[][][],
 *            caixa:number[], lng:number, lat:number, desenho:?L.Polygon}} LoteDaZona  `lei` só em quem tem zona à mão
 */

const zvState = {
  aberto: false,
  /** @type {'marcar'|'conferir'} */ etapa: 'marcar',
  /** @type {{bairro:string, lotes:number, em_revisao:boolean}[]} */ bairros: [],
  /** os bairros já baixados @type {Map<string, LoteDaZona[]>} */ abertos: new Map(),
  /** @type {Map<number, LoteDaZona>} */ porId: new Map(),
  /** o bairro da lista de quadras */ atual: '',
  /** marcados @type {Set<number>} */ mk: new Set(),
  /** @type {number[][]} */ antes: [],
  /** devolver à lei, em vez de informar zona */ volta: false,
  /** todas as siglas à vista */ todas: false,
  /** na conferência: o mapa mostra como vai ficar */ fica: true,
  /** 0 de longe, 1 já se vê o lote, 2 de perto: decide o traço */ perto: 2,
  /** @type {?number} */ esperados: null,
  ocupado: '', vez: 0,
  /** @type {?L.LayerGroup} */ camada: null,
  /** @type {?L.Canvas} */ tela: null,
}

/** Siglas à vista antes de abrir a lista toda: as das tabelas de lote urbano. */
const ZV_SIGLAS_CURTAS = 8
const ZV_COR_MARCA = '#0B57D0'

const zvAberto = () => zvState.aberto
/** Este bairro está sendo pintado aqui: a camada Zoneamento deixa de pintá-lo (zoneamento-mapa.js). */
const zvPinta = bairro => zvState.aberto && zvState.abertos.has(bairro)

const _zv = id => /** @type {any} */ (document.getElementById(id))
const _zvLotes = n => `${fmtBR(n, 0)} lote${n === 1 ? '' : 's'}`
const _zvOrdem = (a, b) => a.localeCompare(b, 'pt-BR', { numeric: true })

/* ── Abrir e fechar ─────────────────────────────────────────────────── */

/**
 * Com os lotes que já estão marcados no mapa. Sem nenhum, se há uma importação
 * no mapa, abre no bairro dela, que é do que se está cuidando.
 */
function abrirZoneamentoEmLotes() {
  // A unidade de fração ideal não tem zona própria: vale a do terreno.
  const marcados = [...selState.ids].map(id => mapaState.porId.get(id)?.feature?.properties ?? state.lotes?.get(id)?.properties).filter(Boolean)
  _zvAbrir(marcados.map(p => ({ id: Number(p.terreno_id || p.id), bairro: p.bairro || '' })),
    typeof impState !== 'undefined' && impState.noMapa ? impState.atual?.bairro || '' : '')
}

/** @param {{id:number, bairro:string}[]} marcados @param {string} [bairro] */
function _zvAbrir(marcados, bairro = '') {
  if (zvState.aberto) return
  // Um ato cadastral começado é outro trabalho, e pergunta antes. Lotes só
  // marcados não se perdem: vêm para cá.
  const emUso = cadModo || atoState.tipo || (typeof desmMesa !== 'undefined' && desmMesa.ativa)
  if (!emUso) limparSelecaoCadastral()
  pedirFerramenta('zoneamento', async () => {
    fecharPaineisMapa()
    fecharMesaCadastral()
    const mapa = mapaState.obj
    mapa.closePopup()
    if (!mapa.getPane('zvMarcas')) {
      const p = mapa.createPane('zvMarcas')
      p.style.zIndex = '443'           // logo acima da camada Zoneamento, abaixo dos números
      p.style.pointerEvents = 'none'   // o gesto é lido no contêiner (marcacao-mapa.js)
    }
    zvState.tela ??= L.canvas({ pane: 'zvMarcas' })
    Object.assign(zvState, { aberto: true, etapa: 'marcar', atual: '', volta: false, todas: false, fica: true, esperados: null, ocupado: '',
      camada: L.layerGroup().addTo(mapa) })
    zvState.abertos.clear(); zvState.porId.clear(); zvState.mk.clear(); zvState.antes = []
    const vez = ++zvState.vez
    _zv('zv-zonas').value = ''; _zv('zv-fund').value = ''; _zv('zv-sem').checked = true
    _zv('zv-mesa').hidden = false
    _zv('zv-mesa').classList.remove('baixa')
    document.body.classList.add('com-zv')
    _zvPosicionar()
    window.addEventListener('resize', _zvPosicionar)
    zvState.perto = _zvPerto()
    mapa.on('zoomend', _zvAoAproximar)
    _zvPintar()
    _zvCarregarLista(vez)
    if (marcados.length) {
      const nomes = [...new Set(marcados.map(m => m.bairro).filter(Boolean))]
      if (!await _zvBaixar(nomes)) return
      const achou = marcados.filter(m => zvState.porId.has(m.id))
      achou.forEach(m => zvState.mk.add(m.id))
      _zvRepintar(achou.map(m => zvState.porId.get(m.id)))
      const perdidos = marcados.length - achou.length
      if (perdidos) toast(`${_zvLotes(perdidos)} sem bairro ou fora do cadastro ativo ${perdidos === 1 ? 'ficou' : 'ficaram'} de fora.`, 'aviso')
      _zvTrocarBairro(achou[0] ? zvState.porId.get(achou[0].id).bairro : nomes[0] || '')
      _zv('zv-quadras').querySelector('.zv-q-rolo .tem')?.scrollIntoView({ block: 'nearest' })
    } else if (bairro) {
      if (await _zvBaixar([bairro])) { _zvTrocarBairro(bairro); _zvEnquadrar(bairro) }
    }
  }, { convive: ['base', ...(emUso ? [] : ['curadoria'])] })
}

/** O ✕: pergunta se há marcação que se perderia. */
function zvPedirFechar() {
  if (!zvState.mk.size) { fecharZoneamentoEmLotes(); return }
  confirmarAcao({
    titulo: 'Fechar sem gravar?',
    mensagem: `${_zvLotes(zvState.mk.size)} ${zvState.mk.size === 1 ? 'marcado será desmarcado' : 'marcados serão desmarcados'}. Nenhuma zona foi gravada neles.`,
    textoBtn: 'Fechar sem gravar', perigo: true,
    onConfirm: () => fecharZoneamentoEmLotes(),
  })
}

function fecharZoneamentoEmLotes() {
  if (!zvState.aberto) return
  zvState.aberto = false
  zvState.vez++
  zvState.camada?.remove(); zvState.camada = null
  zvState.abertos.clear(); zvState.porId.clear(); zvState.mk.clear(); zvState.antes = []
  _zv('zv-mesa').hidden = true
  document.body.classList.remove('com-zv')
  window.removeEventListener('resize', _zvPosicionar)
  mapaState.obj.off('zoomend', _zvAoAproximar)
  pintarBarraDeMarcacao()
  _zvAvisarCamada()
}

/** Ao lado da régua de importação, se ela está à vista. */
function _zvPosicionar() {
  const base = document.getElementById('base-mesa'), mesa = _zv('zv-mesa')
  const pai = mesa.parentElement.getBoundingClientRect()
  mesa.style.left = base && !base.hidden && window.innerWidth >= 600 ? Math.round(base.getBoundingClientRect().right - pai.left + 8) + 'px' : ''
  const r = mesa.getBoundingClientRect()
  document.documentElement.style.setProperty('--zv-direita', Math.round(r.right - pai.left) + 'px')
}

/** A camada Zoneamento para (ou volta) de pintar os bairros abertos aqui. */
function _zvAvisarCamada() {
  if (!znState.camada) return
  repintarZoneamento()
  _aoMoverZoneamento()
}

/** No celular, recolhe para ver o mapa inteiro. */
function zvRecolher() {
  const baixa = _zv('zv-mesa').classList.toggle('baixa')
  _zv('zv-recolher').setAttribute('aria-expanded', String(!baixa))
  _zv('zv-recolher').setAttribute('aria-label', baixa ? 'Abrir o painel' : 'Recolher e ver o mapa')
}

/* ── Buscar os lotes ────────────────────────────────────────────────── */

async function _zvPedir(url, corpo) {
  const r = await fetch(url, corpo ? {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
    body: JSON.stringify(corpo),
  } : { headers: { Accept: 'application/json' } })
  const d = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(d.message || 'Não foi possível concluir.')
  return d
}

async function _zvCarregarLista(vez) {
  const sel = _zv('zv-bairro')
  try {
    if (!sel.dataset.comboPronto) sel.innerHTML = '<option value="">Carregando…</option>'
    const d = await _zvPedir('/api/zoneamento/bairros')
    if (vez !== zvState.vez) return
    zvState.bairros = d.bairros
    sel.innerHTML = '<option value="">Escolha o bairro</option>' + d.bairros.map(b =>
      `<option value="${esc(b.bairro)}">${esc(b.bairro)} (${_zvLotes(b.lotes)}${b.em_revisao ? ', em revisão' : ''})</option>`).join('')
    comboDeSelect(sel)
    sel.value = zvState.atual
  } catch (e) {
    if (vez === zvState.vez) toast(e.message, 'err')
  }
}

/**
 * Baixa e desenha os bairros que ainda não estão aqui.
 * @param {string[]} nomes @returns {Promise<boolean>} falso: falhou, ou a ferramenta fechou no meio
 */
async function _zvBaixar(nomes) {
  const faltam = nomes.filter(b => b && !zvState.abertos.has(b))
  if (!faltam.length) return true
  const vez = zvState.vez
  _zvOcupar(faltam.length === 1 ? `Carregando os lotes de ${faltam[0]}…` : `Carregando os lotes de ${faltam.length} bairros…`)
  try {
    for (const b of faltam) {
      const d = await _zvPedir('/api/zoneamento/bairro?bairro=' + encodeURIComponent(b))
      if (vez !== zvState.vez) return false
      if (!zvState.abertos.has(b)) _zvReceber(b, d.lotes)
    }
    _zvAvisarCamada()
    return true
  } catch (e) {
    if (vez === zvState.vez) toast(e.message, 'err')
    return false
  } finally {
    if (vez === zvState.vez) _zvOcupar('')
  }
}

/** @param {string} bairro @param {any[]} lotes */
function _zvReceber(bairro, lotes) {
  const lista = lotes.map(l => ({ ...l, bairro, ...meioDosAneis(l.aneis), desenho: null }))
  for (const l of lista) {
    zvState.porId.set(l.id, l)
    if (!l.aneis.length) continue     // cadastrado sem desenho: só pela lista
    l.desenho = L.polygon(l.aneis.map(a => a.map(([x, y]) => [y, x])), { pane: 'zvMarcas', renderer: zvState.tela, interactive: false, ..._zvEstilo(l) })
    zvState.camada.addLayer(l.desenho)
  }
  zvState.abertos.set(bairro, lista)
}

function _zvOcupar(texto) {
  zvState.ocupado = texto
  _zvPintarPe()
}

/* ── Marcar ─────────────────────────────────────────────────────────── */

/** Marca todos; se todos já estavam marcados, desmarca. @param {LoteDaZona[]} lotes */
function _zvMarcar(lotes) {
  if (!lotes.length) return
  zvState.antes.push([...zvState.mk])
  if (zvState.antes.length > 50) zvState.antes.shift()
  const tirar = lotes.every(l => zvState.mk.has(l.id))
  lotes.forEach(l => tirar ? zvState.mk.delete(l.id) : zvState.mk.add(l.id))
  _zvRepintar(lotes)
  _zvPintar()
}

function zvDesfazer() {
  const volta = zvState.antes.pop()
  if (!volta) return
  const mexidos = new Set([...zvState.mk, ...volta])
  zvState.mk = new Set(volta)
  _zvRepintar([...mexidos].map(id => zvState.porId.get(id)).filter(Boolean))
  _zvPintar()
}

function zvLimpar() {
  _zvMarcar([...zvState.mk].map(id => zvState.porId.get(id)))
}

const _zvEm = p => {
  for (const l of zvState.porId.values()) {
    const [o, s, e, n] = l.caixa
    if (p.lng >= o && p.lng <= e && p.lat >= s && p.lat <= n && pontoNosAneis(p.lng, p.lat, l.aneis)) return l
  }
  return null
}

/** O lote tocado; se o bairro dele ainda não está aberto, abre. @returns {Promise<?LoteDaZona>} */
async function _zvLoteEm(p) {
  const ja = _zvEm(p)
  if (ja) return ja
  const vez = zvState.vez
  try {
    const d = await _zvPedir(`/api/zoneamento/area?oeste=${p.lng}&leste=${p.lng}&sul=${p.lat}&norte=${p.lat}`)
    if (vez !== zvState.vez || !await _zvBaixar(d.bairros)) return null
    const l = _zvEm(p)
    if (!l) toast('Não há lote neste ponto.', 'aviso')
    return l
  } catch (e) {
    if (vez === zvState.vez) toast(e.message, 'err')
    return null
  }
}

/** Bairros novos que uma área pode abrir de uma vez. */
const ZV_BAIRROS_POR_AREA = 8

/** O que a barra do mapa pede (marcacao-mapa.js). @type {DonoDaMarcacao} */
const ZV_MARCACAO = {
  lote: p => _zvTocar(p, l => [l]),
  quadra: p => _zvTocar(p, l => zvState.abertos.get(l.bairro).filter(x => x.quadra === l.quadra)),
  area: async b => {
    if (zvState.etapa !== 'marcar' || zvState.ocupado) return
    const vez = zvState.vez
    try {
      const d = await _zvPedir(`/api/zoneamento/area?oeste=${b.getWest()}&leste=${b.getEast()}&sul=${b.getSouth()}&norte=${b.getNorth()}`)
      if (vez !== zvState.vez) return
      const novos = d.bairros.filter(x => !zvState.abertos.has(x))
      if (novos.length > ZV_BAIRROS_POR_AREA) { toast(`Essa área pega ${d.bairros.length} bairros. Aproxime o mapa e marque por partes.`, 'aviso'); return }
      if (!await _zvBaixar(novos)) return
      const dentro = [...zvState.porId.values()].filter(l => l.desenho && b.contains([l.lat, l.lng]))
      if (!dentro.length) { toast('Nenhum lote nessa área. Entra o lote que tem o meio dentro do retângulo.', 'aviso'); return }
      if (!dentro.some(l => l.bairro === zvState.atual)) _zvTrocarBairro(dentro[0].bairro)
      _zvMarcar(dentro)
    } catch (e) {
      if (vez === zvState.vez) toast(e.message, 'err')
    }
  },
}

/** @param {L.LatLng} p @param {(l:LoteDaZona)=>LoteDaZona[]} quais */
async function _zvTocar(p, quais) {
  if (zvState.etapa !== 'marcar' || zvState.ocupado) return
  const l = await _zvLoteEm(p)
  if (!l) return
  if (l.bairro !== zvState.atual) _zvTrocarBairro(l.bairro)
  _zvMarcar(quais(l))
  _zv('zv-quadras').querySelector(`[data-quadra="${CSS.escape(l.quadra)}"]`)?.closest('label').scrollIntoView({ block: 'nearest' })
}

/* ── A lista ────────────────────────────────────────────────────────── */

/** Escolheu no campo: abre o bairro e leva o mapa até ele. */
async function zvEscolheuBairro() {
  const b = _zv('zv-bairro').value
  if (b === zvState.atual) return
  if (!b) { _zvTrocarBairro(''); return }
  if (await _zvBaixar([b])) { _zvTrocarBairro(b); _zvEnquadrar(b) }
  else _zv('zv-bairro').value = zvState.atual
}

function _zvTrocarBairro(bairro) {
  zvState.atual = bairro
  _zv('zv-bairro').value = bairro
  _zvPintar()
}

/** O bairro inteiro no pedaço do mapa que o painel deixa livre. */
function _zvEnquadrar(bairro) {
  const com = zvState.abertos.get(bairro).filter(l => l.desenho)
  if (!com.length) return
  // Um lote solto a quilômetros (chácara, desenho fora do lugar) não pode afastar o bairro todo.
  const corte = eixo => { const v = com.map(l => l[eixo]).sort((a, b) => a - b), k = Math.floor(v.length * .03); return [v[k], v[v.length - 1 - k]] }
  const [o, e] = corte('lng'), [s, n] = corte('lat')
  const perto = com.filter(l => l.lng >= o && l.lng <= e && l.lat >= s && l.lat <= n)
  const b = L.latLngBounds(perto.flatMap(l => [[l.caixa[1], l.caixa[0]], [l.caixa[3], l.caixa[2]]]))
  const m = mapaState.obj.getContainer().getBoundingClientRect(), p = _zv('zv-mesa').getBoundingClientRect()
  const embaixo = p.width > m.width * .8
  mapaState.obj.fitBounds(b, { paddingTopLeft: [embaixo ? 12 : p.right - m.left + 16, 110], paddingBottomRight: [60, embaixo ? m.bottom - p.top + 8 : 40] })
}

/** @param {HTMLInputElement} c a caixa da quadra, ou a do bairro inteiro */
function zvMarcarPelaLista(c) {
  const todos = zvState.abertos.get(zvState.atual) || []
  _zvMarcar(c.dataset.quadra === undefined ? todos : todos.filter(l => l.quadra === c.dataset.quadra))
}

function _zvPintarLista() {
  const alvo = _zv('zv-quadras'), rolo = alvo.querySelector('.zv-q-rolo')?.scrollTop ?? 0
  const foco = /** @type {any} */ (document.activeElement)?.dataset?.quadra
  const lotes = zvState.abertos.get(zvState.atual)
  if (!lotes) {
    alvo.innerHTML = '<small class="zv-vazio">Escolha o bairro, ou toque num lote do mapa.</small>'
  } else {
    const quadras = {}
    for (const l of lotes) (quadras[l.quadra] ??= []).push(l)
    const marcados = ls => ls.reduce((n, l) => n + Number(zvState.mk.has(l.id)), 0)
    const linha = (ls, nome, quadra) => {
      const n = marcados(ls)
      const zonas = quadra === null ? [] : [...new Set(ls.map(l => l.zonas.join(' + ')))].sort(_zvOrdem)
      return `<label class="zv-q${n ? ' tem' : ''}${quadra === null ? ' zv-q-tudo' : ''}"><input type="checkbox" ${quadra === null ? '' : `data-quadra="${esc(quadra)}"`}
          ${n === ls.length ? 'checked' : ''} ${n && n < ls.length ? 'data-parte="1"' : ''} onchange="zvMarcarPelaLista(this)">
        <b>${esc(nome)}</b><span class="zv-q-zonas">${zonas.map(z => `<span><i style="background:${z ? corDaZona(z.split(' + ')[0]) : 'transparent'}"></i>${esc(z || 'sem zona')}</span>`).join('')}</span>
        <span class="zv-q-n">${n ? `${fmtBR(n, 0)} de ` : ''}${fmtBR(ls.length, 0)}</span></label>`
    }
    alvo.innerHTML = linha(lotes, 'O bairro inteiro', null)
      + `<div class="zv-q-rolo">${Object.keys(quadras).sort(_zvOrdem).map(q => linha(quadras[q], q ? `Quadra ${q}` : 'Sem quadra', q)).join('')}</div>`
    alvo.querySelectorAll('[data-parte]').forEach(c => { c.indeterminate = true })
    alvo.querySelector('.zv-q-rolo').scrollTop = rolo
    if (foco !== undefined) alvo.querySelector(`[data-quadra="${CSS.escape(foco)}"]`)?.focus({ preventScroll: true })
  }
  // Os outros bairros com lote marcado: não ficam escondidos atrás do campo.
  const fora = {}
  for (const id of zvState.mk) { const b = zvState.porId.get(id).bairro; if (b !== zvState.atual) fora[b] = (fora[b] || 0) + 1 }
  _zv('zv-outros').innerHTML = Object.keys(fora).sort(_zvOrdem).map(b =>
    `<button type="button" data-bairro="${esc(b)}" onclick="_zvTrocarBairro(this.dataset.bairro)"><span>Também em ${esc(b)}</span><b>${_zvLotes(fora[b])}</b></button>`).join('')
}

/* ── A zona ─────────────────────────────────────────────────────────── */

const _zvZonas = () => [...new Set(_zv('zv-zonas').value.split(',').map(z => z.trim().toUpperCase()).filter(Boolean))].sort(_zvOrdem)

function zvAlternarZona(z) {
  const zonas = _zvZonas()
  _zv('zv-zonas').value = (zonas.includes(z) ? zonas.filter(x => x !== z) : [...zonas, z]).join(', ')
  zvMudouZona()
}

/** Escolheu ou escreveu uma zona: deixa de ser "voltar à lei". */
function zvMudouZona() {
  if (_zvZonas().length) zvState.volta = false
  zvMudou()
}

/** Tira a zona informada à mão e deixa valer o que a lei diz. */
function zvVoltarALei() {
  zvState.volta = !zvState.volta
  if (zvState.volta) _zv('zv-zonas').value = ''
  zvMudou()
}

function zvMostrarSiglas() { zvState.todas = !zvState.todas; _zvPintarSiglas() }

function zvMudou() {
  _zvRepintar([...zvState.mk].map(id => zvState.porId.get(id)))   // quem recebe e quem fica muda o traço
  _zvPintarSiglas()
  _zvPintarPe()
}

function _zvPintarSiglas() {
  const zonas = _zvZonas(), todas = [...Object.keys(COR_DA_ZONA), 'ZEIS', 'ZEIS2']
  _zv('zv-siglas').innerHTML = todas.filter((z, i) => zvState.todas || i < ZV_SIGLAS_CURTAS || zonas.includes(z)).map(z =>
    `<button type="button" data-zona="${esc(z)}" aria-pressed="${zonas.includes(z)}" onclick="zvAlternarZona(this.dataset.zona)"><i style="background:${corDaZona(z)}"></i>${esc(z)}</button>`).join('')
  _zv('zv-mais').textContent = zvState.todas ? 'Mostrar menos' : `Mostrar as ${todas.length} zonas`
  _zv('zv-volta').setAttribute('aria-pressed', String(zvState.volta))
  _zv('zv-sem').disabled = _zv('zv-fund').disabled = zvState.volta
  _zv('zv-varias').hidden = zonas.length < 2
}

/** Este lote marcado recebe? */
const _zvRecebe = l => zvState.volta ? !!l.lei : !_zv('zv-sem').checked || !l.zonas.length
const _zvRecebem = () => [...zvState.mk].map(id => zvState.porId.get(id)).filter(_zvRecebe)

/* ── O mapa ─────────────────────────────────────────────────────────── */

/** @param {LoteDaZona} l */
function _zvEstilo(l) {
  const marcado = zvState.mk.has(l.id), recebe = marcado && _zvRecebe(l)
  const depois = zvState.etapa === 'conferir' && zvState.fica && recebe
  const zonas = depois ? (zvState.volta ? l.lei || [] : _zvZonas()) : l.zonas
  const sat = typeof fundoCadastral === 'function' && !fundoCadastral()
  return {
    // De longe, o traço de cada lote juntaria tudo num cinza só: fica a cor da zona.
    stroke: marcado || zvState.perto > 0,
    color: marcado ? ZV_COR_MARCA : '#5B6570', weight: !marcado ? .7 : zvState.perto === 2 ? 2.4 : 1.2, opacity: marcado ? 1 : .7,
    dashArray: marcado && !recebe ? '5 4' : null,
    fill: true,
    fillColor: zonas.length > 1 ? _listrasDas(zonas) : zonas.length ? corDaZona(zonas[0]) : marcado ? ZV_COR_MARCA : '#FFFFFF',
    fillOpacity: zonas.length ? (depois ? .75 : sat ? .45 : .6) : marcado ? .22 : sat ? .08 : .35,
  }
}

const _zvPerto = () => Math.max(0, Math.min(2, Math.floor(mapaState.obj.getZoom()) - 15))

/** Mudou a aproximação: o traço dos lotes entra, sai ou engrossa. */
function _zvAoAproximar() {
  const perto = _zvPerto()
  if (perto === zvState.perto) return
  zvState.perto = perto
  _zvRepintar([...zvState.porId.values()])
}

/** @param {LoteDaZona[]} lotes */
function _zvRepintar(lotes) {
  for (const l of lotes) {
    if (!l.desenho) continue
    l.desenho.setStyle(_zvEstilo(l))
    if (zvState.mk.has(l.id)) l.desenho.bringToFront()
  }
}

/** Troca de fundo (fundo-cadastral.js): o satélite pede tinta mais leve. */
function zvRepintarTudo() { _zvRepintar([...zvState.porId.values()]) }

/** O mapa mostra hoje ou depois. @param {boolean} fica */
function zvVer(fica) {
  zvState.fica = fica
  _zvRepintar([...zvState.mk].map(id => zvState.porId.get(id)))
  pintarBarraDeMarcacao()
}

/* ── O painel ───────────────────────────────────────────────────────── */

function _zvPintar() {
  const conf = zvState.etapa === 'conferir'
  _zv('zv-titulo').textContent = conf ? 'Conferir antes de gravar' : 'Aplicar zoneamento'
  _zv('zv-marcar').hidden = conf
  _zv('zv-conf').hidden = !conf
  if (!conf) { _zvPintarLista(); _zvPintarSiglas() }
  _zvPintarPe()
  pintarBarraDeMarcacao()
}

/** O que falta para conferir; vazio se nada falta. */
function _zvFalta() {
  const n = zvState.mk.size
  if (!n) return 'Marque os lotes no mapa ou as quadras na lista.'
  if (!zvState.volta && !_zvZonas().length) return `${_zvLotes(n)} ${n === 1 ? 'marcado' : 'marcados'}. Escolha a zona.`
  if (!_zvRecebem().length) {
    return zvState.volta ? 'Nenhum dos marcados tem zona informada à mão.'
      : 'Todos os marcados já têm zona. Para trocar, desmarque “Não mexer em quem já tem zona”.'
  }
  return !zvState.volta && !_zv('zv-fund').value.trim() ? 'Informe a lei ou o motivo.' : ''
}

/** "30 lotes recebem ZR2", ou "voltam a seguir a lei". */
function _zvFrase(n) {
  return zvState.volta ? `<b>${_zvLotes(n)}</b> ${n === 1 ? 'volta' : 'voltam'} a seguir a lei`
    : `<b>${_zvLotes(n)}</b> ${n === 1 ? 'recebe' : 'recebem'} <b>${esc(_zvZonas().join(' + '))}</b>`
}

function _zvPintarPe() {
  const pe = _zv('zv-pe')
  if (zvState.etapa === 'conferir') {
    pe.innerHTML = `<div class="btn-row"><div style="flex:1"></div>
      <button type="button" class="btn" ${zvState.ocupado ? 'disabled' : ''} onclick="zvVoltarAMarcar()">Voltar</button>
      <button type="button" class="btn primary" ${zvState.ocupado ? 'disabled' : ''} onclick="zvGravar()">${zvState.ocupado ? esc(zvState.ocupado) : `Gravar em ${_zvLotes(zvState.esperados)}`}</button></div>`
    return
  }
  const falta = _zvFalta(), recebem = falta ? 0 : _zvRecebem().length, ficam = zvState.mk.size - recebem
  pe.innerHTML = `<p role="status">${zvState.ocupado ? esc(zvState.ocupado) : falta ? esc(falta)
      : `${_zvFrase(recebem)}${ficam ? `; ${_zvLotes(ficam)} ${ficam === 1 ? 'fica como está (tracejado' : 'ficam como estão (tracejados'} no mapa)` : ''}.`}</p>
    <div class="btn-row"><div style="flex:1"></div><button type="button" class="btn primary" ${falta || zvState.ocupado ? 'disabled' : ''} onclick="zvConferir()">Conferir no mapa</button></div>`
}

/* ── Conferir e gravar ──────────────────────────────────────────────── */

const _zvCorpo = () => ({ ids: [...zvState.mk], zonas: _zvZonas(), fundamento: zvState.volta ? null : _zv('zv-fund').value.trim(), so_sem_zona: _zv('zv-sem').checked })

async function zvConferir() {
  if (_zvFalta() || zvState.ocupado) return
  const vez = zvState.vez, recebem = _zvRecebem()
  _zvOcupar('Conferindo…')
  try {
    const d = await _zvPedir('/api/zoneamento/lotes/previa', _zvCorpo())
    if (vez !== zvState.vez) return
    zvState.ocupado = ''
    // O que está na tela foi lido ao abrir: se alguém mexeu desde então, lê de novo.
    if (d.recebem !== recebem.length || d.recebem + d.ficam !== zvState.mk.size) { await _zvReler(); return }
    zvState.esperados = d.recebem
    zvState.etapa = 'conferir'
    zvState.fica = true
    _zvPintarConferencia(recebem, d)
    _zvRepintar(recebem)
    _zvPintar()
    _zv('zv-conf').scrollTop = 0
  } catch (e) {
    if (vez === zvState.vez) { zvState.ocupado = ''; toast(e.message, 'err'); _zvPintarPe() }
  }
}

/** Baixa de novo os bairros abertos, mantendo a marcação. */
async function _zvReler() {
  const nomes = [...zvState.abertos.keys()]
  zvState.camada.clearLayers()
  zvState.abertos.clear(); zvState.porId.clear()
  zvState.etapa = 'marcar'
  const marcados = zvState.mk
  zvState.mk = new Set(); zvState.antes = []
  if (!await _zvBaixar(nomes)) { _zvTrocarBairro(''); return }
  zvState.mk = new Set([...marcados].filter(id => zvState.porId.has(id)))
  _zvRepintar([...zvState.mk].map(id => zvState.porId.get(id)))
  _zvPintar()
  toast('Os lotes mudaram desde que você marcou. Confira de novo.', 'aviso')
}

function _zvPintarConferencia(recebem, d) {
  const ids = new Set(recebem.map(l => l.id)), grupos = {}
  for (const id of zvState.mk) { const l = zvState.porId.get(id); ((grupos[l.bairro] ??= {})[l.quadra] ??= []).push(l) }
  const bairros = Object.keys(grupos).sort(_zvOrdem)
  _zv('zv-conf').innerHTML = `<p class="zv-frase">${_zvFrase(d.recebem)}.</p>
    ${zvState.volta ? '' : `<p>${esc(_zv('zv-fund').value.trim())}</p>`}
    ${d.ja_tinham && !zvState.volta ? `<div class="cad-nota cad-aviso"><b>${_zvLotes(d.ja_tinham)}</b> já ${d.ja_tinham === 1 ? 'tem' : 'têm'} zona, que será trocada.</div>` : ''}
    ${d.desconhecidas.length ? `<div class="cad-nota cad-aviso">${esc(d.desconhecidas.join(', '))}: não aparece em nenhuma lei lançada. Confira a sigla.</div>` : ''}
    ${d.ficam ? `<p>${_zvLotes(d.ficam)} ${d.ficam === 1 ? 'fica como está (tracejado' : 'ficam como estão (tracejados'} no mapa).</p>` : ''}
    ${bairros.map(b => `<table class="zv-tab"><caption>${esc(b)}</caption>
      <thead><tr><th scope="col">Quadra</th><th scope="col">Hoje</th><th scope="col">Recebem</th><th scope="col">Ficam</th></tr></thead>
      <tbody>${Object.keys(grupos[b]).sort(_zvOrdem).map(q => {
        const ls = grupos[b][q], n = ls.filter(l => ids.has(l.id)).length
        return `<tr><td>${esc(q || '—')}</td><td>${esc([...new Set(ls.map(l => l.zonas.join(' + ') || 'sem zona'))].sort(_zvOrdem).join(', '))}</td><td>${fmtBR(n, 0)}</td><td>${fmtBR(ls.length - n, 0)}</td></tr>`
      }).join('')}</tbody></table>`).join('')}`
}

function zvVoltarAMarcar() {
  zvState.etapa = 'marcar'
  zvState.esperados = null
  _zvRepintar([...zvState.mk].map(id => zvState.porId.get(id)))
  _zvPintar()
}

/** Grava e continua aberta, para as próximas quadras: a lei costuma ser a mesma. */
async function zvGravar() {
  if (zvState.esperados === null || zvState.ocupado) return
  const vez = zvState.vez, recebem = _zvRecebem(), zonas = _zvZonas(), volta = zvState.volta
  _zvOcupar('Gravando…')
  try {
    const d = await _zvPedir('/api/zoneamento/lotes', { ..._zvCorpo(), esperados: zvState.esperados })
    toast(d.message)
    recarregarZoneamentoDoMapa()
    const aberto = state.selecionado?.properties?.id
    if (aberto) carregarZoneamento(aberto)
    if (vez !== zvState.vez) return
    for (const l of recebem) {
      if (volta) { l.zonas = l.lei || []; delete l.lei } else { l.lei ??= l.zonas; l.zonas = zonas }
    }
    const mexidos = [...zvState.mk].map(id => zvState.porId.get(id))
    zvState.mk.clear(); zvState.antes = []
    Object.assign(zvState, { etapa: 'marcar', esperados: null, ocupado: '', volta: false })
    _zv('zv-zonas').value = ''
    _zvRepintar(mexidos)
    _zvPintar()
  } catch (e) {
    if (vez !== zvState.vez) return
    zvState.ocupado = ''
    toast(e.message, 'err')
    zvVoltarAMarcar()
  }
}

// Esc volta um passo: da conferência à marcação, da marcação a nada marcado, e
// daí fecha. Na captura, antes do Esc geral do mapa (mapa.js).
document.addEventListener('keydown', ev => {
  if (ev.key !== 'Escape' || !zvState.aberto || zvState.ocupado || document.querySelector('.modal-bg.open')) return
  if (ev.target instanceof Element && ev.target.matches('input[type=text], input:not([type]), select')) return
  ev.preventDefault(); ev.stopImmediatePropagation()
  if (zvState.etapa === 'conferir') zvVoltarAMarcar()
  else if (zvState.mk.size) zvLimpar()
  else fecharZoneamentoEmLotes()
}, true)
