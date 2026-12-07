// ══════════════════════════════════════════════
// PONTE DO MAPA PARA A VISTORIA (vistoria guiada) — 26/11/2026
//
// A vistoria por modelo substituiu a vistoria de obra. Todo caminho do mapa
// que abria a antiga — o "Novo › Vistoria" da Documentos, o balão do lote, o
// protocolo deferido, a sinalização, o painel — passa por aqui e abre a
// página /vistorias-guiadas já com o vínculo escolhido. A volta também passa
// por aqui: "Notificação ou auto" na vistoria concluída abre o mapa com
// ?vg_doc=<id>, e a peça nasce presa a ela.
//
// Carregado DEPOIS de vistoria.js: `novaVistoria` é redefinida aqui, e os
// lugares que a chamavam continuam chamando, sem saber da troca.
// ══════════════════════════════════════════════

/**
 * Abre a vistoria nova, já ligada.
 * @param {{imovel?:number, protocolo?:number, denuncia?:number, pessoa?:number, sinalizacao?:number, local?:string}} p
 */
function irParaVistoriaGuiada(p = {}) {
  const q = new URLSearchParams({ nova: '1' })
  for (const k of ['imovel', 'protocolo', 'denuncia', 'pessoa', 'sinalizacao', 'local']) {
    if (p[k]) q.set(k, String(p[k]))
  }
  janelaVistoria(q)
}

/** Abre uma vistoria (guiada) já existente. @param {number} id */
function abrirVistoriaGuiada(id) {
  janelaVistoria(new URLSearchParams({ v: String(Number(id)) }))
}

// ── A JANELA ──
// A vistoria abre POR CIMA do mapa, só o formulário (decisão dele, 27/11/2026):
// a lista das vistorias é a da Documentos. Por dentro é a página
// /vistorias-guiadas em modo embutido (?embed=1), num iframe — a tela da
// vistoria tem estilo próprio e não pode herdar nem quebrar o do mapa. No
// celular a janela ocupa a tela inteira.
//
// A página avisa o mapa por postMessage:
//   fechar   o fiscal fechou ou cancelou;
//   mudou    criou ou concluiu — a lista da Documentos e o histórico refazem;
//   doc      pediu a notificação ou o auto a partir da vistoria.
let _vgJanela = null
let _vgMudou = false

function janelaVistoria(q) {
  fecharJanelaVistoria(true)
  mapaState?.obj?.closePopup?.()
  q.set('embed', '1')
  const fundo = document.createElement('div')
  fundo.className = 'vgj-fundo'
  fundo.innerHTML = `<div class="vgj" role="dialog" aria-modal="true" aria-label="Vistoria">
      <iframe src="/vistorias-guiadas?${q.toString()}" title="Vistoria" allow="geolocation; camera; microphone"></iframe>
    </div>`
  document.body.appendChild(fundo)
  document.body.classList.add('vgj-aberta')
  _vgJanela = fundo
  _vgMudou = false
}

/** @param {boolean} [semAtualizar] ao trocar uma janela por outra */
function fecharJanelaVistoria(semAtualizar) {
  _vgMarca?.encerrar(false)
  if (!_vgJanela) return
  _vgJanela.remove()
  _vgJanela = null
  document.body.classList.remove('vgj-aberta')
  if (_vgMudou && !semAtualizar) atualizarDepoisDaVistoria()
  _vgMudou = false
}

/** O que mostra vistoria no mapa refaz: a lista da Documentos e o histórico aberto. */
function atualizarDepoisDaVistoria() {
  // Só se a Documentos está à vista (senão a lista carrega quando abrir).
  if (typeof carregarDocumentos === 'function' && document.getElementById('lista-documentos')?.offsetParent) carregarDocumentos()
  const lote = state.selecionado?.properties?.id
  if (lote && typeof carregarHistorico === 'function' && document.getElementById('m-ficha')?.classList.contains('open')) carregarHistorico(lote)
  if (typeof recarregarSinalizacoes === 'function') recarregarSinalizacoes()
}

// ── Marcar o ponto da vistoria NO MAPA DO SISTEMA (06/12/2026) ──
// A janela se recolhe (sem fechar: a vistoria continua carregada nela), o mapa
// vai ao imóvel ligado — ou ao ponto já marcado —, e uma barra no pé pede o
// toque. Enquanto marca, os lotes não abrem balão: o toque é só o ponto.
let _vgMarca = null
function marcarPontoDaVistoria(d) {
  if (!_vgJanela || !mapaState?.obj) return
  _vgJanela.hidden = true
  document.body.classList.remove('vgj-aberta')
  const m = mapaState.obj
  if (d.ponto) { if (typeof irPara === 'function') irPara('mapa'); setTimeout(() => { m.invalidateSize(); m.setView([d.ponto.lat, d.ponto.lng], ZOOM_DO_LOTE) }, 150) }
  else if (d.lote) irAoLoteNoMapa(d.lote)
  else if (typeof irPara === 'function') irPara('mapa')
  setTimeout(() => m.invalidateSize(), 200)

  const st = { marcador: d.ponto ? L.marker([d.ponto.lat, d.ponto.lng]).addTo(m) : null, precisao: null }
  const barra = document.createElement('div')
  barra.className = 'vgj-marcar'
  barra.innerHTML = `<div class="vgj-marcar-txt"><b>Ponto da vistoria</b><span id="vgj-marcar-dica">${st.marcador ? 'Toque no mapa para mudar o ponto, ou confirme.' : 'Toque no mapa onde está o imóvel.'}</span></div>
    <div class="vgj-marcar-bts">
      <button type="button" class="btn" id="vgj-gps">Usar meu GPS</button>
      <button type="button" class="btn" id="vgj-cancelar">Cancelar</button>
      <button type="button" class="btn primary" id="vgj-ok" ${st.marcador ? '' : 'disabled'}>Confirmar ponto</button>
    </div>`
  document.body.appendChild(barra)
  document.body.classList.add('vgj-marcando')

  const por = (lat, lng) => {
    if (st.marcador) st.marcador.setLatLng([lat, lng]); else st.marcador = L.marker([lat, lng]).addTo(m)
    barra.querySelector('#vgj-ok').disabled = false
    barra.querySelector('#vgj-marcar-dica').textContent = 'Toque de novo para ajustar, ou confirme.'
  }
  const aoTocar = ev => { st.tipo = 'mapa'; st.prec = null; st.precisao?.remove(); st.precisao = null; por(ev.latlng.lat, ev.latlng.lng) }
  m.on('click', aoTocar)
  // Os lotes são desenhados em canvas: o toque neles abre o balão do lote, e
  // nenhum CSS impede. Enquanto marca, todo balão que abrir fecha na hora.
  const semBalao = () => setTimeout(() => m.closePopup(), 0)
  m.closePopup()
  m.on('popupopen', semBalao)

  barra.querySelector('#vgj-gps').onclick = () => {
    if (!navigator.geolocation) { toast('Este aparelho não informa a posição.', 'err'); return }
    const b = barra.querySelector('#vgj-gps'); b.disabled = true; b.textContent = 'Procurando satélites…'
    navigator.geolocation.getCurrentPosition(p => {
      b.disabled = false; b.textContent = 'Usar meu GPS'
      st.tipo = 'gps'; st.prec = p.coords.accuracy
      por(p.coords.latitude, p.coords.longitude)
      st.precisao?.remove()
      st.precisao = L.circle([p.coords.latitude, p.coords.longitude], { radius: Math.max(p.coords.accuracy, 5), color: '#1D4ED8', weight: 1, fillOpacity: .12, interactive: false }).addTo(m)
      m.setView([p.coords.latitude, p.coords.longitude], Math.max(m.getZoom(), ZOOM_DO_LOTE))
    }, e => {
      b.disabled = false; b.textContent = 'Usar meu GPS'
      toast(e.code === 1 ? 'A permissão de localização foi negada.' : 'Não foi possível obter a posição. Tente em área aberta.', 'err')
    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 })
  }
  const encerrar = enviar => {
    m.off('click', aoTocar); m.off('popupopen', semBalao)
    if (enviar && st.marcador) {
      const p = st.marcador.getLatLng()
      _vgJanela?.querySelector('iframe')?.contentWindow.postMessage({ vg: 'ponto', tipo: st.tipo || 'mapa', lat: p.lat, lng: p.lng, prec: st.prec || null }, location.origin)
    }
    st.marcador?.remove(); st.precisao?.remove(); barra.remove()
    document.body.classList.remove('vgj-marcando')
    if (_vgJanela) { _vgJanela.hidden = false; document.body.classList.add('vgj-aberta') }
    _vgMarca = null
  }
  barra.querySelector('#vgj-cancelar').onclick = () => encerrar(false)
  barra.querySelector('#vgj-ok').onclick = () => encerrar(true)
  _vgMarca = { encerrar }
}

window.addEventListener('message', ev => {
  if (ev.origin !== location.origin || !ev.data || typeof ev.data.vg !== 'string') return
  if (ev.data.vg === 'mudou') { _vgMudou = true; return }
  if (ev.data.vg === 'marcar') { marcarPontoDaVistoria(ev.data); return }
  if (ev.data.vg === 'fechar') { fecharJanelaVistoria(); return }
  if (ev.data.vg === 'doc' && ev.data.id) {
    _vgMudou = true
    fecharJanelaVistoria()
    documentoDaVistoriaGuiada(Number(ev.data.id))
  }
})

// A ANTIGA SAI: quem chamava novaVistoria() abre a guiada, com o imóvel
// selecionado e, vindo do protocolo, o protocolo (vState.protocoloId é o que
// vistoriaDoProtocolo deixa antes de chamar).
// eslint-disable-next-line no-global-assign
novaVistoria = function () {
  const imovel = state.selecionado?.properties?.id || null
  const protocolo = (typeof vState !== 'undefined' && vState.protocoloId) || null
  if (typeof vState !== 'undefined') vState.protocoloId = null
  irParaVistoriaGuiada({ imovel, protocolo })
}

// ── A volta: a peça a partir da vistoria concluída ──

/**
 * O menu das peças que podem nascer da vistoria (as mesmas do "Novo" da
 * Documentos, menos a própria vistoria), na janela "m-vist-ato" que a vistoria
 * antiga já usava.
 * @param {number} id a vistoria guiada
 */
async function documentoDaVistoriaGuiada(id) {
  let s, lote = null
  try {
    const r = await fetch(`/api/vistorias-guiadas/${id}/sugestao`, { headers: { Accept: 'application/json' } })
    if (!r.ok) throw new Error('HTTP ' + r.status)
    s = await r.json()
    if (s.vistoria.lote_id) {
      const ri = await fetch('/api/imoveis/' + s.vistoria.lote_id, { headers: { Accept: 'application/json' } })
      if (ri.ok) { const d = await ri.json(); lote = { id: d.id, bairro: d.bairro, quadra: d.quadra, numero_lote: d.lote } }
    }
  } catch (e) {
    console.error(e)
    toast('Não foi possível abrir a vistoria para gerar a peça.', 'err')
    return
  }

  const o = await carregarOpcoes()
  const opcoes = o.tipos.filter(t => t.valor !== 'vistoria').map(t => ({
    valor: t.valor, rotulo: t.rotulo,
    obs: OBS_TIPO_DOC[t.valor] || '',
    icone: ICO_TIPO_DOC[t.valor] || ICO_TIPO_DOC.padrao,
    separar: t.valor === 'auto_embargo',
    acao: () => {
      fModalBtn('m-vist-ato')
      return abrirFormDoc({ lote, tipoInicial: t.valor, vistoriaGuiada: id })
    },
  }))
  if (typeof vState !== 'undefined') vState.opcoesAto = opcoes

  const alvo = document.getElementById('vato-lista')
  if (!alvo) return
  document.getElementById('vato-titulo').textContent = s.vistoria.numero + ' — gerar peça'
  alvo.innerHTML = opcoes.map((op, i) => `
    <button type="button" class="vato-op${op.separar ? ' vato-sep' : ''}" onclick="escolherAto(${i})">
      <span class="vato-ico">${op.icone}</span>
      <span class="vato-txt"><span class="vato-nome">${esc(op.rotulo)}</span>
        ${op.obs ? `<span class="vato-obs">${esc(op.obs)}</span>` : ''}</span>
    </button>`).join('')
  openModal('m-vist-ato')
}

// ?vg_doc=<id>: chegou da vistoria concluída pedindo a peça.
window.addEventListener('load', () => {
  const p = new URLSearchParams(location.search)
  const id = Number(p.get('vg_doc'))
  if (!id) return
  history.replaceState(null, '', location.pathname)
  // Depois do resto do mapa montar (opções da Documentos, modais).
  setTimeout(() => documentoDaVistoriaGuiada(id), 400)
})
