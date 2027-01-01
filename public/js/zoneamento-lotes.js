/**
 * ZONEAMENTO EM VÁRIOS LOTES (24/12/2026) — a mesma zona de uma vez só.
 *
 * Dois caminhos para a mesma janela: a mesa de alteração cadastral, com os
 * lotes marcados no mapa (eles, as quadras deles ou o bairro); e as ferramentas
 * de importação, onde se escolhe o bairro e, se for o caso, as quadras. De
 * início, só para quem está sem zona, que é o caso comum e não passa por cima
 * do que a lei já diz.
 *
 * Nada é gravado sem a conferência: ela conta quem recebe, e a gravação só
 * passa se o total continuar o mesmo.
 * Servidor: ZoneamentoController::previaVarios e salvarVarios.
 */

const zvState = { /** @type {number[]} */ ids: [], /** @type {?Object[]} os bairros, no modo de escolher o bairro; nulo nos lotes marcados */ bairros: null,
  /** @type {?number} */ esperados: null, pedido: 0 }

/** Da mesa: os lotes marcados. */
function zoneamentoDosMarcados() {
  const ids = [...selState.ids].map(Number)
  if (!ids.length) { toast('Marque os lotes no mapa.', 'aviso'); return }
  abrirZoneamentoEmVarios(ids)
}

/** @param {number[]} ids @param {'lotes'|'quadras'|'bairros'} [alcance] */
function abrirZoneamentoEmVarios(ids, alcance = 'lotes') {
  Object.assign(zvState, { ids, bairros: null, esperados: null })
  _zvModo(false)
  const um = ids.length === 1
  document.getElementById('zv-quantos').textContent = um ? 'este lote' : `os ${ids.length} lotes marcados`
  document.querySelectorAll('[name="zv-alcance"]').forEach(r => { r.checked = r.value === alcance })
  document.getElementById('zv-rot-lotes').textContent = um ? 'Só este lote' : `Só os ${ids.length} marcados`
  document.getElementById('zv-rot-quadras').textContent = um ? 'A quadra inteira' : 'As quadras inteiras'
  document.getElementById('zv-rot-bairros').textContent = um ? 'O bairro inteiro' : 'Os bairros inteiros'
  _zvAbrir()
}

/** Das ferramentas de importação: o bairro inteiro ou algumas quadras dele. */
async function abrirZoneamentoDoBairro() {
  Object.assign(zvState, { ids: [], bairros: [], esperados: null })
  _zvModo(true)
  document.querySelectorAll('[name="zv-alcance"]').forEach(r => { r.checked = r.value === 'bairros' })
  document.getElementById('zv-rot-quadras').textContent = 'Só algumas quadras'
  document.getElementById('zv-rot-bairros').textContent = 'O bairro inteiro'
  const sel = document.getElementById('zv-bairro')
  sel.innerHTML = '<option value="">Carregando…</option>'
  _zvAbrir()
  try {
    const r = await fetch('/api/zoneamento/bairros', { headers: { Accept: 'application/json' } })
    const d = await r.json().catch(() => ({}))
    if (!r.ok) throw new Error(d.message || 'Não foi possível carregar os bairros.')
    if (!zvState.bairros) return     // a janela já abriu de novo, pelos lotes marcados
    zvState.bairros = d.bairros
    // Com uma importação no mapa, é dela que se está cuidando.
    const atual = typeof impState !== 'undefined' && impState.noMapa ? impState.atual?.bairro : null
    sel.innerHTML = '<option value="">Escolha o bairro</option>' + d.bairros.map(b =>
      `<option value="${esc(b.bairro)}"${b.bairro === atual ? ' selected' : ''}>${esc(b.bairro)} (${fmtBR(b.lotes, 0)} lote${b.lotes === 1 ? '' : 's'}${b.em_revisao ? ', em revisão' : ''})</option>`).join('')
    comboDeSelect(sel)
    zvEscolheuBairro()
  } catch (e) {
    sel.innerHTML = '<option value="">—</option>'
    document.getElementById('zv-previa').innerHTML = `<div class="cad-nota cad-erro" role="alert">${esc(e.message)}</div>`
  }
}

/** Mostra o que cada caminho usa. @param {boolean} porBairro */
function _zvModo(porBairro) {
  document.getElementById('zv-origem').hidden = porBairro
  document.getElementById('zv-op-lotes').hidden = porBairro
  document.getElementById('zv-campo-bairro').hidden = !porBairro
}

/** Trocou o bairro: as quadras são outras. */
function zvEscolheuBairro() {
  const b = zvState.bairros?.find(x => x.bairro === document.getElementById('zv-bairro').value)
  document.getElementById('zv-quadras').innerHTML = b
    ? b.quadras.map(q => `<label title="${q.lotes} lote${q.lotes === 1 ? '' : 's'}"><input type="checkbox" value="${esc(q.quadra)}" onchange="zvMudou()"> ${esc(q.quadra)}</label>`).join('')
    : '<small>Escolha o bairro para ver as quadras.</small>'
  zvMudou()
}

const _zvAlcance = () => document.querySelector('[name="zv-alcance"]:checked').value
const _zvQuadras = () => [...document.querySelectorAll('#zv-quadras input:checked')].map(c => c.value)

function _zvAbrir() {
  document.getElementById('zv-zonas').value = ''
  document.getElementById('zv-fund').value = ''
  document.getElementById('zv-sem').checked = true
  document.getElementById('zv-siglas').innerHTML = [...Object.keys(COR_DA_ZONA), 'ZEIS', 'ZEIS2'].map(z =>
    `<button type="button" data-zona="${esc(z)}" aria-pressed="false" onclick="zvAlternarZona(this.dataset.zona)"><i style="background:${corDaZona(z)}"></i>${esc(z)}</button>`).join('')
  zvMudou()
  openModal('m-zonas')
}

const _zvZonas = () => document.getElementById('zv-zonas').value.split(',').map(z => z.trim().toUpperCase()).filter(Boolean)

function zvAlternarZona(z) {
  const zonas = _zvZonas()
  document.getElementById('zv-zonas').value = (zonas.includes(z) ? zonas.filter(x => x !== z) : [...zonas, z]).join(', ')
  zvMudou()
}

/** Mexeu em qualquer campo: a conferência de antes não vale mais. */
function zvMudou() {
  zvState.pedido++
  zvState.esperados = null
  const zonas = _zvZonas()
  document.querySelectorAll('#zv-siglas button').forEach(b => b.setAttribute('aria-pressed', String(zonas.includes(b.dataset.zona))))
  // Em branco é devolver à lei: só alcança quem tem zona informada à mão.
  document.getElementById('zv-sem').disabled = !zonas.length
  document.getElementById('zv-previa').innerHTML = zonas.length ? ''
    : '<div class="cad-nota">Sem zona escolhida, os lotes que têm zona informada à mão voltam a seguir a lei.</div>'
  document.getElementById('zv-quadras').hidden = !zvState.bairros || _zvAlcance() !== 'quadras'
  const b = document.getElementById('zv-gravar')
  b.textContent = 'Conferir'; b.disabled = false
}

const _zvCorpo = () => ({
  ...(zvState.bairros ? { bairro: document.getElementById('zv-bairro').value, quadras: _zvAlcance() === 'quadras' ? _zvQuadras() : [] } : { ids: zvState.ids }),
  zonas: _zvZonas(),
  fundamento: document.getElementById('zv-fund').value.trim() || null,
  alcance: _zvAlcance(),
  so_sem_zona: document.getElementById('zv-sem').checked,
})

async function _zvPedir(url, corpo) {
  const r = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
    body: JSON.stringify(corpo),
  })
  const d = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(d.message || 'Não foi possível concluir.')
  return d
}

/** O botão confere primeiro; com a conferência na tela, grava. */
async function zvAvancar() {
  const b = document.getElementById('zv-gravar'), alvo = document.getElementById('zv-previa')
  if (zvState.bairros) {
    const falta = !document.getElementById('zv-bairro').value ? 'Escolha o bairro.'
      : _zvAlcance() === 'quadras' && !_zvQuadras().length ? 'Marque ao menos uma quadra.' : ''
    if (falta) { alvo.innerHTML = `<div class="cad-nota cad-erro" role="alert">${falta}</div>`; return }
  }
  const vez = zvState.pedido, gravar = zvState.esperados !== null, corpo = _zvCorpo()
  b.disabled = true
  try {
    if (gravar) {
      const d = await _zvPedir('/api/zoneamento/lotes', { ...corpo, esperados: zvState.esperados })
      toast(d.message)
      fModalBtn('m-zonas')
      if (!zvState.bairros && selState.ids.size) limparSelecaoCadastral()
      recarregarZoneamentoDoMapa()
      const aberto = state.selecionado?.properties?.id
      if (aberto) carregarZoneamento(aberto)
      return
    }
    alvo.innerHTML = '<div class="cad-nota">Conferindo…</div>'
    const d = await _zvPedir('/api/zoneamento/lotes/previa', corpo)
    if (vez !== zvState.pedido) return     // mudou um campo no meio
    alvo.innerHTML = _zvResumo(d, corpo)
    if (d.recebem) {
      zvState.esperados = d.recebem
      b.textContent = `Gravar em ${fmtBR(d.recebem, 0)} lote${d.recebem === 1 ? '' : 's'}`
    }
  } catch (e) {
    if (vez !== zvState.pedido) return
    zvState.esperados = null
    b.textContent = 'Conferir'
    alvo.innerHTML = `<div class="cad-nota cad-erro" role="alert">${esc(e.message)}</div>`
  } finally {
    b.disabled = false
  }
}

function _zvResumo(d, corpo) {
  const lotes = n => `${fmtBR(n, 0)} lote${n === 1 ? '' : 's'}`
  if (!d.recebem) {
    return `<div class="cad-nota cad-aviso">${corpo.zonas.length
      ? 'Nenhum lote recebe: todos já têm zona. Para trocar, desmarque “Só os que estão sem zona”.'
      : 'Nenhum destes lotes tem zona informada à mão.'}</div>`
  }
  return `<div class="cad-nota"><b>${lotes(d.recebem)}</b> ${corpo.zonas.length ? `${d.recebem === 1 ? 'recebe' : 'recebem'} <b>${esc(corpo.zonas.join(' + '))}</b>`
      : `${d.recebem === 1 ? 'volta' : 'voltam'} a seguir a lei`}${d.ficam ? `; ${lotes(d.ficam)} ${d.ficam === 1 ? 'fica' : 'ficam'} como ${d.ficam === 1 ? 'está' : 'estão'}` : ''}.</div>
    ${d.bairros.map(b => `<div class="cad-nota">${esc(b.bairro || 'Sem bairro')}: ${lotes(b.lotes)}, quadra${b.quadras.length === 1 ? '' : 's'}
      ${b.quadras.slice(0, 20).map(esc).join(', ')}${b.quadras.length > 20 ? ` e mais ${b.quadras.length - 20}` : ''}.</div>`).join('')}
    ${corpo.zonas.length && d.ja_tinham ? `<div class="cad-nota cad-aviso"><b>${lotes(d.ja_tinham)}</b> já ${d.ja_tinham === 1 ? 'tinha' : 'tinham'} zona, que será trocada.</div>` : ''}
    ${d.desconhecidas.length ? `<div class="cad-nota cad-aviso">${esc(d.desconhecidas.join(', '))}: não aparece em nenhuma lei lançada. Confira a sigla.</div>` : ''}`
}
