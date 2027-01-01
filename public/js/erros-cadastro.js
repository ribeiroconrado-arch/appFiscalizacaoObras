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
  /** O botão de filtros: `filtros` é o que vale na lista; `rascunho`, o que está nos campos até o Buscar. */
  filtros: { origem: '', tipo: '', de: '', ate_dia: '' },
  rascunho: { origem: '', tipo: '', de: '', ate_dia: '' },
  filtrosAbertos: false,
  /** @type {Object|null} quantos casos cada escolha traria, para o rascunho */
  opcoes: null,
  /** @type {Map<string, {d:Object, em:number}>} listas já carregadas, por filtro */
  guardadas: new Map(),
  emVoo: false,
  refazer: false,
  /** @type {Object|null} a última resposta */
  dados: null,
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
  for (const [k, v] of Object.entries(errosCad.filtros)) if (v) q[k] = v
  return q
}

const EC_ORIGENS = { curador: 'Curadoria do mapa', regra: 'Verificação automática' }

/** Os campos do filtro, com a quantidade de cada escolha. O tipo só existe no que a verificação automática achou. */
function _ecHtmlFiltros() {
  const r = errosCad.rascunho, o = errosCad.opcoes || { total: 0, origem: {}, tipo: [] }
  const n = v => Number(v || 0).toLocaleString('pt-BR')
  const soma = Object.values(o.origem).reduce((s, v) => s + v, 0)
  const tipos = o.tipo.some(t => t.tipo === r.tipo) || !r.tipo ? o.tipo : [...o.tipo, { tipo: r.tipo, rotulo: errosCad.rotuloTipo || r.tipo, n: 0 }]
  const curadoria = r.origem === 'curador'
  const op = (v, rot, atual) => `<option value="${esc(v)}" ${v === atual ? 'selected' : ''}>${esc(rot)}</option>`
  return `
    <label class="ec-campo">Quem encontrou<select id="ec-origem" onchange="_ecRascunho('origem', this.value)">
      ${op('', `Todos (${n(soma)})`, r.origem)}${Object.entries(EC_ORIGENS).map(([k, rot]) => op(k, `${rot} (${n(o.origem[k])})`, r.origem)).join('')}</select></label>
    <label class="ec-campo">O que está errado<select id="ec-tipo" ${curadoria ? 'disabled' : ''} onchange="_ecRascunho('tipo', this.value)">
      ${curadoria ? '<option value="">Descrito em cada caso</option>'
        : op('', `Todos (${n(o.tipo.reduce((s, t) => s + t.n, 0))})`, r.tipo) + tipos.map(t => op(t.tipo, `${t.rotulo} (${n(t.n)})`, r.tipo)).join('')}</select></label>
    <label class="ec-campo">De<input type="date" id="ec-de" value="${esc(r.de)}" onchange="_ecRascunho('de', this.value)"></label>
    <label class="ec-campo">Até<input type="date" id="ec-ate" value="${esc(r.ate_dia)}" onchange="_ecRascunho('ate_dia', this.value)"></label>
    <div class="btn-row ec-filtros-acoes"><button type="button" class="btn" onclick="_ecLimparFiltros()">Limpar</button>
      <button type="button" class="btn primary" onclick="_ecAplicarFiltros()">Buscar · ${n(o.total)}</button></div>`
}

function _ecAlternarFiltros() {
  errosCad.filtrosAbertos = !errosCad.filtrosAbertos
  errosCad.rascunho = { ...errosCad.filtros }
  errosCad.opcoes = errosCad.dados?.opcoes || null
  pintarErrosDoCadastro()
}

/** Uma escolha nos campos: refaz as quantidades. A lista só muda no Buscar. */
async function _ecRascunho(campo, valor) {
  const r = errosCad.rascunho
  r[campo] = valor
  if (campo === 'origem' && valor === 'curador') r.tipo = ''
  if (campo === 'tipo') errosCad.rotuloTipo = errosCad.opcoes?.tipo.find(t => t.tipo === valor)?.rotulo
  const q = _ecFiltro()
  for (const [k, v] of Object.entries(r)) { if (v) q[k] = v; else delete q[k] }
  const pedido = errosCad.pedidoOpcoes = (errosCad.pedidoOpcoes || 0) + 1
  try {
    const o = await _confPedir('/api/conferencias/cadastro/opcoes?' + new URLSearchParams(q))
    if (pedido !== errosCad.pedidoOpcoes) return
    errosCad.opcoes = o
  } catch (e) { toast(e.message, 'err'); return }
  const alvo = document.getElementById('ec-filtros')
  if (!alvo) return
  const foco = document.activeElement?.id
  alvo.innerHTML = _ecHtmlFiltros()
  if (foco) document.getElementById(foco)?.focus()
}

function _ecAplicarFiltros() {
  const r = errosCad.rascunho
  if (r.de && r.ate_dia && r.de > r.ate_dia) { toast('A data "De" é depois da data "Até".', 'err'); return }
  errosCad.filtros = { ...r }
  errosCad.rascunho = { ...r }
  carregarErrosDoCadastro({ guardada: true })
}

function _ecLimparFiltros() {
  errosCad.filtros = { origem: '', tipo: '', de: '', ate_dia: '' }
  errosCad.rascunho = { ...errosCad.filtros }
  errosCad.busca = ''
  errosCad.cartao = null
  carregarErrosDoCadastro({ guardada: true })
}

/** O filtro em uso, por extenso, ao lado da contagem. */
function _ecFiltroPorExtenso() {
  const f = errosCad.filtros, achado = errosCad.dados?.total === 1 ? 'encontrado' : 'encontrados'
  return [f.origem && `${achado} na ${EC_ORIGENS[f.origem].toLowerCase()}`,
    f.tipo && `"${errosCad.dados?.opcoes?.tipo.find(t => t.tipo === f.tipo)?.rotulo || errosCad.rotuloTipo || f.tipo}"`,
    f.de && 'de ' + dataBR(f.de), f.ate_dia && 'até ' + dataBR(f.ate_dia)].filter(Boolean).join(', ')
}

/** Por quanto tempo uma lista já carregada é mostrada de novo sem pedir ao servidor. */
const EC_GUARDAR_MS = 60000

/**
 * Traz a lista do filtro em uso. UM pedido por vez (31/12/2026): cliques
 * seguidos nos cartões viravam um pedido cada, lotavam o servidor e atrasavam
 * todos; agora, quando o pedido em andamento volta, sai só o da última escolha.
 * @param {{guardada?: boolean}} [op] guardada: serve a lista já carregada há pouco
 *   (troca de cartão, bairro, pesquisa e filtro). Sem ela, tudo é pedido de novo.
 */
async function carregarErrosDoCadastro({ guardada = false } = {}) {
  if (!guardada) errosCad.guardadas.clear()
  const chave = () => String(new URLSearchParams(_ecFiltro()))
  const pronta = errosCad.guardadas.get(chave())
  if (pronta && Date.now() - pronta.em < EC_GUARDAR_MS) { _ecReceber(pronta.d); return }
  _ecMostrarEspera()
  if (!guardada) errosCad.refazer = true
  if (errosCad.emVoo) return
  errosCad.emVoo = true
  try {
    for (;;) {
      const pedida = chave()
      errosCad.refazer = false
      let d, erro = false
      try { d = await _confPedir('/api/conferencias/cadastro?' + pedida) } catch (e) {
        erro = true
        d = { erro: e.message, linhas: [], contagens: errosCad.dados?.contagens || {}, total: 0 }
      }
      if (errosCad.refazer) continue                       // algo mudou no meio: esta já está velha
      if (!erro) errosCad.guardadas.set(pedida, { d, em: Date.now() })
      if (pedida === chave()) { _ecReceber(d); return }
      const outra = errosCad.guardadas.get(chave())
      if (outra) { _ecReceber(outra.d); return }
    }
  } finally { errosCad.emVoo = false }
}

/** @param {Object} d a resposta da lista */
function _ecReceber(d) {
  errosCad.dados = d
  if (d.opcoes) errosCad.opcoes = d.opcoes
  pintarErrosDoCadastro()
  // Escolha ainda não buscada fica nos campos, com as quantidades dela.
  const r = errosCad.rascunho
  if (!d.erro && Object.keys(r).some(k => r[k] !== errosCad.filtros[k])) _ecRascunho('origem', r.origem)
}

/** O clique aparece na hora: o cartão escolhido marcado, e a lista antiga apagada até a nova chegar. */
function _ecMostrarEspera() {
  const ficha = document.querySelector('#m-conferencia .ec-ficha')
  if (confState.aba !== 'cadastro' || !ficha) return
  ficha.classList.add('ec-espera')
  ficha.querySelector('.jt-rolagem')?.setAttribute('aria-busy', 'true')
  ficha.querySelectorAll('[data-cartao]').forEach(b => {
    const at = b.dataset.cartao === errosCad.cartao
    b.classList.toggle('ativo', at)
    b.setAttribute('aria-pressed', at)
  })
  // Planilha e PDF falam do que está contado na tela: esperam a lista nova.
  ficha.querySelectorAll('[data-da-lista]').forEach(b => { b.disabled = true })
  const conta = ficha.querySelector('.jt-conta')
  if (conta) conta.innerHTML = '<span class="ec-gira" aria-hidden="true"></span>Carregando…'
}

function pintarErrosDoCadastro() {
  if (confState.aba !== 'cadastro') return
  const d = errosCad.dados, c = d?.contagens || {}
  const n = v => Number(v || 0).toLocaleString('pt-BR')
  const todos = errosCad.bairro === ''
  const usados = Object.values(errosCad.filtros).filter(Boolean).length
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
        ${p.encontrado_em ? `<div class="imp-sub">${p.curador ? 'Curadoria do mapa' : 'Verificação automática'} · encontrado em ${esc(p.encontrado_em)}</div>` : ''}
        ${detalhe ? `<div class="imp-sub">${detalhe}</div>` : ''}${p.conferir ? `<div class="imp-sub">Conferir: ${esc(p.conferir)}</div>` : ''}${andamento}</td>
      <td>${sit}</td>
      <td class="jt-acoes">${alvo ? `<button type="button" class="btn sm" onclick="_ecVerNoMapa(${Number(alvo)}, ${!p.lote_id})">${p.lote_id ? 'Ver no mapa' : 'Ver a quadra'}</button>` : ''}</td></tr>`
  }

  const vazio = !d ? '<div class="vazio-msg">Carregando…</div>'
    : d.erro ? `<div class="cad-nota cad-erro">${esc(d.erro)}</div>`
      : d.nunca ? '<p class="imp-expl">O cadastro ainda não foi verificado. Toque em <b>Verificar agora</b>.</p>'
        : `<div class="cad-nota imp-nota">${errosCad.busca.trim() ? 'Nenhum caso com o que foi pesquisado.' : usados ? 'Nenhum caso com estes filtros.' : 'Nenhum caso aqui.'}</div>`

  _confCorpo(`
   <div class="jt imp-ficha ec-ficha">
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
        return `<button type="button" class="imp-kpi conf-kpi${c[id] ? '' : ' zero'}${at ? ' ativo' : ''}" data-cartao="${id}" style="--kpi-cor:${cor}" aria-pressed="${at}" ${c[id] || at ? '' : 'disabled'}
          title="${at ? 'Voltar a todos os que faltam conferir' : 'Mostrar só estes'}" onclick="_ecCartao('${id}')"><small><i></i>${rot}</small><b>${n(c[id])}</b></button>`
      }).join('')}</div>
      <div class="jt-linha"><label class="jt-busca" for="ec-busca">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" id="ec-busca" placeholder="Pesquisar por inscrição, rua, bairro ou motivo" autocomplete="off" value="${esc(errosCad.busca)}" oninput="_ecBuscar(this.value)">
      </label><button type="button" class="bs-mais ec-mais-filtros${errosCad.filtrosAbertos ? ' aberto' : ''}" onclick="_ecAlternarFiltros()"
          title="Filtros" aria-label="Filtros" aria-expanded="${errosCad.filtrosAbertos}" aria-controls="ec-filtros">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M7 12h10M11 18h2"/></svg>
          ${usados ? `<span class="filtro-cont">${usados}</span>` : ''}</button>
        <span class="jt-conta" aria-live="polite">${d && !d.erro ? `${n(d.total)} caso${d.total === 1 ? '' : 's'}${usados ? ' ' + esc(_ecFiltroPorExtenso()) : ''}` : ''}</span></div>
      <div class="ec-filtros" id="ec-filtros" ${errosCad.filtrosAbertos ? '' : 'hidden'}>${errosCad.filtrosAbertos ? _ecHtmlFiltros() : ''}</div>
    </div>
    <div class="jt-rolagem">
      ${d?.linhas?.length ? `
        <table class="imp-tabela jt-tabela ec-tabela">
          <thead><tr><th>Imóvel</th><th>Prioridade</th><th>O que parece errado</th><th>Situação</th><th></th></tr></thead>
          <tbody>${d.linhas.map(linha).join('')}</tbody></table>
        ${d.total > d.linhas.length ? `<div class="imp-sub ec-mais">Mostrando ${n(d.linhas.length)} de ${n(d.total)}. A planilha traz todos.</div>` : ''}` : vazio}
    </div>
    <div class="jt-rodape">
      <span class="imp-sub">São suspeitas, não erros confirmados. A lista, a planilha e o PDF não trazem dados do proprietário.</span>
      <div class="btn-row imp-acoes">
        <button type="button" class="btn" onclick="fModalBtn('m-conferencia')">Fechar</button>
        ${d?.total ? '<button type="button" class="btn" data-da-lista onclick="_ecPlanilha()">Baixar planilha</button>' : ''}
        ${d?.total ? '<button type="button" class="btn primary" data-da-lista aria-haspopup="menu" onclick="_ecEscolherModelo(event)">Gerar PDF</button>' : ''}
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
  carregarErrosDoCadastro({ guardada: true })
}

function _ecCartao(id) {
  errosCad.cartao = errosCad.cartao === id ? null : id
  carregarErrosDoCadastro({ guardada: true })
}

let _ecBuscaTimer = null
function _ecBuscar(v) {
  errosCad.busca = v
  clearTimeout(_ecBuscaTimer)
  _ecBuscaTimer = setTimeout(() => carregarErrosDoCadastro({ guardada: true }), 300)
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
    _ecOferecerEnviados('A planilha', filtro, ate)
  } catch (e) { toast(e.message, 'err') }
}

/** Os dois modelos do PDF, na lista padrão do sistema. @param {MouseEvent} ev */
function _ecEscolherModelo(ev) {
  abrirMenuNovo(ev, [
    { rotulo: 'Resumido', obs: 'Lotes da mesma rua com o mesmo problema numa linha só. Para ir com o ofício.', acao: () => _ecPdf('resumido') },
    { rotulo: 'Com espaço para resposta', obs: 'Um imóvel por linha, para o tributário responder e devolver assinado.', acao: () => _ecPdf('resposta') },
  ])
}

/** O PDF do filtro, num dos dois modelos; depois, a mesma pergunta da planilha. @param {'resumido'|'resposta'} modelo */
function _ecPdf(modelo) {
  const filtro = _ecFiltro(), ate = errosCad.dados?.ultimo || 0
  const abriu = VisorPdf.abrirOuAba({ url: '/conferencias/cadastro/pdf?' + new URLSearchParams({ ...filtro, modelo, ate }), titulo: 'Erros do cadastro' })
  if (!abriu) { toast('O navegador bloqueou a nova aba. Libere e tente de novo.', 'err'); return }
  // No celular o PDF abre por cima desta janela: a pergunta ficaria no caminho dele.
  if (!document.querySelector('.vpdf')) _ecOferecerEnviados('O PDF', filtro, ate)
}

/** O que saiu daqui vai para o tributário? Marca só os casos em aberto que estavam no arquivo. */
function _ecOferecerEnviados(oQue, filtro, ate) {
  if (['enviada', 'certa', 'corrigida'].includes(filtro.cartao)) return
  const total = errosCad.dados?.total || 0
  confirmarAcao({
    titulo: 'Marcar como enviados?',
    mensagem: `${oQue} saiu com ${total.toLocaleString('pt-BR')} caso(s). Se já vai para o tributário, marque todos como enviados. Dá para mudar depois, um a um.`,
    textoBtn: 'Marcar como enviados',
    onConfirm: async () => {
      try {
        toast((await _ecEnviar('/api/conferencias/cadastro/marcar', { ...filtro, todos: true, ate, situacao: 'enviada' })).message)
        carregarErrosDoCadastro()
      } catch (e) { toast(e.message, 'err') }
    },
  })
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
