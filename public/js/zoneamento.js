// O zoneamento na ficha do imóvel: a sigla no cabeçalho, e o resto (lei,
// ressalvas e edição) na janela que ela abre.
//
// Lote com mais de uma zona mostra todas, com a origem de cada uma: a que vale
// depende das aberturas do projeto, e quem define é quem analisa.

let _zon = null

async function carregarZoneamento(loteId) {
  const el = document.getElementById('fi-zoneamento')
  if (!el) { return }
  _zon = null
  _siglaNoCabecalho(null)
  el.innerHTML = '<small>Carregando…</small>'
  try {
    const r = await fetch(`/api/imoveis/${loteId}/zoneamento`, { headers: { Accept: 'application/json' } })
    if (!r.ok) { throw new Error('HTTP ' + r.status) }
    const d = await r.json()
    if (state.selecionado?.properties?.id !== loteId) { return }   // outra ficha abriu antes
    _zon = { ...d, loteId }
    pintarZoneamento()
  } catch (e) {
    if (state.selecionado?.properties?.id === loteId) {
      _siglaNoCabecalho('Zona ?', 'Não foi possível carregar o zoneamento')
      el.innerHTML = '<small>Não foi possível carregar o zoneamento. Feche e abra a ficha de novo.</small>'
    }
  }
}

/** @param {?string} texto nulo esconde (outra ficha carregando) */
function _siglaNoCabecalho(texto, dica = '') {
  const b = document.getElementById('fi-zona')
  if (!b) { return }
  b.hidden = !texto
  b.textContent = texto || ''
  b.title = dica
  b.setAttribute('aria-label', `Zoneamento: ${texto || ''}. ${dica}`)
}

/** O toque na sigla. */
function abrirZoneamentoDoLote() {
  if (_zon) { pintarZoneamento() }   // uma edição largada no meio não reaparece
  openModal('m-zona')
}

const _dataBR = iso => iso ? iso.split('-').reverse().join('/') : null

/** Lei 1.962/2021, art. 3º: parágrafos 2º e 3º do art. 35 da Lei 498/1998, em vigor desde 23/06/2021. */
function _regraDaUnificacao(data) {
  if (data && data < '2021-06-23') {
    return 'Mais de uma zona. A unificação é anterior à Lei 1.962/2021, que trata desse caso; confira a regra da época.'
  }
  return 'Mais de uma zona. Pela Lei 1.962/2021, vale a de menor restrição, sem acesso pela de maior restrição. '
    + 'Se o projeto abrir acesso pelo lote mais restrito, a zona dele passa a valer para o lote todo.'
}

function pintarZoneamento() {
  const el = document.getElementById('fi-zoneamento')
  const d = _zon
  const siglas = [...new Set(d.zonas.map(z => z.zona))]
  _siglaNoCabecalho(siglas.join(' + ') || 'Sem zona', siglas.length === 1 ? (d.zonas[0].nome || '') : siglas.length ? 'Mais de uma zona' : 'Sem zoneamento lançado')
  const linhas = d.zonas.map(z => {
    const de = [
      z.lotes?.length ? (z.lotes.length > 1 ? 'dos lotes ' : 'do lote ') + z.lotes.join(', ') : null,
      z.condicao,
    ].filter(Boolean).join(' · ')
    return `<div class="zon-linha"><b class="zon-sigla">${esc(z.zona)}</b>
      <span>${esc(z.nome || '')}${de ? `<small>${esc(de)}</small>` : ''}<small>${esc(z.fonte)}</small></span></div>`
  }).join('')
  const avisos = []
  if (d.divergente) {
    avisos.push(d.unificacao
      ? _regraDaUnificacao(d.unificacao.data)
      : 'Mais de uma zona. A que vale depende das aberturas do projeto e da lei em vigor na data; confira na análise.')
  }
  if (d.unificacao) {
    avisos.push(d.unificacao.data
      ? `Unificado em ${_dataBR(d.unificacao.data)}.`
      : `Data da unificação não informada (lançada no sistema em ${_dataBR(d.unificacao.lancada) || '—'}).`)
    if (d.unificacao.sem_zona.length) {
      avisos.push(`Sem zona na lei: lote ${d.unificacao.sem_zona.join(', ')}.`)
    }
  }
  if (d.manual) { avisos.push('Informado pelo curador.' + (d.da_lei.length ? ` Pela lei: ${d.da_lei.join(', ')}.` : '')) }
  avisos.push(...d.ressalvas)

  el.innerHTML = `
    ${linhas || '<small>Sem zoneamento lançado para este lote.</small>'}
    ${avisos.map(a => `<small class="zon-aviso">${esc(a)}</small>`).join('')}
    ${d.pode_editar ? '<div class="zon-botoes"><button type="button" class="btn sm" onclick="editarZoneamento()">Editar</button></div>' : ''}`
}

function editarZoneamento() {
  const d = _zon
  const siglas = [...new Set(d.zonas.map(z => z.zona))].join(', ')
  document.getElementById('fi-zoneamento').innerHTML = `
    <label class="zon-campo">Zonas, separadas por vírgula
      <input id="zon-zonas" maxlength="120" value="${esc(d.manual ? siglas : '')}" placeholder="${esc(siglas || 'ZR1, ZC2')}"></label>
    <label class="zon-campo">Lei ou motivo
      <input id="zon-fund" maxlength="200" value="${esc(d.manual ? d.zonas[0].fonte : '')}"></label>
    ${d.unificacao ? `<label class="zon-campo">Data da unificação
      <input id="zon-data" type="date" value="${esc(d.unificacao.data || '')}"></label>` : ''}
    <small>Em branco, vale o que diz a lei.</small>
    <small class="zon-erro" id="zon-erro" role="alert"></small>
    <div class="zon-botoes">
      <button type="button" class="btn sm" onclick="pintarZoneamento()">Cancelar</button>
      <button type="button" class="btn primary sm" id="zon-salvar" onclick="salvarZoneamento()">Salvar</button>
    </div>`
}

async function salvarZoneamento() {
  const { loteId } = _zon
  const botao = document.getElementById('zon-salvar')
  const corpo = {
    zonas: document.getElementById('zon-zonas').value.split(',').map(z => z.trim()).filter(Boolean),
    fundamento: document.getElementById('zon-fund').value.trim() || null,
  }
  const data = document.getElementById('zon-data')
  if (data) { corpo.data_unificacao = data.value || null }
  botao.disabled = true
  try {
    const r = await fetch(`/api/imoveis/${loteId}/zoneamento`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
      body: JSON.stringify(corpo),
    })
    const d = await r.json()
    if (!r.ok) { throw new Error(d.message || 'Não foi possível salvar.') }
    recarregarZoneamentoDoMapa()
    if (state.selecionado?.properties?.id !== loteId) { return }
    _zon = { ...d, loteId }
    pintarZoneamento()
  } catch (e) {
    const erro = document.getElementById('zon-erro')
    if (erro) { erro.textContent = e.message }
    botao.disabled = false
  }
}
