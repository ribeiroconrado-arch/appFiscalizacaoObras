/**
 * ERROS DO CADASTRO — a segunda aba da janela da conferência.
 *
 * A primeira aba (conferencia-bairro.js) é a fila de correção do DESENHO; esta
 * é a lista do que parece errado no próprio cadastro da prefeitura, de um
 * bairro ou da cidade, com a prioridade e o andamento até o tributário
 * corrigir. As suspeitas são do servidor (App\Services\PendenciasDoCadastro),
 * refeitas a cada conferência e a cada carga do cadastro.
 */

const errosCad = {
  /** @type {string|null} null = o bairro da conferência; '' = todos os bairros */
  bairro: null,
  /** @type {string|null} cartão ligado: '1','2','3','enviada','certa','corrigida' (null = a conferir) */
  cartao: null,
  busca: '',
  /** @type {Object|null} a última resposta */
  dados: null,
  pedido: 0,
}

const EC_CARTOES = [
  ['1', 'Alta prioridade', '#E24B4A'], ['2', 'Média prioridade', '#EF9F27'], ['3', 'Baixa prioridade', '#6B7280'],
  ['enviada', 'Enviados', '#378ADD'], ['certa', 'Está certo assim', '#1D9E75'], ['corrigida', 'Corrigidos', '#1D9E75'],
]
const EC_SITUACOES = { aberta: 'A conferir', enviada: 'Enviado ao tributário', certa: 'Está certo assim' }
const EC_PRIORIDADE = { 1: ['Alta', 'bd-er'], 2: ['Média', 'bd-pe'], 3: ['Baixa', ''] }

/** As duas abas, no alto da janela. @param {'mapa'|'cadastro'} aba */
function htmlAbasDaConferencia(aba) {
  const b = (id, rot) => `<button type="button" role="tab" aria-selected="${aba === id}" class="${aba === id ? 'at' : ''}" onclick="abaDaConferencia('${id}')">${rot}</button>`
  return `<div class="sub-abas ec-abas" role="tablist" aria-label="Conferência">${b('mapa', 'Mapa × cadastro')}${b('cadastro', 'Erros do cadastro')}</div>`
}

/** Troca de aba. @param {'mapa'|'cadastro'} aba */
function abaDaConferencia(aba) {
  confState.aba = aba
  if (aba === 'cadastro') { errosCad.bairro ??= confState.bairro; errosCad.dados = null; pintarErrosDoCadastro(); carregarErrosDoCadastro(); return }
  // Na outra aba pode ter sido escolhido outro bairro: as duas falam do mesmo.
  if (errosCad.bairro && errosCad.bairro !== confState.bairro) {
    _confCorpo('<div class="vazio-msg">Carregando…</div>')
    _confCarregar(errosCad.bairro).catch(e => toast(e.message, 'err'))
  } else pintarJanelaConferencia()
}

const _ecFiltro = () => {
  const q = { bairro: errosCad.bairro || '' }
  if (errosCad.cartao) q.cartao = errosCad.cartao
  if (errosCad.busca.trim()) q.busca = errosCad.busca.trim()
  return q
}

async function carregarErrosDoCadastro() {
  const pedido = ++errosCad.pedido
  try {
    const d = await _confPedir('/api/conferencias/cadastro?' + new URLSearchParams(_ecFiltro()))
    if (pedido !== errosCad.pedido || confState.aba !== 'cadastro') return   // já pediram outra coisa
    errosCad.dados = d
    pintarErrosDoCadastro()
  } catch (e) {
    if (pedido !== errosCad.pedido) return
    errosCad.dados = { erro: e.message, linhas: [], contagens: {}, total: 0 }
    pintarErrosDoCadastro()
  }
}

function pintarErrosDoCadastro() {
  if (confState.aba !== 'cadastro') return
  const d = errosCad.dados, c = d?.contagens || {}
  const n = v => Number(v || 0).toLocaleString('pt-BR')
  const todos = errosCad.bairro === ''
  const rolagem = _confRolavel()?.scrollTop ?? 0
  const foco = document.activeElement?.id === 'ec-busca' ? document.activeElement.selectionStart : null

  const linha = p => {
    const x = p.dados || {}
    const [rot, cor] = EC_PRIORIDADE[p.prioridade] || ['', '']
    const medidas = [x.testada, x.fundo, x.direito, x.esquerdo]
    const med = i => medidas[i] ? fmtNum(medidas[i]) : '—'
    const detalhe = [
      medidas.some(v => v) ? 'Frente ' + med(0) + ' · fundo ' + med(1) + ' · lados ' + med(2) + ' e ' + med(3) + ' m' : '',
      x.logradouro ? esc(x.logradouro) + (x.numero ? ', ' + esc(x.numero) : '') : '',
    ].filter(Boolean).join(' · ')
    const andamento = p.situacao_motivo || p.situacao_em
      ? `<div class="imp-sub">${esc(p.situacao_motivo || EC_SITUACOES[p.situacao] || '')}${p.situacao_em ? ` · ${esc(p.situacao_por)}, ${esc(p.situacao_em)}` : ''}</div>` : ''
    const sit = p.situacao === 'corrigida' ? '<span class="badge bd-ok">Corrigido</span>'
      : `<select class="ec-sit" aria-label="Situação de ${esc(p.inscricao)}" onchange="_ecMarcar(${Number(p.id)}, this)">
          ${Object.entries(EC_SITUACOES).map(([k, r]) => `<option value="${k}" ${k === p.situacao ? 'selected' : ''}>${r}</option>`).join('')}</select>`
    const alvo = p.lote_id || p.quadra_lote_id
    return `<tr>
      <td><b>Q ${esc(p.quadra)} · L ${esc(p.lote)}</b><div class="imp-sub mono">${esc(p.inscricao)}</div>${todos ? `<div class="imp-sub">${esc(p.bairro || '')}</div>` : ''}</td>
      <td><span class="badge ${cor}">${rot}</span></td>
      <td class="jt-quebra"><b>${esc(p.tipo)}</b><div>${esc(p.motivo)}</div>
        ${detalhe ? `<div class="imp-sub">${detalhe}</div>` : ''}${p.conferir ? `<div class="imp-sub">Conferir: ${esc(p.conferir)}</div>` : ''}${andamento}</td>
      <td>${sit}</td>
      <td class="jt-acoes">${alvo ? `<button type="button" class="btn sm" onclick="_ecVerNoMapa(${Number(alvo)}, ${!p.lote_id})">${p.lote_id ? 'Ver no mapa' : 'Ver a quadra'}</button>` : ''}</td></tr>`
  }

  const vazio = !d ? '<div class="vazio-msg">Carregando…</div>'
    : d.erro ? `<div class="cad-nota cad-erro">${esc(d.erro)}</div>`
      : d.nunca ? '<p class="imp-expl">O cadastro ainda não foi verificado. Toque em <b>Verificar agora</b>.</p>'
        : `<div class="cad-nota imp-nota">${errosCad.busca.trim() ? 'Nenhum caso com o que foi pesquisado.' : 'Nenhum caso aqui.'}</div>`

  _confCorpo(`
   <div class="jt imp-ficha">
    <div class="jt-topo imp-ficha-topo">
      ${htmlAbasDaConferencia('cadastro')}
      <div class="ec-linha">
        <div class="conf-topo"><select id="ec-bairro" data-combo aria-label="Bairro" onchange="_ecBairro(this.value)">
          <option value="" ${todos ? 'selected' : ''}>Todos os bairros</option>
          ${(confState.bairros || []).filter(b => b.ligado).map(b => `<option value="${esc(b.bairro)}" ${b.bairro === errosCad.bairro ? 'selected' : ''}>${esc(b.oficial || b.bairro)}</option>`).join('')}
        </select></div>
        <button type="button" class="btn sm" id="ec-verificar" onclick="_ecVerificar()">Verificar agora</button>
      </div>
      <div class="imp-kpis conf-kpis">${EC_CARTOES.map(([id, rot, cor]) => {
        const at = errosCad.cartao === id
        return `<button type="button" class="imp-kpi conf-kpi${c[id] ? '' : ' zero'}${at ? ' ativo' : ''}" style="--kpi-cor:${cor}" aria-pressed="${at}" ${c[id] || at ? '' : 'disabled'}
          title="${at ? 'Voltar a todos os que faltam conferir' : 'Mostrar só estes'}" onclick="_ecCartao('${id}')"><small><i></i>${rot}</small><b>${n(c[id])}</b></button>`
      }).join('')}</div>
      <div class="jt-linha"><label class="jt-busca" for="ec-busca">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" id="ec-busca" placeholder="Pesquisar por inscrição, rua, bairro ou motivo" autocomplete="off" value="${esc(errosCad.busca)}" oninput="_ecBuscar(this.value)">
      </label><span class="jt-conta" aria-live="polite">${d && !d.erro ? `${n(d.total)} caso${d.total === 1 ? '' : 's'}` : ''}</span></div>
    </div>
    <div class="jt-rolagem">
      ${d?.linhas?.length ? `
        <table class="imp-tabela jt-tabela ec-tabela">
          <thead><tr><th>Imóvel</th><th>Prioridade</th><th>O que parece errado</th><th>Situação</th><th></th></tr></thead>
          <tbody>${d.linhas.map(linha).join('')}</tbody></table>
        ${d.total > d.linhas.length ? `<div class="imp-sub ec-mais">Mostrando ${n(d.linhas.length)} de ${n(d.total)}. A planilha traz todos.</div>` : ''}` : vazio}
    </div>
    <div class="jt-rodape">
      <span class="imp-sub">São suspeitas, não erros confirmados. A lista e a planilha não trazem dados do proprietário.</span>
      <div class="btn-row imp-acoes">
        <button type="button" class="btn" onclick="fModalBtn('m-conferencia')">Fechar</button>
        ${d?.total ? '<button type="button" class="btn primary" onclick="_ecPlanilha()">Baixar planilha</button>' : ''}
      </div>
    </div>
   </div>`)
  const q = _confRolavel()
  if (q) q.scrollTop = rolagem
  if (foco !== null) { const b = document.getElementById('ec-busca'); b?.focus(); b?.setSelectionRange(foco, foco) }
}

function _ecBairro(bairro) {
  errosCad.bairro = bairro
  errosCad.cartao = null
  carregarErrosDoCadastro()
}

function _ecCartao(id) {
  errosCad.cartao = errosCad.cartao === id ? null : id
  carregarErrosDoCadastro()
}

let _ecBuscaTimer = null
function _ecBuscar(v) {
  errosCad.busca = v
  clearTimeout(_ecBuscaTimer)
  _ecBuscaTimer = setTimeout(carregarErrosDoCadastro, 300)
}

const _ecEnviar = (url, corpo) => _confPedir(url, {
  method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corpo),
})

/** Verifica de novo o bairro escolhido (ou a cidade). */
async function _ecVerificar() {
  const btn = document.getElementById('ec-verificar')
  if (btn) { btn.disabled = true; btn.textContent = 'Verificando…' }
  try { toast((await _ecEnviar('/api/conferencias/cadastro/atualizar', { bairro: errosCad.bairro || '' })).message) } catch (e) { toast(e.message, 'err') }
  carregarErrosDoCadastro()
}

/** A situação de um caso. "Está certo assim" pede o motivo: é o que explica, depois, por que não foi enviado. */
function _ecMarcar(id, campo) {
  const p = errosCad.dados?.linhas.find(x => x.id === id)
  const situacao = campo.value
  const gravar = async motivo => {
    try {
      toast((await _ecEnviar('/api/conferencias/cadastro/marcar', { ids: [id], situacao, motivo })).message)
      if (p?.curador) _ecSincronizarMapa()
      carregarErrosDoCadastro()
    } catch (e) { toast(e.message, 'err'); campo.value = p?.situacao || 'aberta' }
  }
  if (situacao !== 'certa') { gravar(); return }
  campo.value = p?.situacao || 'aberta'      // só muda depois do motivo
  pedirTexto({
    titulo: 'Está certo assim', rotulo: `${p?.inscricao || ''} · por que não é erro?`,
    dica: 'Ex.: terreno em L, conferido na planta do loteamento. Se o cadastro deste imóvel mudar, o caso volta para a lista.',
    minimo: 10, textoBtn: 'Guardar', onOk: gravar,
  })
}

/** "Está certo" num caso vindo do mapa o devolve à fila do desenho: a outra aba precisa saber. */
function _ecSincronizarMapa() {
  if (confState.bairro) _confCarregar(confState.bairro, { janela: false, avisar: () => {} }).catch(() => { /* a aba recarrega ao abrir */ })
}

function _ecVerNoMapa(loteId, quadra) {
  fModalBtn('m-conferencia')
  if (quadra) toast('A inscrição não tem lote no mapa: este é um lote da mesma quadra.', 'aviso')
  irAoLoteNoMapa(loteId)
}

/** Baixa a planilha do filtro e, se há casos a conferir nela, oferece marcá-los como enviados. */
async function _ecPlanilha() {
  const filtro = _ecFiltro()
  try {
    const r = await fetch('/conferencias/cadastro/planilha?' + new URLSearchParams(filtro))
    if (!r.ok) throw new Error(r.status === 429 ? 'Muitos pedidos seguidos. Espere um minuto.' : 'Não consegui gerar a planilha.')
    const ate = Number(r.headers.get('X-Ultimo-Caso')) || 0
    const url = URL.createObjectURL(await r.blob())
    const a = document.createElement('a')
    a.href = url
    a.download = r.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'erros-do-cadastro.xlsx'
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10000)
    if (['enviada', 'certa', 'corrigida'].includes(filtro.cartao)) return
    const total = errosCad.dados?.total || 0
    confirmarAcao({
      titulo: 'Marcar como enviados?',
      mensagem: `A planilha saiu com ${total.toLocaleString('pt-BR')} caso(s). Se ela já vai para o tributário, marque todos como enviados. Dá para mudar depois, um a um.`,
      textoBtn: 'Marcar como enviados',
      onConfirm: async () => {
        try {
          toast((await _ecEnviar('/api/conferencias/cadastro/marcar', { ...filtro, todos: true, ate, situacao: 'enviada' })).message)
          carregarErrosDoCadastro()
        } catch (e) { toast(e.message, 'err') }
      },
    })
  } catch (e) { toast(e.message, 'err') }
}

// ── DA PRIMEIRA ABA PARA ESTA ────────────────────────────────

const _ecDigitos = i => String(i ?? '').replace(/\D/g, '')
/** A observação do apontamento, embaixo do detalhe da linha (conferência do bairro e ficha da importação). */
const htmlObsTributario = (motivos, l) => {
  const m = motivos?.[_ecDigitos(l?.inscricao)]
  return m ? `<div class="imp-sub">${esc(m)}</div>` : ''
}
/** Esta pendência do mapa já foi dita erro do cadastro? */
const _confErroDoCadastro = l => !!l?.inscricao && !!confState.errosCadastro?.has(_ecDigitos(l.inscricao))

/** "É erro do cadastro": sai da fila do desenho e entra na segunda aba (ou o contrário). */
async function apontarErroDoCadastro(inscricao, desfazer = false) {
  try {
    const d = await _ecEnviar('/api/conferencias/cadastro/apontar', { bairro: confState.bairro, inscricao, desfazer })
    confState.errosCadastro = new Set(d.erros_cadastro || [])
    confState.errosMotivos = d.erros_motivos || {}
    _depoisDeJustificar(d.message)
  } catch (e) { toast(e.message, 'err') }
}
