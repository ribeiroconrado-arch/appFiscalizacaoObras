/**
 * AUDITORIA — quem fez o quê, e quando. Aba de Parâmetros para o administrador;
 * janela própria (m-auditoria) para quem foi liberado sem ser administrador.
 *
 * Este arquivo só é servido a quem foi liberado (User::podeVerAuditoria).
 * A aba abre com a senha de novo e tranca ao sair dela, ao fechar a janela e
 * depois de 15 minutos sem uso; trancada, nada do que foi lido fica na página.
 * O servidor confere tudo outra vez (AuditoriaController).
 */

const AU_VAZIO = { quem: '', onde: '', acao: '', inscricao: '', de: '', ate_dia: '' }
/** O dia de Mato Grosso, `atras` dias antes de hoje. */
const _auDia = (atras = 0) => new Date(Date.now() - atras * 864e5).toLocaleDateString('sv-SE', { timeZone: 'America/Cuiaba' })

const auState = {
  aberta: false,
  filtros: null, rascunho: null, filtrosAbertos: false, busca: '', juntar: true,
  /** @type {Object[]} */ linhas: [], antes: null, opcoes: null, teto: 0,
  /** @type {Map<number, Object|'carregando'>} detalhes abertos, pelo registro final da ação */
  abertos: new Map(),
  pedido: 0, carregando: false, erro: '', relogio: null,
}

/** 2026-12-31 → 31/12/2026 */
const _auData = d => d.split('-').reverse().join('/')
const _auEl = () => document.getElementById('par-auditoria')
const _auN = v => Number(v || 0).toLocaleString('pt-BR')

/** Abre a aba: sempre pela senha. Chamada por subParametros. */
function abrirAuditoria() {
  if (!auState.aberta) _auPintarTranca()
}

/** Tranca no servidor e apaga o que estava na tela. @param {string} [motivo] */
function trancarAuditoria(motivo) {
  const estava = auState.aberta
  clearTimeout(auState.relogio)
  Object.assign(auState, { aberta: false, linhas: [], antes: null, opcoes: null, busca: '', erro: '', carregando: false })
  auState.abertos.clear()
  auState.pedido++
  if (estava) _auEnviar('/api/auditoria/trancar', {}).catch(() => { /* o prazo do servidor tranca */ })
  _auPintarTranca(motivo)
}

const _auEnviar = (url, corpo) => _auPedir(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corpo) })

async function _auPedir(url, op = {}) {
  const r = await fetch(url, { ...op, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', ...(op.headers || {}) } })
  const d = await r.json().catch(() => ({}))
  if (!r.ok) throw Object.assign(new Error(d.message || 'Não consegui falar com o servidor.'), { status: r.status })
  _auRenovar()
  return d
}

function _auRenovar() {
  clearTimeout(auState.relogio)
  auState.relogio = setTimeout(() => { if (auState.aberta) trancarAuditoria('A Auditoria foi trancada por ficar 15 minutos sem uso.') }, 15 * 60000)
}

function _auPintarTranca(motivo = '') {
  const el = _auEl()
  if (!el) return
  el.innerHTML = `<form class="au-tranca" onsubmit="event.preventDefault(); _auEntrar(this)">
    <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/></svg>
    <b>Auditoria trancada</b>
    <p>${esc(motivo || 'Digite a sua senha para abrir. A abertura fica registrada.')}</p>
    <label class="ec-campo" for="au-senha">Sua senha<input type="password" id="au-senha" autocomplete="current-password" required></label>
    <div class="au-erro" id="au-erro" role="alert"></div>
    <button type="submit" class="btn primary">Abrir</button></form>`
  if (el.classList.contains('at')) document.getElementById('au-senha')?.focus()
}

async function _auEntrar(form) {
  const campo = document.getElementById('au-senha'), bt = form.querySelector('button')
  bt.disabled = true
  try {
    await _auEnviar('/api/auditoria/abrir', { senha: campo.value })
  } catch (e) {
    document.getElementById('au-erro').textContent = e.message
    bt.disabled = false
    campo.value = ''
    campo.focus()
    return
  }
  campo.value = ''
  auState.aberta = true
  auState.filtros = { ...AU_VAZIO, de: _auDia(30), ate_dia: _auDia() }
  auState.rascunho = { ...auState.filtros }
  auState.filtrosAbertos = false
  carregarAuditoria()
}

const _auConsulta = (f = auState.filtros) => {
  const q = {}
  for (const [k, v] of Object.entries(f)) if (v) q[k] = v
  if (auState.busca.trim()) q.busca = auState.busca.trim()
  return q
}

/** @param {boolean} [mais] continua a lista, em vez de recomeçar */
async function carregarAuditoria(mais = false) {
  const pedido = ++auState.pedido
  auState.carregando = true
  auState.erro = ''
  if (!mais) auState.abertos.clear()
  _auPintar()
  try {
    const q = { ..._auConsulta(), juntar: auState.juntar ? 1 : 0, ...(mais && auState.antes ? { antes: auState.antes } : {}) }
    const d = await _auPedir('/api/auditoria?' + new URLSearchParams(q))
    if (pedido !== auState.pedido) return
    auState.linhas = mais ? [...auState.linhas, ...d.linhas] : d.linhas
    auState.antes = d.antes
    if (!mais) { auState.opcoes = d.opcoes; auState.total = d.opcoes.total; auState.teto = d.teto }
  } catch (e) {
    if (pedido !== auState.pedido) return
    if (_auCaiu(e)) return
    auState.erro = e.message
    if (!mais) auState.linhas = []
  }
  auState.carregando = false
  _auPintar()
}

/** O servidor trancou (prazo) ou tirou o acesso: volta para a senha. */
function _auCaiu(e) {
  if (![401, 403, 423].includes(e.status)) return false
  trancarAuditoria(e.message)
  return true
}

function _auHtmlFiltros() {
  const r = auState.rascunho, o = auState.opcoes || { total: 0, quem: [], onde: [], acao: [] }
  const lista = (campo, rot, classe = '') => {
    const ops = o[campo], falta = r[campo] && !ops.some(x => x.v === r[campo])
    return `<label class="ec-campo ${classe}">${rot}<select id="au-${campo}" onchange="_auRascunho('${campo}', this.value)">
      <option value="">Todos (${_auN(ops.reduce((s, x) => s + x.n, 0))})</option>
      ${(falta ? [...ops, { v: r[campo], rotulo: auState.rotulos?.[campo] || r[campo], n: 0 }] : ops).map(x => `<option value="${esc(x.v)}" ${x.v === r[campo] ? 'selected' : ''}>${esc(x.rotulo)} (${_auN(x.n)})</option>`).join('')}</select></label>`
  }
  return `${lista('quem', 'Quem')}${lista('onde', 'Onde')}${lista('acao', 'O que fez')}
    <label class="ec-campo">Inscrição<input type="text" id="au-inscricao" inputmode="numeric" maxlength="19" placeholder="01.044.048.0001.000" value="${esc(r.inscricao)}" onchange="_auRascunho('inscricao', this.value)"></label>
    <label class="ec-campo">De<input type="date" id="au-de" value="${esc(r.de)}" onchange="_auRascunho('de', this.value)"></label>
    <label class="ec-campo">Até<input type="date" id="au-ate_dia" value="${esc(r.ate_dia)}" onchange="_auRascunho('ate_dia', this.value)"></label>
    <div class="btn-row ec-filtros-acoes"><button type="button" class="btn" onclick="_auLimpar()">Limpar</button>
      <button type="button" class="btn primary" onclick="_auAplicar()">Buscar · ${_auN(o.total)}</button></div>`
}

/** Uma escolha nos campos refaz as quantidades; a lista só muda no Buscar. */
async function _auRascunho(campo, valor) {
  auState.rascunho[campo] = valor.trim()
  auState.rotulos = { ...auState.rotulos, [campo]: auState.opcoes?.[campo]?.find?.(x => x.v === valor)?.rotulo }
  const pedido = auState.pedidoOpcoes = (auState.pedidoOpcoes || 0) + 1
  try {
    const o = await _auPedir('/api/auditoria/opcoes?' + new URLSearchParams(_auConsulta(auState.rascunho)))
    if (pedido !== auState.pedidoOpcoes || !auState.aberta) return
    auState.opcoes = o
  } catch (e) { if (!_auCaiu(e)) toast(e.message, 'err'); return }
  const alvo = document.getElementById('au-filtros'), foco = document.activeElement?.id
  if (!alvo) return
  alvo.innerHTML = _auHtmlFiltros()
  if (foco) document.getElementById(foco)?.focus()
}

function _auAplicar() {
  // O que está sendo digitado na inscrição vale mesmo sem sair do campo.
  const i = document.getElementById('au-inscricao')
  if (i) auState.rascunho.inscricao = i.value.trim()
  const r = auState.rascunho
  if (r.de && r.ate_dia && r.de > r.ate_dia) { toast('A data "De" é depois da data "Até".', 'err'); return }
  auState.filtros = { ...r }
  carregarAuditoria()
}

function _auLimpar() {
  auState.filtros = { ...AU_VAZIO, de: _auDia(30), ate_dia: _auDia() }
  auState.rascunho = { ...auState.filtros }
  auState.busca = ''
  carregarAuditoria()
}

function _auAlternarFiltros() {
  auState.filtrosAbertos = !auState.filtrosAbertos
  _auPintar()
}

let _auBuscaTimer = null
function _auBuscar(v) {
  auState.busca = v
  clearTimeout(_auBuscaTimer)
  _auBuscaTimer = setTimeout(() => { if (auState.aberta) carregarAuditoria() }, 400)
}

/** Abre ou fecha uma ação da lista. @param {number} ate o registro final dela */
async function _auAbrir(ate) {
  if (auState.abertos.has(ate)) { auState.abertos.delete(ate); _auPintar(); return }
  const l = auState.linhas.find(x => x.ate === ate)
  if (!l) return
  auState.abertos.set(ate, 'carregando')
  _auPintar()
  try {
    const d = await _auPedir('/api/auditoria/detalhe?' + new URLSearchParams({ ..._auConsulta(), inicio: l.de, fim: l.ate }))
    if (auState.abertos.has(ate)) auState.abertos.set(ate, d)
  } catch (e) {
    if (_auCaiu(e)) return
    auState.abertos.delete(ate)
    toast(e.message, 'err')
  }
  _auPintar()
}

function _auHtmlDetalhe(d) {
  if (d === 'carregando') return '<div class="au-det"><span class="ec-gira" aria-hidden="true"></span>Carregando…</div>'
  const mudou = m => m.de === null && m.para === null ? esc(m.campo)
    : `${esc(m.campo)}: ${m.de !== null ? esc(m.de) + ' → ' : ''}<b>${esc(m.para ?? 'vazio')}</b>`
  return `<div class="au-det"><table><thead><tr><th>Inscrição</th><th>Registro</th><th>O que mudou</th></tr></thead><tbody>
    ${d.linhas.map(l => `<tr><td class="mono">${esc(l.inscricao || '—')}</td><td>${esc(l.alvo)}</td><td>${l.mudou.map(mudou).join('<br>') || '—'}</td></tr>`).join('')}</tbody></table>
    <p>${d.total > d.linhas.length ? `Mostrando ${_auN(d.linhas.length)} de ${_auN(d.total)}; a planilha traz todos. ` : ''}${d.aparelho ? 'Feito por: ' + esc(d.aparelho) : ''}${d.ip ? ' · endereço de rede ' + esc(d.ip) : ''}</p></div>`
}

const _auDiaExtenso = d => _auData(d) + ', ' + new Date(d + 'T12:00').toLocaleDateString('pt-BR', { weekday: 'long' })

function _auPintar() {
  const el = _auEl()
  if (!el || !auState.aberta) return
  const f = auState.filtros, usados = ['quem', 'onde', 'acao', 'inscricao'].filter(k => f[k]).length + (f.de || f.ate_dia ? 1 : 0)
  const rolagem = el.querySelector('.par-fixo-lista')?.scrollTop ?? 0
  const foco = document.activeElement?.id === 'au-busca' ? document.activeElement.selectionStart : null
  let dia = ''
  const linhas = auState.linhas.map(l => {
    const cab = l.dia !== dia ? `<div class="au-dia">${esc(_auDiaExtenso(l.dia))}</div>` : ''
    dia = l.dia
    const d = auState.abertos.get(l.ate)
    return `${cab}<button type="button" class="au-ato${d ? ' ab' : ''}" aria-expanded="${!!d}" onclick="_auAbrir(${Number(l.ate)})"><time>${esc(l.hora)}</time>
      <span class="au-quem">${esc(l.quem)}</span><span class="au-oque"><b>${esc(l.titulo)}</b>${l.sub ? `<small>${esc(l.sub)}</small>` : ''}</span>
      <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>${d ? _auHtmlDetalhe(d) : ''}`
  }).join('')
  const conta = auState.carregando ? '<span class="ec-gira" aria-hidden="true"></span>Carregando…'
    : `<b>${_auN(auState.total)} registro${auState.total === 1 ? '' : 's'}</b>${f.de ? ' de ' + _auData(f.de) : ''}${f.ate_dia ? ' até ' + _auData(f.ate_dia) : ''}`
  el.innerHTML = `<div class="par-fixo-topo">
      <div class="jt-linha"><label class="jt-busca" for="au-busca">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" id="au-busca" placeholder="Pesquisar por inscrição, bairro, lei ou documento" autocomplete="off" value="${esc(auState.busca)}" oninput="_auBuscar(this.value)"></label>
        <button type="button" class="bs-mais ec-mais-filtros${auState.filtrosAbertos ? ' aberto' : ''}" onclick="_auAlternarFiltros()" title="Filtros" aria-label="Filtros" aria-expanded="${auState.filtrosAbertos}" aria-controls="au-filtros">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M7 12h10M11 18h2"/></svg>${usados ? `<span class="filtro-cont">${usados}</span>` : ''}</button></div>
      <div class="ec-filtros au-filtros" id="au-filtros" ${auState.filtrosAbertos ? '' : 'hidden'}>${auState.filtrosAbertos ? _auHtmlFiltros() : ''}</div>
      <div class="au-conta"><span aria-live="polite">${conta}</span>
        <label><input type="checkbox" ${auState.juntar ? 'checked' : ''} onchange="auState.juntar = this.checked; carregarAuditoria()"> Juntar o que foi feito de uma vez</label></div>
    </div>
    <div class="par-fixo-lista au-lista${auState.carregando ? ' au-espera' : ''}" aria-busy="${auState.carregando}">
      ${auState.erro ? `<div class="cad-nota cad-erro">${esc(auState.erro)}</div>` : linhas || (auState.carregando ? '' : '<div class="vazio-msg">Nenhum registro com estes filtros.</div>')}
      ${auState.antes && !auState.erro ? '<div class="au-mais"><button type="button" class="btn" onclick="carregarAuditoria(true)">Mostrar mais</button></div>' : ''}
    </div>
    <div class="jt-rodape"><span class="imp-sub">Aqui nada se altera nem se apaga. Entradas, senhas erradas e downloads ficam por 1 ano.</span>
      <div class="btn-row"><button type="button" class="btn" onclick="trancarAuditoria()">Trancar</button>
        ${auState.total ? '<button type="button" class="btn primary" id="au-planilha" onclick="_auPlanilha()">Baixar planilha</button>' : ''}</div></div>`
  const lista = el.querySelector('.par-fixo-lista')
  if (lista) lista.scrollTop = rolagem
  if (foco !== null) { const b = document.getElementById('au-busca'); b?.focus(); b?.setSelectionRange(foco, foco) }
}

async function _auPlanilha() {
  if (auState.total > auState.teto) { toast(`São ${_auN(auState.total)} registros, e a planilha vai até ${_auN(auState.teto)}. Diminua o período.`, 'err'); return }
  const bt = document.getElementById('au-planilha')
  bt.disabled = true
  bt.textContent = 'Gerando…'
  try {
    const r = await fetch('/auditoria/planilha?' + new URLSearchParams(_auConsulta()), { headers: { Accept: 'application/json' } })
    if (!r.ok) throw Object.assign(new Error((await r.json().catch(() => ({}))).message || 'Não consegui gerar a planilha.'), { status: r.status })
    _auRenovar()
    const url = URL.createObjectURL(await r.blob()), a = document.createElement('a')
    a.href = url
    a.download = r.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'auditoria.xlsx'
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10000)
  } catch (e) { if (_auCaiu(e)) return; toast(e.message, 'err') }
  _auPintar()
}

/** A janela própria, de quem não é administrador. */
function abrirJanelaAuditoria() {
  openModal('m-auditoria')
  abrirAuditoria()
}

// Fechou a janela, por qualquer caminho: tranca.
document.addEventListener('DOMContentLoaded', () => {
  const janela = _auEl()?.closest('.modal-bg')
  if (janela) new MutationObserver(() => { if (auState.aberta && !janela.offsetParent && getComputedStyle(janela).display === 'none') trancarAuditoria() })
    .observe(janela, { attributes: true, attributeFilter: ['class', 'style'] })
})
