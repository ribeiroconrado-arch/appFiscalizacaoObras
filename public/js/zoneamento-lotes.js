/**
 * ZONEAMENTO EM VÁRIOS LOTES (24/12/2026) — a mesma zona de uma vez só.
 *
 * Dois caminhos para a mesma janela: a mesa de alteração cadastral, com os
 * lotes marcados no mapa, e o "Aplicar a vários" da ficha, que serve no
 * celular. Partindo deles, vale para os lotes, para as quadras deles ou para o
 * bairro inteiro; de início, só para quem está sem zona, que é o caso comum e
 * não passa por cima do que a lei já diz.
 *
 * Nada é gravado sem a conferência: ela conta quem recebe, e a gravação só
 * passa se o total continuar o mesmo.
 * Servidor: ZoneamentoController::previaVarios e salvarVarios.
 */

const zvState = { /** @type {number[]} */ ids: [], /** @type {?number} */ esperados: null, pedido: 0 }

/** Da mesa: os lotes marcados. */
function zoneamentoDosMarcados() {
  const ids = [...selState.ids].map(Number)
  if (!ids.length) { toast('Marque os lotes no mapa, ou abra a ficha de um lote e use “Aplicar a vários”.', 'aviso'); return }
  abrirZoneamentoEmVarios(ids)
}

/** @param {number[]} ids @param {'lotes'|'quadras'|'bairros'} [alcance] */
function abrirZoneamentoEmVarios(ids, alcance = 'lotes') {
  Object.assign(zvState, { ids, esperados: null })
  const um = ids.length === 1
  document.getElementById('zv-quantos').textContent = um ? 'este lote' : `os ${ids.length} lotes marcados`
  document.querySelectorAll('[name="zv-alcance"]').forEach(r => { r.checked = r.value === alcance })
  document.getElementById('zv-rot-lotes').textContent = um ? 'Só este lote' : `Só os ${ids.length} marcados`
  document.getElementById('zv-rot-quadras').textContent = um ? 'A quadra inteira' : 'As quadras inteiras'
  document.getElementById('zv-rot-bairros').textContent = um ? 'O bairro inteiro' : 'Os bairros inteiros'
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
  const b = document.getElementById('zv-gravar')
  b.textContent = 'Conferir'; b.disabled = false
}

const _zvCorpo = () => ({
  ids: zvState.ids, zonas: _zvZonas(),
  fundamento: document.getElementById('zv-fund').value.trim() || null,
  alcance: document.querySelector('[name="zv-alcance"]:checked').value,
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
  const vez = zvState.pedido, gravar = zvState.esperados !== null, corpo = _zvCorpo()
  b.disabled = true
  try {
    if (gravar) {
      const d = await _zvPedir('/api/zoneamento/lotes', { ...corpo, esperados: zvState.esperados })
      toast(d.message)
      fModalBtn('m-zonas')
      if (selState.ids.size) limparSelecaoCadastral()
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
