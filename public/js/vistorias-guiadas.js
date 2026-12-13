// ══════════════════════════════════════════════
// VISTORIAS GUIADAS — página de teste (22/11/2026)
//
// Três abas: Vistorias (a lista), Nova vistoria (modelo + PDFs anexados) e
// Modelos (só administrador). Abrir uma vistoria cobre a página com a
// execução: abertura com localização, etapas, itens livres e conclusão.
//
// Tudo é gravado no servidor na hora — a internet é pressuposta. As
// pendências conferidas aqui (para travar o "Próxima") são as mesmas que o
// servidor confere de novo ao iniciar e ao concluir: ver
// VistoriaGuiadaController::pendencias.
// ══════════════════════════════════════════════

const $ = (s, r = document) => r.querySelector(s)
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]))
const ic = n => `<svg class="i"><use href="#i-${n}"/></svg>`
const novoId = p => p + Math.random().toString(36).slice(2, 10)
const kb = b => b > 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.round(b / 1024) + ' KB'
const largo = () => window.matchMedia('(min-width: 900px)').matches

/** @param {string} t @param {boolean|'err'|'aviso'} [tipo] — 'err'/'aviso' são os do mapa (ditado.js) */
function toast(t, tipo) {
  const erro = tipo === true || tipo === 'err'
  const d = document.createElement('div'); d.className = 'toast' + (erro ? ' erro' : ''); d.textContent = t
  document.body.appendChild(d); setTimeout(() => d.remove(), erro ? 5000 : 2600)
}
function cobrir(txt) { const d = document.createElement('div'); d.className = 'cobre'; d.textContent = txt; document.body.appendChild(d); return () => d.remove() }

/** Chamada à API. Erro de validação vira mensagem legível. */
async function api(metodo, url, corpo) {
  const op = { method: metodo, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').content } }
  if (corpo instanceof FormData) op.body = corpo
  else if (corpo !== undefined) { op.body = JSON.stringify(corpo); op.headers['Content-Type'] = 'application/json' }
  const r = await fetch('/api/vistorias-guiadas' + url, op)
  let d = null
  try { d = await r.json() } catch { /* resposta sem corpo */ }
  if (!r.ok) {
    const lista = d?.errors ? Object.values(d.errors).flat() : []
    const e = new Error(lista.length ? lista.join(' ') : (d?.message || 'Falha de comunicação (' + r.status + ').'))
    e.lista = lista; e.status = r.status
    throw e
  }
  return d
}

const LOCAL = {
  nao: { r: 'Não exige', d: 'A vistoria abre sem localização. Fotos saem sem coordenada.' },
  gps: { r: 'GPS do aparelho', d: 'Exige a posição do aparelho antes de começar.' },
  mapa: { r: 'Marcar no mapa', d: 'O fiscal marca o ponto no mapa. Útil onde o GPS falha.' },
  gps_ou_mapa: { r: 'GPS ou mapa', d: 'Qualquer um dos dois libera o início.' },
  gps_e_mapa: { r: 'GPS e mapa', d: 'Exige os dois: a posição do aparelho e o ponto no mapa.' },
}
const RESP = [['sim', 'Confere'], ['nao', 'Não confere'], ['na', 'Não se aplica']]
// Os mesmos de VgItem (servidor).
const TIPOS_ITEM = { confere: 'Confere / Não confere', numero: 'Número', opcoes: 'Escolha', data: 'Data', texto: 'Texto' }
const METODOS = { trena: 'Medida com trena', estimativa: 'Estimativa visual', projeto: 'Conforme projeto apresentado', croqui: 'Calculada pelo croqui' }
const tipoI = it => TIPOS_ITEM[it.tipo] ? it.tipo : 'confere'
/** 1.234,56 — como o sistema escreve número. */
const fmtNum = n => n === null || n === undefined || n === '' ? '' : Number(n).toLocaleString('pt-BR', { maximumFractionDigits: 2 })
function lerNum(s) {
  s = String(s ?? '').trim(); if (!s) return null
  if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.')
  const n = Number(s); return Number.isFinite(n) && n >= 0 ? Math.round(n * 100) / 100 : NaN
}
const TIPOS = { imovel: 'Imóvel', pessoa: 'Pessoa', protocolo: 'Protocolo', denuncia: 'Denúncia' }
const MODULOS = { obras: 'Obras', posturas: 'Posturas' }
const EU = window.VG_EU

const VG = { modelos: [], vistorias: [], aba: 'vistorias', agentes: null }
// EMBUTIDA: a página está numa janela do mapa (vistoria-guiada-ponte.js).
// Fechar, atualizar a lista e gerar a peça são pedidos ao mapa.
const EMB = !!window.VG_EMBUTIDA && window.parent !== window
function avisarMapa(acao, dados = {}) {
  if (EMB) window.parent.postMessage({ vg: acao, ...dados }, location.origin)
}
/** Como a vistoria se chama numa linha: o local, senão o primeiro vínculo. */
const nomeV = v => v.local || v.vinculos?.[0]?.rotulo || 'Sem local informado'
async function carregarAgentes() {
  if (!VG.agentes) { try { VG.agentes = (await api('GET', '/agentes')).agentes } catch (e) { VG.agentes = []; toast(e.message, true) } }
  return VG.agentes
}

// ══════════════ busca de vínculo (usada na criação e na ficha) ══════════════
// O resultado é desenhado só na lista abaixo do campo: refazer o bloco inteiro
// a cada tecla tiraria o foco de quem está digitando.
const BV = {}
function buscaVinculoHtml(ctx) {
  const b = BV[ctx] || (BV[ctx] = { tipo: 'imovel', q: '', res: [] })
  const dica = { imovel: 'Inscrição ou bairro', pessoa: 'Nome ou CPF/CNPJ', protocolo: 'Número ou requerente', denuncia: 'Protocolo ou rua' }[b.tipo]
  return `<div class="bv">
    <div class="bv-linha">
      <select class="in" aria-label="Tipo de vínculo" onchange="BV['${ctx}'].tipo=this.value;BV['${ctx}'].res=[];refazerBusca('${ctx}')">
        ${ordemTipos(b).map(([k, t]) => `<option value="${k}" ${b.tipo === k ? 'selected' : ''}>${t}</option>`).join('')}</select>
      <input class="in" id="bv-q-${ctx}" placeholder="${dica}" value="${esc(b.q)}" oninput="digitarBusca('${ctx}',this.value)" autocomplete="off">
    </div>
    <div class="bv-res" id="bv-res-${ctx}">${resultadosHtml(ctx)}</div></div>`
}
// Com um imóvel já ligado, outro imóvel é raro: vai para o fim da lista.
function ordemTipos(b) {
  const l = Object.entries(TIPOS)
  if (!b.imovelPorUltimo) return l
  const i = l.findIndex(([k]) => k === 'imovel')
  return [...l.slice(0, i), ...l.slice(i + 1), ['imovel', 'Outro imóvel']]
}
// Sem imóvel ligado, a busca fica aberta como sempre. Com imóvel, fica recolhida
// num botão (o comum agora é pessoa, protocolo ou denúncia), a não ser que o
// modelo exija um vínculo que ainda falta: aí abre já nesse tipo.
function campoVinculoHtml(ctx, vinculos, exige) {
  const b = BV[ctx] || (BV[ctx] = { tipo: 'imovel', q: '', res: [] })
  b.imovelPorUltimo = vinculos.some(l => l.tipo === 'imovel')
  if (!b.imovelPorUltimo) {
    if (b.aberto) { b.aberto = false; b.tipo = 'imovel'; b.q = ''; b.res = [] } // o imóvel foi desligado: volta a pedir imóvel
    return buscaVinculoHtml(ctx)
  }
  const falta = (exige || []).filter(t => !vinculos.some(l => l.tipo === t))
  if (falta.length && !b.aberto) { b.aberto = true; b.tipo = falta[0] }
  if (b.aberto) return buscaVinculoHtml(ctx)
  return `<button type="button" class="bv-abrir" onclick="abrirBuscaVinculo('${ctx}')">${ic('mais')}Ligar pessoa, protocolo ou denúncia</button>`
}
function abrirBuscaVinculo(ctx) {
  const b = BV[ctx]; b.aberto = true
  if (b.tipo === 'imovel') b.tipo = 'pessoa'
  ctx === 'nv' ? renderNova() : renderFicha()
  $('#bv-q-' + ctx)?.focus()
}
function resultadosHtml(ctx) {
  const b = BV[ctx]
  if (!b.q || b.q.trim().length < 2) return ''
  if (b.carregando) return '<div class="bv-nada">Procurando…</div>'
  if (!b.res.length) return '<div class="bv-nada">Nada encontrado.</div>'
  return b.res.map((r, k) => `<button onclick="escolherVinculo('${ctx}',${k})">${ic('mais')}<span>${esc(r.rotulo)}</span></button>`).join('')
}
function refazerBusca(ctx) {
  const el = $('#bv-q-' + ctx)?.closest('.bv'); if (!el) return
  el.outerHTML = buscaVinculoHtml(ctx); digitarBusca(ctx, BV[ctx].q)
}
let tBusca = null
function digitarBusca(ctx, q) {
  const b = BV[ctx]; b.q = q; clearTimeout(tBusca)
  if (q.trim().length < 2) { b.res = []; const r = $('#bv-res-' + ctx); if (r) r.innerHTML = ''; return }
  tBusca = setTimeout(async () => {
    b.carregando = true; const r = $('#bv-res-' + ctx); if (r) r.innerHTML = resultadosHtml(ctx)
    const vez = b.vez = (b.vez || 0) + 1
    try { const d = await api('GET', `/vinculos/busca?tipo=${b.tipo}&q=${encodeURIComponent(q.trim())}`); if (vez === b.vez) b.res = d.resultados }
    catch (e) { b.res = []; toast(e.message, true) }
    b.carregando = false
    const r2 = $('#bv-res-' + ctx); if (r2) r2.innerHTML = resultadosHtml(ctx)
  }, 300)
}
async function escolherVinculo(ctx, k) {
  const b = BV[ctx], r = b.res[k]; if (!r) return
  b.q = ''; b.res = []; b.aberto = false
  if (ctx === 'nv') {
    if (!NV.vinculos.some(x => x.tipo === b.tipo && x.id === r.id)) {
      const l = { tipo: b.tipo, id: r.id, rotulo: r.rotulo }
      NV.vinculos.push(l)
      if (b.tipo === 'imovel') {
        try { l.dados = (await api('GET', `/vinculos/rotulo?tipo=imovel&id=${r.id}`)).dados; localDoImovel(l.dados) } catch { /* fica só o rótulo */ }
      }
    }
    renderNova()
  } else {
    try { R.v.vinculos.push(await api('POST', `/${R.v.id}/vinculos`, { tipo: b.tipo, id: r.id })); renderFicha(); renderCab() }
    catch (e) { toast(e.message, true) }
  }
}
const vinculoChip = (l, rem) => `<div class="vinc ${l.dados ? 'vinc-imovel' : ''}"><span class="vinc-t">${TIPOS[l.tipo]}</span>${l.dados ? imovelDadosHtml(l.dados) : `<span class="vinc-r">${esc(l.rotulo)}</span>`}${rem ? `<button class="ib" title="Desligar" onclick="${rem}">${ic('x')}</button>` : ''}</div>`
/**
 * OS DADOS DO IMÓVEL ligado (07/12/2026): endereço, inscrição, quadra e lote,
 * bairro e proprietário — lidos na hora do cadastro (dadosImovel no servidor).
 * O proprietário só vem para quem pode vê-lo.
 */
function imovelDadosHtml(d) {
  const qdlt = [d.quadra && 'Qd. ' + d.quadra, d.lote && 'Lt. ' + d.lote].filter(Boolean).join(' · ')
  return `<div class="vinc-dados">
    <b>${esc(d.endereco || 'Endereço não cadastrado')}</b>
    <div class="vinc-lin">${d.inscricao ? `<span><small>Inscrição</small>${esc(d.inscricao)}</span>` : ''}${qdlt ? `<span><small>Quadra e lote</small>${esc(qdlt)}</span>` : ''}${d.bairro ? `<span><small>Bairro</small>${esc(d.bairro)}</span>` : ''}</div>
    ${d.proprietario ? `<div class="vinc-lin"><span><small>Proprietário</small>${esc(d.proprietario)}${d.outros ? ` e mais ${d.outros}` : ''}</span></div>` : ''}</div>`
}
/** O local da vistoria nova vem do endereço do imóvel, se ainda estiver vazio. */
function localDoImovel(d) {
  if (!NV || NV.local.trim() || !d?.endereco) return
  NV.local = d.endereco + (d.bairro ? ' — ' + d.bairro : '')
}

// ══════════════ abas ══════════════
function irAba(a) {
  VG.aba = a
  for (const k of ['vistorias', 'nova', 'modelos']) { $('#aba-' + k).classList.toggle('at', a === k); $('#v-' + k).hidden = a !== k }
  if (a === 'vistorias') carregarVistorias()
  if (a === 'nova') carregarModelos().then(renderNova)
  if (a === 'modelos') carregarModelos().then(() => { if (!VG.M && VG.modelos[0]) abrirModelo(VG.modelos[0].id); else renderMontador() })
}
async function carregarModelos() {
  try { VG.modelos = (await api('GET', '/modelos')).modelos } catch (e) { toast(e.message, true) }
}

// ══════════════ LISTA ══════════════
async function carregarVistorias() {
  const alvo = $('#v-vistorias')
  alvo.innerHTML = '<div class="vazio">Carregando…</div>'
  try { VG.vistorias = (await api('GET', '/')).vistorias } catch (e) { alvo.innerHTML = `<div class="vazio">${esc(e.message)}</div>`; return }
  const novaBt = EU.edita ? `<button class="btn pri" onclick="irAba('nova')">${ic('mais')}Nova vistoria</button>` : ''
  alvo.innerHTML = `<div class="lista-cab"><h1>Vistorias</h1>${novaBt}</div>` + (VG.vistorias.length
    ? `<div class="vist-grade">${VG.vistorias.map(v => `<button class="vist-card" onclick="abrirVistoria(${v.id})">
        <span class="linha"><span class="chip ${v.estado === 'concluida' ? 'vd' : v.estado === 'em_andamento' ? 'am' : 'lar'}">${{ pendente: 'A fazer', em_andamento: 'Em andamento', concluida: 'Concluída' }[v.estado]}</span>${v.conclusao ? `<span class="chip ${{ regular: 'vd', irregular: 'vm' }[v.situacao] || 'am'}">${esc(v.conclusao)}</span>` : ''}
          <span class="chip">${esc(v.modelo)} v${v.versao}</span><span class="chip">${MODULOS[v.modulo] || v.modulo}</span>${v.anexos ? `<span class="chip az">${ic('doc')}${v.anexos}</span>` : ''}${v.minha ? '<span class="chip vd">sua</span>' : ''}</span>
        <code class="num">${esc(v.numero)}</code>
        <b>${esc(nomeV(v))}</b>
        ${v.vinculos.length > (v.local ? 0 : 1) ? `<small>${esc(v.vinculos.slice(v.local ? 0 : 1).map(l => l.rotulo).join(' · '))}</small>` : ''}
        <small>${esc(v.fiscais.join(', ') || '—')} · criada em ${esc(v.criada_em)}</small></button>`).join('')}</div>`
    : `<div class="vazio">Nenhuma vistoria ainda.${EU.edita ? ' Crie a primeira em <b>Nova vistoria</b>.' : ''}</div>`)
}

// ══════════════ NOVA VISTORIA ══════════════
let NV = null
function renderNova() {
  const alvo = $('#v-nova')
  const usaveis = VG.modelos.filter(m => m.ativo && m.vigente)
  if (!usaveis.length) {
    alvo.innerHTML = `<div class="caixa"><div class="vazio">Nenhum modelo publicado.${EU.admin ? ` <button class="btn" onclick="irAba('modelos')">Ir para Modelos</button>` : ' Peça ao administrador.'}</div></div>`
    return
  }
  if (!NV) NV = novaVazia()
  if (!usaveis.some(m => m.id === NV.modelo)) NV.modelo = modeloSugerido(usaveis)
  const m = usaveis.find(x => x.id === NV.modelo), def = m.vigente.definicao
  const agentes = VG.agentes || []
  if (!VG.agentes) carregarAgentes().then(() => { if (VG.aba === 'nova') renderNova() })
  const exige = def.vinculos || []
  // Anexo como linha de lista, no padrão do sistema: o nome, o estado e a ação.
  const slot = (nome, arq, obrig, rem, add) => `<div class="nvf-anexo ${arq ? 'tem' : ''}">
      ${ic('doc')}<div class="info"><b>${esc(nome)}</b><small>${arq ? `${esc(arq.name)} · ${kb(arq.size)}` : obrig === null ? '' : obrig ? 'Obrigatório · nenhum arquivo' : 'Opcional · nenhum arquivo'}</small></div>
      ${arq ? `<button class="ib" title="Remover" onclick="${rem}">${ic('lixo')}</button>` : `<button class="btn sm" onclick="${add}">${ic('mais')}Anexar</button>`}</div>`
  const faltam = def.anexos.filter(a => a.obrig && !NV.anexos[a.id])
  const nEt = def.etapas.length
  const resumoModelo = [nEt ? `${nEt} etapa${nEt > 1 ? 's' : ''}` : 'só itens livres',
    def.local !== 'nao' ? 'localização ao iniciar: ' + LOCAL[def.local].r : null,
    exige.length ? 'exige ' + exige.map(t => TIPOS[t].toLowerCase()).join(' e ') : null].filter(Boolean).join(' · ')
  // NO PADRÃO DO FORMULÁRIO DAS PEÇAS (07/12/2026, "fora do padrão do
  // sistema"): cabeçalho com ícone, "Nº Sem número" e o selo Novo; seções
  // numeradas com filete; campo com o rótulo dentro da caixa; rodapé fixo com
  // o botão principal.
  const outrosAgentes = agentes.filter(a => a.id !== EU.id && !NV.fiscais.includes(a.id))
  alvo.innerHTML = `<div class="nvf">
    <header class="nvf-cab">
      <span class="nvf-ico">${ic('nota')}</span>
      <div class="nvf-cab-t">
        <div class="nvf-l1"><b>Nova vistoria</b><span class="nvf-num"><small>Nº</small><code>Sem número</code></span><span class="nvf-novo">Novo</span></div>
        <div class="nvf-meta"><span><small>Registro</small> agora</span><span><small>Agente</small> ${esc(EU.nome)}</span></div>
      </div>
      ${EMB ? `<button class="ib nvf-x" title="Fechar" onclick="cancelarNova()">${ic('x')}</button>` : ''}
    </header>
    <div class="nvf-corpo">
      ${NV.sinalizacao ? `<div class="instr">${ic('info')}<span>Esta vistoria nasce de uma <b>sinalização</b>: ao concluir, ela fica resolvida.</span></div>` : ''}
      <div class="nvf-sec">Modelo</div>
      <div class="fld"><label for="nv-mod">Modelo da vistoria *</label><select id="nv-mod" onchange="NV.modelo=+this.value;NV.anexos={};renderNova()">
        ${usaveis.map(x => `<option value="${x.id}" ${x.id === NV.modelo ? 'selected' : ''}>${esc(x.nome)}</option>`).join('')}</select></div>
      <p class="nvf-dica">${esc(resumoModelo)}</p>

      <div class="nvf-sec">Imóvel e vínculos${exige.length ? '' : ' <small>opcional</small>'}</div>
      ${NV.vinculos.map((l, k) => vinculoChip(l, `NV.vinculos.splice(${k},1);renderNova()`)).join('')}
      ${campoVinculoHtml('nv', NV.vinculos, exige)}

      <div class="nvf-sec">Local e descrição</div>
      <div class="fld"><label for="nv-local">Local${NV.vinculos.length ? ' (opcional)' : ' *'}</label><input id="nv-local" maxlength="255" placeholder="Rua, número, ponto de referência" value="${esc(NV.local)}" oninput="NV.local=this.value;atualizarCriar()"></div>
      <div class="fld"><label for="nv-desc">Descrição (opcional)</label><textarea id="nv-desc" rows="3" maxlength="4000" placeholder="Motivo da vistoria, o que foi pedido…" oninput="NV.descricao=this.value">${esc(NV.descricao)}</textarea></div>

      <div class="nvf-sec">Fiscais</div>
      <div class="fisc-lista"><span class="fisc">${esc(EU.nome)} <small>você</small></span>
        ${NV.fiscais.map((id, k) => `<span class="fisc">${esc(agentes.find(a => a.id === id)?.nome || '…')}<button class="ib" title="Tirar" onclick="NV.fiscais.splice(${k},1);renderNova()">${ic('x')}</button></span>`).join('')}</div>
      ${outrosAgentes.length ? `<div class="fld"><label for="nv-fisc">Acrescentar fiscal</label><select id="nv-fisc" onchange="if(this.value){NV.fiscais.push(+this.value);renderNova()}">
        <option value="">Escolha…</option>${outrosAgentes.map(a => `<option value="${a.id}">${esc(a.nome)}</option>`).join('')}</select></div>` : ''}

      <div class="nvf-sec">Anexos</div>
      ${def.anexos.map(a => slot(a.nome, NV.anexos[a.id], a.obrig, `delete NV.anexos['${a.id}'];renderNova()`, `escolherPdf('${a.id}')`)).join('')}
      ${NV.extras.map((f, k) => slot(f.name.replace(/\.pdf$/i, ''), f, null, `NV.extras.splice(${k},1);renderNova()`, '')).join('')}
      <div class="nvf-anexo-add"><button class="btn sm" onclick="escolherPdf('extra')">${ic('mais')}${def.anexos.length ? 'Outro PDF' : 'Anexar PDF'}</button><small>PDF de até 30 MB; abre durante o roteiro.</small></div>
    </div>
    <footer class="nvf-pe">
      <span class="falta-lista" id="nv-falta"></span>
      <div class="nvf-pe-bts">
        ${EMB ? `<button class="btn" onclick="cancelarNova()">Cancelar</button>` : ''}
        <button class="btn pri nvf-criar" id="nv-criar" onclick="criarVistoria()">Criar vistoria</button>
      </div>
    </footer>
  </div>`
  NV.faltam = faltam.map(a => a.nome)
  NV.exige = exige
  atualizarCriar()
}
/**
 * O modelo que já vem escolhido: o que tem os vínculos exigidos atendidos
 * pelo que veio do mapa, preferindo o que exige justamente esses (vindo da
 * denúncia, a averiguação de denúncia; vindo do imóvel, um de imóvel).
 */
function modeloSugerido(usaveis) {
  const tem = new Set(NV.vinculos.map(l => l.tipo))
  const nota = m => { const ex = m.vigente.definicao.vinculos || []
    return ex.every(t => tem.has(t)) ? 10 + ex.filter(t => tem.has(t)).length : 0 }
  return usaveis.reduce((a, m) => nota(m) > nota(a) ? m : a, usaveis[0]).id
}

/** A vistoria nova, no módulo em que o usuário está (o mesmo do mapa). */
function novaVazia() {
  return { modelo: null, modulo: window.VG_MODULO || 'obras', local: '', descricao: '', vinculos: [], fiscais: [], anexos: {}, extras: [], sinalizacao: null }
}
// O rascunho da vistoria nova: os campos a cada mudança; os PDFs (pesados) só
// quando a lista deles muda. Volta se a página recarregar no mesmo endereço.
const chaveNova = () => 'nova:' + NV.modulo
let arqsNova = ''
function guardarNova() {
  const { anexos, extras, faltam, exige, ...campos } = NV
  RascunhoVistoria.guardar(EU.id, chaveNova(), { origem: location.search, campos })
  const marca = JSON.stringify([...Object.entries(anexos).map(([k, f]) => k + f.name + f.size), ...extras.map(f => f.name + f.size)])
  if (marca !== arqsNova) { arqsNova = marca; RascunhoVistoria.guardar(EU.id, chaveNova() + ':pdf', { anexos, extras }) }
}
async function restaurarNova() {
  const t = await RascunhoVistoria.ler(EU.id, chaveNova())
  if (!t || t.origem !== location.search) return false
  Object.assign(NV, t.campos, await RascunhoVistoria.ler(EU.id, chaveNova() + ':pdf') || {})
  return true
}
function apagarNova() { clearTimeout(tTela); const k = chaveNova(); RascunhoVistoria.apagar(EU.id, k); RascunhoVistoria.apagar(EU.id, k + ':pdf'); arqsNova = '' }
function cancelarNova() { apagarNova(); NV = null; avisarMapa('fechar') }
function atualizarCriar() {
  const f = [...(NV.faltam || [])]
  for (const t of NV.exige || []) if (!NV.vinculos.some(l => l.tipo === t)) f.unshift(TIPOS[t].toLowerCase())
  if (!NV.vinculos.length && !NV.local.trim()) f.unshift('local ou vínculo')
  $('#nv-falta').innerHTML = f.length ? `${ic('alerta')}Falta: ${esc(f.join(', '))}` : ''
  $('#nv-criar').disabled = f.length > 0
}
let alvoPdf = null
function escolherPdf(alvo) { alvoPdf = alvo; const c = $('#arq-pdf'); c.value = ''; c.click() }
$('#arq-pdf').addEventListener('change', ev => {
  const f = ev.target.files?.[0]; if (!f) return
  if (f.size > 30 * 1048576) { toast('O PDF passa de 30 MB.', true); return }
  if (alvoPdf.startsWith('ficha:')) { anexarNaFicha(alvoPdf.slice(6), f); return }
  if (alvoPdf === 'extra') NV.extras.push(f); else NV.anexos[alvoPdf] = f
  renderNova()
})
async function criarVistoria() {
  const fd = new FormData()
  fd.append('modelo_id', NV.modelo); fd.append('modulo', NV.modulo)
  if (NV.local.trim()) fd.append('local', NV.local.trim())
  if (NV.descricao.trim()) fd.append('descricao', NV.descricao.trim())
  fd.append('vinculos', JSON.stringify(NV.vinculos.map(l => ({ tipo: l.tipo, id: l.id }))))
  if (NV.sinalizacao) fd.append('sinalizacao_id', NV.sinalizacao)
  NV.fiscais.forEach(id => fd.append('fiscais[]', id))
  for (const [k, f] of Object.entries(NV.anexos)) fd.append(`anexos[${k}]`, f)
  NV.extras.forEach(f => fd.append('extras[]', f))
  const fim = cobrir('Enviando os anexos…')
  try {
    const d = await api('POST', '/', fd)
    apagarNova(); NV = null; toast(d.message)
    avisarMapa('mudou')
    if (!EMB) irAba('vistorias')
    abrirVistoria(d.id)
  } catch (e) { toast(e.message, true) } finally { fim() }
}

// ══════════════ MODELOS ══════════════
// A TELA DOS MODELOS (refeita em 27/11/2026, "muito carregada"): duas
// colunas — a lista, só com nome e uma linha cinza; o editor, com duas abas,
// Roteiro (as etapas) e Regras (o resto). Sem selos coloridos nem textos
// explicativos longos: cada regra tem uma linha de dica, no máximo.

/** "v2 · 3 etapas" — o que a lista diz de cada modelo. */
function resumoModelo(m) {
  const d = m.rascunho, n = d?.etapas?.length || 0
  return [m.versao ? 'v' + m.versao : 'sem versão', n ? `${n} etapa${n > 1 ? 's' : ''}` : 'só itens livres'].join(' · ')
}
function renderMontador() {
  if (VG.vendoPareceres) { renderPareceres(); return }
  const lista = $('#lista-modelos')
  $('#mod-titulo').textContent = 'Modelos de ' + (MODULOS[window.VG_MODULO] || 'Obras')
  if (!VG.modelos.length) {
    lista.innerHTML = `<div class="mod-vazio">Nenhum modelo neste módulo.</div>`
    $('#editor').innerHTML = `<div class="vazio">Crie um modelo, ou carregue os exemplos deste módulo para começar.
      <button class="btn" onclick="carregarExemplos()">Carregar exemplos</button></div>`
    return
  }
  lista.innerHTML = VG.modelos.map(m => `<button class="${VG.M?.id === m.id ? 'at' : ''}" onclick="abrirModelo(${m.id})">
    <span class="mod-nome">${esc(m.nome)}${m.alterado ? '<i class="mod-sujo" title="Alterado e não publicado"></i>' : ''}</span>
    <small>${esc(resumoModelo(m))}${m.ativo ? '' : ' · inativo'}</small></button>`).join('')
  if (VG.M) renderEditor()
}
async function carregarExemplos() {
  try { toast((await api('POST', '/modelos/exemplos')).message); await carregarModelos(); abrirModelo(VG.modelos[0].id) } catch (e) { toast(e.message, true) }
}
function abrirModelo(id) {
  VG.vendoPareceres = false
  const m = VG.modelos.find(x => x.id === id)
  VG.M = JSON.parse(JSON.stringify(m)); VG.erros = null
  VG.etAberta = VG.M.rascunho.etapas[0]?.id
  renderMontador()
}
/** Os textos padrão do parecer, no lugar do editor: lista, incluir, alterar e excluir. */
async function abrirPareceres() {
  VG.vendoPareceres = true; VG.M = null; VG.parecerEd = null
  $('#lista-modelos').querySelectorAll('.at').forEach(b => b.classList.remove('at'))
  await carregarPareceres(); renderPareceres()
}
function renderPareceres() {
  const e = VG.parecerEd
  $('#editor').innerHTML = `<div class="cab-mod"><div class="cab-mod-txt"><b class="par-tit">Textos padrão do parecer</b>
      <small>O fiscal escolhe um ao concluir e pode ajustar na vistoria, sem mudar o texto daqui.</small></div>
      ${e ? '' : `<button class="btn pri" onclick="VG.parecerEd={titulo:'',resultado:'',texto:''};renderPareceres()">${ic('mais')}Novo texto</button>`}</div>
    ${e ? `<div class="par-form">
        <label class="campo-f"><span>Título</span><input class="in" maxlength="120" value="${esc(e.titulo)}" placeholder="Ex.: Terreno limpo, sem irregularidade" oninput="VG.parecerEd.titulo=this.value"></label>
        <label class="campo-f"><span>Resultado a que se aplica</span><select class="in" onchange="VG.parecerEd.resultado=this.value"><option value="">Qualquer resultado</option>
          ${[...new Set([...(VG.resultados || []), e.resultado].filter(Boolean))].map(r => `<option ${e.resultado === r ? 'selected' : ''}>${esc(r)}</option>`).join('')}</select></label>
        <label class="campo-f"><span>Texto</span><textarea class="in" rows="8" maxlength="8000" oninput="VG.parecerEd.texto=this.value">${esc(e.texto)}</textarea></label>
        <div class="par-bts"><button class="btn" onclick="VG.parecerEd=null;renderPareceres()">Cancelar</button><button class="btn pri" onclick="salvarParecer()">Salvar</button></div></div>`
      : VG.pareceres.length ? `<div class="par-lista">${VG.pareceres.map(p => `<div class="par-l"><div><b>${esc(p.titulo)}</b><small>${esc(p.resultado || 'Qualquer resultado')}</small><p>${esc(p.texto)}</p></div>
          <button class="btn sm" onclick="VG.parecerEd={...VG.pareceres.find(x=>x.id===${p.id})};renderPareceres()">Alterar</button>
          <button class="ib" title="Excluir" onclick="apagarParecer(${p.id})">${ic('lixo')}</button></div>`).join('')}</div>`
      : '<p class="mod-dica">Nenhum texto cadastrado.</p>'}`
}
async function salvarParecer() {
  const e = VG.parecerEd
  if (!e.titulo.trim() || !e.texto.trim()) { toast('Preencha o título e o texto.', true); return }
  try {
    await api(e.id ? 'PUT' : 'POST', '/pareceres' + (e.id ? '/' + e.id : ''), { titulo: e.titulo.trim(), resultado: e.resultado || null, texto: e.texto.trim() })
    VG.parecerEd = null; await carregarPareceres(); renderPareceres(); toast('Texto salvo.')
  } catch (x) { toast(x.message, true) }
}
async function apagarParecer(id) {
  const p = VG.pareceres.find(x => x.id === id)
  if (!confirm('Excluir o texto "' + p.titulo + '"? As vistorias já concluídas não mudam.')) return
  try { await api('DELETE', '/pareceres/' + id); await carregarPareceres(); renderPareceres() } catch (x) { toast(x.message, true) }
}
async function novoModelo() {
  try {
    const d = await api('POST', '/modelos', { nome: 'Novo modelo' })
    await carregarModelos(); abrirModelo(d.id)
  } catch (e) { toast(e.message, true) }
}
const D = () => VG.M.rascunho

// Grava o rascunho com espera curta: cada tecla não vira uma requisição.
let tSalvar = null, salvando = null
function mexeu() {
  VG.M.alterado = true; atualizarEstado('Salvando…')
  clearTimeout(tSalvar); tSalvar = setTimeout(salvarRascunho, 700)
  const l = VG.modelos.find(x => x.id === VG.M.id); if (l) { l.rascunho = D(); l.nome = VG.M.nome; l.ativo = VG.M.ativo }
}
async function salvarRascunho() {
  clearTimeout(tSalvar)
  const m = VG.M
  salvando = api('PUT', '/modelos/' + m.id, { nome: m.nome || 'Sem nome', ativo: m.ativo, rascunho: m.rascunho })
  try { await salvando; atualizarEstado() } catch (e) { atualizarEstado(); toast(e.message, true) } finally { salvando = null }
}
function atualizarEstado(txt) {
  const e = $('#estado-mod'); if (!e) return
  const s = VG.M.alterado
  e.className = 'estado' + (s ? ' sujo' : '')
  e.innerHTML = txt ? txt : s ? `${ic('alerta')}Rascunho salvo · não publicado` : `${ic('ok')}Publicado · versão ${VG.M.versao}`
  $('#bt-publicar').disabled = !s
}
async function publicar() {
  await salvarRascunho()
  try {
    const d = await api('POST', '/modelos/' + VG.M.id + '/publicar')
    toast(d.message); VG.erros = null
    await carregarModelos(); abrirModelo(VG.M.id)
  } catch (e) { VG.erros = e.lista?.length ? e.lista : [e.message]; renderEditor() }
}

function renderEditor() {
  const m = VG.M, d = D(), aba = VG.abaMod || 'roteiro'
  const nItens = d.etapas.reduce((s, e) => s + e.itens.length, 0)
  const nFotos = d.etapas.reduce((s, e) => s + (e.foto === 'obrigatoria' ? e.foto_min : 0), 0)
  const resumo = [`${d.etapas.length} etapa${d.etapas.length === 1 ? '' : 's'}`, `${nItens} ite${nItens === 1 ? 'm' : 'ns'}`,
    nFotos ? `${nFotos} foto${nFotos > 1 ? 's' : ''} mínima${nFotos > 1 ? 's' : ''}` : null].filter(Boolean).join(' · ')
  $('#editor').innerHTML = `
    <div class="cab-mod">
      <div class="cab-mod-txt">
        <input class="nome" id="nome-mod" maxlength="120" value="${esc(m.nome)}" oninput="VG.M.nome=this.value;mexeu()" aria-label="Nome do modelo">
        <small>${esc(resumo)}</small>
      </div>
      <span class="estado" id="estado-mod"></span>
      <button class="btn pri" id="bt-publicar" onclick="publicar()">Publicar</button>
    </div>
    <nav class="mod-abas" role="tablist">
      <button class="${aba === 'roteiro' ? 'at' : ''}" onclick="VG.abaMod='roteiro';renderEditor()">Roteiro</button>
      <button class="${aba === 'regras' ? 'at' : ''}" onclick="VG.abaMod='regras';renderEditor()">Regras</button>
    </nav>
    ${VG.erros ? `<div class="erros"><b>Não foi possível publicar:</b><ul>${VG.erros.map(x => `<li>${esc(x)}</li>`).join('')}</ul></div>` : ''}
    ${aba === 'roteiro' ? roteiroHtml() : regrasHtml()}`
  atualizarEstado()
}
function roteiroHtml() {
  const d = D()
  return `<div class="etapas">${d.etapas.length ? d.etapas.map(etapaHtml).join('')
      : `<p class="mod-dica">Sem etapas, o fiscal registra só itens livres (assunto, fotos e observação).</p>`}</div>
    <div class="mod-pe"><button class="btn" onclick="addEtapa()">${ic('mais')}Adicionar etapa</button></div>`
}
/** Uma regra: rótulo à esquerda, o controle à direita (empilha no celular). */
const regraL = (rot, dica, ctrl) => `<div class="regra-l"><div class="regra-rot"><b>${rot}</b>${dica ? `<small>${dica}</small>` : ''}</div><div class="regra-ctrl">${ctrl}</div></div>`
function regrasHtml() {
  const d = D(), vinc = d.vinculos || []
  return `<div class="regras-l">
    ${regraL('Ligar a', 'O que a vistoria precisa ter para ser criada. Nada marcado: basta o local.',
      `<div class="pilulas">${Object.entries(TIPOS).map(([k, t]) => `<button class="pil ${vinc.includes(k) ? 'on' : ''}" onclick="alternarVinculo('${k}')">${t}</button>`).join('')}</div>`)}
    ${regraL('Localização ao iniciar', LOCAL[d.local].d,
      `<select class="in" id="sel-local" onchange="D().local=this.value;mexeu();renderEditor()">
        ${Object.entries(LOCAL).map(([k, v]) => `<option value="${k}" ${d.local === k ? 'selected' : ''}>${v.r}</option>`).join('')}</select>`)}
    ${regraL('Foto no "não confere"', 'A descrição é sempre pedida; a foto, só se marcar.',
      `<label class="tog"><input type="checkbox" id="tg-nf" ${d.nao_foto ? 'checked' : ''} onchange="D().nao_foto=this.checked;mexeu()">Exigir foto</label>`)}
    ${regraL('Anexos pedidos', 'PDFs juntados ao criar a vistoria.',
      `<div class="anexos-l">${d.anexos.map(a => `<div class="anexo-esp">
          <input class="in" id="ae-${a.id}" maxlength="160" value="${esc(a.nome)}" oninput="D().anexos.find(x=>x.id==='${a.id}').nome=this.value;mexeu()" aria-label="Nome do anexo">
          <label><input type="checkbox" id="ao-${a.id}" ${a.obrig ? 'checked' : ''} onchange="D().anexos.find(x=>x.id==='${a.id}').obrig=this.checked;mexeu()">Obrigatório</label>
          <button class="ib" title="Remover" onclick="tirarAnexo('${a.id}')">${ic('lixo')}</button></div>`).join('')}
        <div><button class="btn sm" onclick="D().anexos.push({id:novoId('a'),nome:'Novo anexo',obrig:false});mexeu();renderEditor()">${ic('mais')}Anexo</button></div></div>`)}
    ${regraL('Conclusões', 'As respostas possíveis no fim da vistoria.',
      `<div class="pilulas">${d.conclusoes.map((c, k) => `<span class="pil on fixa">${esc(c)}<button title="Tirar" onclick="D().conclusoes.splice(${k},1);mexeu();renderEditor()">${ic('x')}</button></span>`).join('')}
        <input class="in pil-in" id="concl-nova" maxlength="120" placeholder="+ conclusão" onkeydown="if(event.key==='Enter'){novaConclusao(this.value)}" onblur="if(this.value.trim())novaConclusao(this.value)"></div>`)}
    ${regraL('Modelo ativo', 'Inativo não aparece para criar vistoria.',
      `<label class="tog"><input type="checkbox" id="tg-ativo" ${VG.M.ativo ? 'checked' : ''} onchange="VG.M.ativo=this.checked;mexeu()">Ativo</label>`)}
  </div>`
}
function alternarVinculo(k) {
  const v = new Set(D().vinculos || []); v.has(k) ? v.delete(k) : v.add(k)
  D().vinculos = Object.keys(TIPOS).filter(x => v.has(x)); mexeu(); renderEditor()
}
function novaConclusao(t) {
  t = t.trim(); if (!t) return
  if (!D().conclusoes.includes(t)) D().conclusoes.push(t)
  mexeu(); renderEditor(); $('#concl-nova')?.focus()
}
const nomeAnexo = id => D().anexos.find(a => a.id === id)?.nome
function chipsEtapa(e) {
  const n = e.itens.length
  return `<span class="et-resumo">${[`${n} ite${n === 1 ? 'm' : 'ns'}`,
    e.foto === 'obrigatoria' ? `${e.foto_min} foto${e.foto_min > 1 ? 's' : ''}` : e.foto === 'opcional' ? 'foto opcional' : null,
    nomeAnexo(e.anexo) ? 'consulta anexo' : null].filter(Boolean).join(' · ')}</span>`
}
function etapaHtml(e, n) {
  const ab = e.id === VG.etAberta
  return `<div class="et ${ab ? 'aberta' : ''}">
    <div class="et-cab" onclick="VG.etAberta=VG.etAberta==='${e.id}'?null:'${e.id}';renderEditor()">
      <span class="et-num">${n + 1}</span>
      <span class="et-tit" id="tit-${e.id}">${esc(e.titulo) || '<i>Sem título</i>'}</span>
      <span class="et-chips" id="chips-${e.id}">${chipsEtapa(e)}</span>${ic(ab ? 'cima' : 'baixo')}
    </div>${ab ? etapaCorpo(e, n) : ''}</div>`
}
function etapaCorpo(e, n) {
  const an = D().anexos
  return `<div class="et-corpo">
    <div class="grade2">
      <label class="campo-f"><span>Título da etapa</span><input class="in" id="t-${e.id}" maxlength="160" value="${esc(e.titulo)}" oninput="setE('${e.id}','titulo',this.value)"></label>
      <label class="campo-f"><span>Anexo para consultar</span>
        <select class="in" id="an-${e.id}" onchange="setE('${e.id}','anexo',this.value,true)" ${an.length ? '' : 'disabled'}>
          <option value="">${an.length ? 'Nenhum' : 'O modelo não pede anexos'}</option>
          ${an.map(a => `<option value="${a.id}" ${e.anexo === a.id ? 'selected' : ''}>${esc(a.nome)}</option>`).join('')}</select></label>
    </div>
    <label class="campo-f"><span>Instrução para o fiscal (opcional)</span><input class="in" id="ins-${e.id}" maxlength="500" value="${esc(e.instrucao)}" oninput="setE('${e.id}','instrucao',this.value)"></label>
    <div class="campo-f"><span>Fotos da etapa</span>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <div class="seg">${[['nao', 'Sem foto'], ['opcional', 'Opcional'], ['obrigatoria', 'Obrigatória']].map(([v, t]) =>
          `<button class="${e.foto === v ? 'on' : ''}" onclick="setE('${e.id}','foto','${v}',true)">${t}</button>`).join('')}</div>
        ${e.foto === 'obrigatoria' ? `<label style="display:flex;gap:6px;align-items:center;font-size:13px">mínimo
          <input class="in" id="fm-${e.id}" type="number" min="1" max="20" value="${e.foto_min}" style="width:64px" onchange="setE('${e.id}','foto_min',Math.min(20,Math.max(1,+this.value||1)),true)"></label>` : ''}
        ${e.foto !== 'nao' ? `<input class="in" id="fd-${e.id}" maxlength="160" style="flex:1;min-width:160px" placeholder="O que fotografar" value="${esc(e.foto_dica)}" oninput="setE('${e.id}','foto_dica',this.value)">` : ''}
      </div></div>
    <div class="campo-f"><span>O que conferir</span>
      <div class="itens-s">${e.itens.map(it => itemEditorHtml(e, it)).join('')}</div>
      <div><button class="btn sm" onclick="addItem('${e.id}')">${ic('mais')}Item</button></div></div>
    <div class="et-acoes"><span style="display:flex;gap:6px">
        <button class="btn sm" ${n === 0 ? 'disabled' : ''} onclick="moverE('${e.id}',-1)">${ic('cima')}Subir</button>
        <button class="btn sm" ${n === D().etapas.length - 1 ? 'disabled' : ''} onclick="moverE('${e.id}',1)">${ic('baixo')}Descer</button></span>
      <button class="btn sm perigo" onclick="tirarE('${e.id}')">${ic('lixo')}Excluir etapa</button></div>
  </div>`
}
/** Um item no editor: texto, tipo e o que cada tipo pede. */
function itemEditorHtml(e, it) {
  const t = tipoI(it), q = `'${e.id}','${it.id}'`
  let extra = ''
  if (t === 'numero') extra = `<div class="it-s-extra">
      <label class="mini">Unidade <input class="in" id="iu-${it.id}" maxlength="12" style="width:70px" value="${esc(it.unidade || '')}" placeholder="m²" oninput="setI(${q},'unidade',this.value)"></label>
      <label><input type="checkbox" id="im-${it.id}" ${it.metodo ? 'checked' : ''} onchange="setI(${q},'metodo',this.checked)">Perguntar como foi medido</label>
      <label title="O valor deste item é a área usada no cálculo da multa por m²"><input type="checkbox" id="ia-${it.id}" ${it.papel === 'area' ? 'checked' : ''} onchange="marcarArea(${q},this.checked)">Área da multa</label></div>`
  if (t === 'opcoes') extra = `<div class="it-s-extra"><input class="in" id="iop-${it.id}" style="flex:1" maxlength="1200" placeholder="Opções separadas por ponto e vírgula"
      value="${esc((it.opcoes || []).join('; '))}" onchange="setI(${q},'opcoes',this.value.split(';').map(s=>s.trim()).filter(Boolean))"></div>`
  return `<div class="it-s-bloco"><div class="it-s">
      <input class="in" id="ir-${it.id}" maxlength="200" value="${esc(it.rotulo)}" placeholder="Ex.: Recuos" oninput="setI(${q},'rotulo',this.value)" aria-label="Item">
      <select class="in it-tipo" id="it-${it.id}" aria-label="Tipo do item" onchange="setI(${q},'tipo',this.value);renderEditor()">
        ${Object.entries(TIPOS_ITEM).map(([k, n]) => `<option value="${k}" ${t === k ? 'selected' : ''}>${n}</option>`).join('')}</select>
      <label><input type="checkbox" id="io-${it.id}" ${it.obrig ? 'checked' : ''} onchange="setI(${q},'obrig',this.checked)">Obrigatório</label>
      <button class="ib" title="Remover" onclick="tirarI(${q})">${ic('lixo')}</button></div>${extra}</div>`
}
/** Uma área da multa por modelo: marcar uma desmarca as outras. */
function marcarArea(eid, iid, on) {
  D().etapas.forEach(e => e.itens.forEach(i => { if (i.papel === 'area') i.papel = '' }))
  if (on) acharE(eid).itens.find(i => i.id === iid).papel = 'area'
  mexeu(); renderEditor()
}
const acharE = id => D().etapas.find(e => e.id === id)
function setE(id, k, v, re) { const e = acharE(id); e[k] = v; mexeu(); if (re) renderEditor(); else { if (k === 'titulo') $('#tit-' + id).textContent = v; $('#chips-' + id).innerHTML = chipsEtapa(e) } }
function setI(eid, iid, k, v) { const e = acharE(eid); e.itens.find(i => i.id === iid)[k] = v; mexeu(); $('#chips-' + eid).innerHTML = chipsEtapa(e) }
function addItem(eid) { const it = { id: novoId('i'), rotulo: '', obrig: true }; acharE(eid).itens.push(it); mexeu(); renderEditor(); $('#ir-' + it.id)?.focus() }
function tirarI(eid, iid) { const e = acharE(eid); e.itens = e.itens.filter(i => i.id !== iid); mexeu(); renderEditor() }
function addEtapa() {
  const e = { id: novoId('e'), titulo: 'Nova etapa', instrucao: '', foto: 'opcional', foto_min: 1, foto_dica: '', anexo: '', itens: [{ id: novoId('i'), rotulo: '', obrig: true }] }
  D().etapas.push(e); VG.etAberta = e.id; mexeu(); renderEditor()
}
function moverE(id, d) { const a = D().etapas, i = a.findIndex(e => e.id === id), j = i + d; [a[i], a[j]] = [a[j], a[i]]; mexeu(); renderEditor() }
function tirarE(id) { D().etapas = D().etapas.filter(e => e.id !== id); VG.etAberta = D().etapas[0]?.id; mexeu(); renderEditor() }

function tirarAnexo(id) { D().anexos = D().anexos.filter(a => a.id !== id); D().etapas.forEach(e => { if (e.anexo === id) e.anexo = '' }); mexeu(); renderEditor() }

// ══════════════ EXECUÇÃO ══════════════
let R = null
async function abrirVistoria(id) {
  const fim = cobrir('Abrindo a vistoria…')
  try {
    const v = await api('GET', '/' + id)
    const def = v.definicao
    Object.assign(ART, v.artigos || {})
    const anexos = v.arquivos.filter(a => a.papel === 'anexo')
    R = { v, def, i: 0, max: 0, resp: Array.isArray(v.respostas) ? {} : (v.respostas || {}), gps: v.gps, mapa: v.mapa,
      conclusao: v.conclusao || '', novoLivre: null, enviando: 0, rapida: !!v.rapida, lembrete: { dias: 0, data: '', motivo: '' },
      pdf: { modo: 'mini', anexo: anexos[0]?.id, pag: {}, zoom: 1, x: 16, y: 90, sugerido: '' } }
    R.respServ = JSON.stringify(R.resp); R.fotosPend = []
    if (v.estado === 'concluida') R.fase = 'fim'
    else if (v.iniciada_em) { R.max = def.etapas.length; if (def.etapas.length && !v.rapida) { R.fase = 'etapa'; entrarEtapa() } else R.fase = 'final' }
    else R.fase = 'portao'
    $('#exec').hidden = false; document.body.style.overflow = 'hidden'
    // No mapa (janela embutida), o "voltar de onde parou" guarda qual vistoria está aberta (retorno.js).
    if (EMB) { try { window.parent.Retorno?.vistoria(id) } catch { /* outra origem: sem retorno */ } }
    const voltou = await restaurarTela()
    renderExec()
    if (voltou) avisoRascunho(descartarTela)
    await retomarFotos()
  } catch (e) { toast(e.message, true) } finally { fim() }
}
async function fecharVistoria() {
  await gravarRespostas()
  await guardarTela(true)
  $('#ficha')?.remove()
  R = null; mapaMarcar = null
  $('#exec').hidden = true; document.body.style.overflow = ''
  $('#pdf-slot').innerHTML = ''; $('#pdf-slot').dataset.chave = ''; PV?.ro?.disconnect(); PV = null
  if (EMB) { avisarMapa('fechar'); return }
  carregarVistorias()
}
// Redimensionar: o trilho das etapas aparece ou some conforme a largura.
window.addEventListener('resize', () => {
  if (!R || $('#exec').hidden) return
  renderTrilho()
  pdfAjusteAdiado()   // reserva do observador da área do PDF
})
let tAjustePdf = null
function pdfAjusteAdiado() { clearTimeout(tAjustePdf); tAjustePdf = setTimeout(pdfReencaixar, 150) }

function renderExec() { renderCab(); renderCorpo(); renderRodape(); renderTrilho(); renderPdf() }
const etapa = () => R.def.etapas[R.i]
const anexosV = () => R.v.arquivos.filter(a => a.papel === 'anexo')
const fotosEtapa = eid => R.v.arquivos.filter(a => a.papel === 'foto' && a.etapa === eid && !a.item && !a.livre_id)
const fotoItem = iid => R.v.arquivos.find(a => a.papel === 'foto' && a.item === iid)
const fotosLivre = lid => R.v.arquivos.filter(a => a.papel === 'foto' && a.livre_id === lid)
const podeEditar = () => EU.edita && R.v.relacionado
/** Só quem acrescentou remove; o que é anterior à conclusão não sai mais. */
const removivel = x => podeEditar() && x.meu && (R.v.estado !== 'concluida' || x.depois)

function pendencias(et) {
  const f = []
  et.itens.forEach(it => f.push(...pendItem(it)))
  const nf = fotosEtapa(et.id).length
  if (et.foto === 'obrigatoria' && nf < et.foto_min) f.push(`${et.foto_min - nf} foto${et.foto_min - nf > 1 ? 's' : ''} da etapa`)
  return f
}
/** O que falta num item — a mesma regra de VgItem::pendencias (servidor). */
function pendItem(it) {
  const r = R.resp[it.id] || {}, t = tipoI(it), f = []
  const tem = r.v !== null && r.v !== undefined && r.v !== ''
  if (it.obrig && !tem) f.push(it.rotulo)
  if (t === 'confere' && r.v === 'nao') {
    if (!r.obs?.trim()) f.push('descrição: ' + it.rotulo)
    if (R.def.nao_foto && !fotoItem(it.id)) f.push('foto: ' + it.rotulo)
    if (r.exig?.trim() && !r.prazo) f.push('prazo da exigência: ' + it.rotulo)
  }
  if (t === 'numero' && tem && it.metodo && !r.m) f.push('como foi medido: ' + it.rotulo)
  return f
}
const nNao = et => et.itens.filter(it => tipoI(it) === 'confere' && R.resp[it.id]?.v === 'nao').length
function estadoEtapa(k) {
  if (k === R.i && R.fase === 'etapa') return 'at'
  if (k >= R.max && !['final', 'fim', 'complemento'].includes(R.fase)) return ''
  const et = R.def.etapas[k]; if (pendencias(et).length) return ''
  return nNao(et) ? 'dv' : 'ok'
}

function renderCab() {
  const v = R.v, def = R.def
  // Só a Ficha (07/12/2026): os anexos abrem pela Ficha, pelo "Consulte" da
  // etapa e pelo botão flutuante — o botão próprio no cabeçalho sobrava, e no
  // iPhone apertava o imóvel. No celular a Ficha é só o ícone.
  const pdfBt = `<button class="btn-pdf cab-ficha" onclick="abrirFicha()" title="Ficha da vistoria">${ic('nota')}<span>Ficha</span></button>`
  // O cabeçalho fino diz DE QUAL vistoria se trata; o título da etapa, grande,
  // fica no topo do conteúdo (tituloFase) — antes os dois disputavam a linha.
  const sub = `${v.numero} · ${v.modelo}`, tit = nomeV(v)
  const prog = ['portao', 'fim', 'complemento'].includes(R.fase) || !def.etapas.length ? '' :
    `<div class="prog">${def.etapas.map((_, k) => `<i class="${estadoEtapa(k)}"></i>`).join('')}<i class="${R.fase === 'final' ? 'at' : ''}"></i></div>`
  // Fechar fica à direita, como em todas as janelas do sistema (13/12/2026);
  // só a página avulsa, que volta para a lista, usa a seta à esquerda.
  const volta = EMB ? '' : `<button class="ib" title="Voltar à lista" onclick="fecharVistoria()">${ic('esq')}</button>`
  const fecha = EMB ? `<button class="btn-pdf cab-ficha cab-fechar" onclick="fecharVistoria()" title="Fechar a vistoria" aria-label="Fechar a vistoria">${ic('x')}<span>Fechar</span></button>` : ''
  $('#cab').innerHTML = `<div class="l1">${volta}
    <div class="tt"><small>${esc(sub)}</small><b title="${esc(tit)}">${esc(tit)}</b></div>${pdfBt}${fecha}</div>${prog}`
}
function renderTrilho() {
  const t = $('#trilho'), def = R.def
  t.hidden = R.fase === 'portao' || !def.etapas.length || R.v.rapida
  if (t.hidden) return
  t.innerHTML = `<h4>Roteiro</h4>` + def.etapas.map((e, k) => { const s = estadoEtapa(k)
    return `<button class="${k === R.i && R.fase === 'etapa' ? 'at' : ''}" ${k > R.max || ['fim', 'complemento'].includes(R.fase) ? 'disabled' : ''} onclick="irEtapa(${k})">
      <span class="marca ${s}">${s === 'ok' ? ic('ok') : s === 'dv' ? '!' : k + 1}</span><span>${esc(e.titulo)}</span></button>` }).join('')
    + `<button class="${['final', 'fim', 'complemento'].includes(R.fase) ? 'at' : ''}" ${R.max < def.etapas.length || ['fim', 'complemento'].includes(R.fase) ? 'disabled' : ''} onclick="irFinal()"><span class="marca">${ic('ok')}</span><span>Conclusão</span></button>`
}
/**
 * O TÍTULO DA FASE, no topo do conteúdo (06/12/2026, "título mais expressivo
 * de cada etapa"): o número da etapa em destaque, "Etapa 2 de 4", o nome
 * grande e a instrução do modelo logo abaixo — no lugar da caixinha de aviso.
 * @param {string|number} marca  número da etapa ou ícone
 */
function tituloFase(marca, sobre, titulo, texto, classe = '') {
  return `<header class="fase-tit"><span class="fase-n ${classe}">${marca}</span>
    <div><small>${esc(sobre)}</small><h2>${esc(titulo)}</h2>${texto ? `<p>${esc(texto)}</p>` : ''}</div></header>`
}
function renderCorpo() {
  const c = $('#corpo'), topo = c.scrollTop
  if (mapaMarcar) { mapaMarcar.remove(); mapaMarcar = null }
  c.innerHTML = fotosPendHtml() + (R.fase === 'portao' ? portaoHtml() : R.fase === 'etapa' ? etapaHtmlRun(etapa())
    : R.fase === 'final' ? finalHtml() : R.fase === 'complemento' ? complementoHtml() : fimHtml())
  c.scrollTop = topo
  if (R.fase === 'portao') montarMapaMarcar()
}

// ── abertura: localização ──
const precisaGps = () => ['gps', 'gps_e_mapa'].includes(R.def.local)
const precisaMapa = () => ['mapa', 'gps_e_mapa'].includes(R.def.local)
function localOk() { return { nao: true, gps: !!R.gps, mapa: !!R.mapa, gps_ou_mapa: !!(R.gps || R.mapa), gps_e_mapa: !!(R.gps && R.mapa) }[R.def.local] }
function portaoHtml() {
  const L = R.def.local, temGps = L !== 'nao' && L !== 'mapa', temMapa = L !== 'nao' && L !== 'gps'
  const an = anexosV()
  return `${tituloFase(ic('pin'), 'Antes de começar', 'Abertura da vistoria',
      L === 'nao' ? 'Confira o imóvel e os anexos e inicie.' : 'Registre onde você está. A hora de início fica gravada ao iniciar.')}
    <div class="cartao"><div class="rot">${esc(nomeV(R.v))}</div>
      ${R.v.vinculos.map(l => vinculoChip(l)).join('')}
      <div style="font-size:12.5px;color:var(--tx2)">${an.length ? `${an.length} anexo(s): ${esc(an.map(a => a.nome).join(', '))}` : 'Sem anexos'}</div>
      ${podeEditar() ? '' : `<div class="instr">${ic('info')}<span>Você não está entre os fiscais desta vistoria: pode ver e imprimir, mas não alterar.</span></div>`}</div>
    ${L === 'nao' ? `<div class="instr">${ic('info')}<span>Este modelo não exige localização.</span></div>` : EMB ? localNaJanelaHtml(temGps, temMapa) : `<div class="instr">${ic('pin')}<span><b>${LOCAL[L].r}.</b> ${LOCAL[L].d}</span></div>`}
    ${!EMB && temGps ? `<div class="cartao"><div class="cab-sec"><span>Posição do aparelho</span>${precisaGps() ? '<span class="tag-o">Obrigatório</span>' : ''}</div>
      ${R.gps ? `<div class="loc-ok">${ic('gps')}<div>Posição capturada<small>${R.gps.lat.toFixed(6)}, ${R.gps.lng.toFixed(6)} · ±${R.gps.prec ?? '?'} m</small></div></div>` : ''}
      <button class="btn ${R.gps ? '' : 'pri'}" id="bt-gps" style="justify-content:center;padding:11px" onclick="pegarGps()">${ic('gps')}${R.gps ? 'Capturar de novo' : 'Capturar posição'}</button></div>` : ''}
    ${!EMB && temMapa ? `<div class="cartao"><div class="cab-sec"><span>Toque no mapa onde fica o imóvel</span>${precisaMapa() ? '<span class="tag-o">Obrigatório</span>' : ''}</div>
      <div class="mapa-marcar" id="mapa-marcar"></div>
      ${R.mapa ? `<div class="loc-ok">${ic('pin')}<div>Ponto marcado<small>${R.mapa.lat.toFixed(6)}, ${R.mapa.lng.toFixed(6)}</small></div></div>` : ''}</div>` : ''}
    ${rapidaOpHtml()}`
}
/**
 * A LOCALIZAÇÃO NA JANELA DO MAPA (06/12/2026): informada ao INICIAR, no local
 * — a vistoria pode ser criada antes, no escritório, como demanda. "Marcar no
 * mapa" usa o MAPA DO SISTEMA (com os lotes, a ortofoto e os rótulos): a
 * janela se recolhe, o mapa vai ao imóvel ligado, o fiscal toca o ponto e
 * confirma (vistoria-guiada-ponte.js › marcarPontoDaVistoria).
 */
function localNaJanelaHtml(temGps, temMapa) {
  const exige = { gps: 'a posição do aparelho', mapa: 'o ponto no mapa', gps_ou_mapa: 'a posição ou o ponto no mapa', gps_e_mapa: 'a posição e o ponto no mapa' }[R.def.local]
  return `<div class="cartao"><div class="cab-sec"><span>Localização</span><span class="tag-o">Exige ${exige}</span></div>
    ${R.gps ? `<div class="loc-ok">${ic('gps')}<div>Posição do aparelho<small>${R.gps.lat.toFixed(6)}, ${R.gps.lng.toFixed(6)}${R.gps.prec ? ' · ±' + R.gps.prec + ' m' : ''}</small></div></div>` : ''}
    ${R.mapa ? `<div class="loc-ok">${ic('pin')}<div>Ponto marcado no mapa<small>${R.mapa.lat.toFixed(6)}, ${R.mapa.lng.toFixed(6)}</small></div></div>` : ''}
    <div class="loc-bts">
      ${temGps ? `<button class="btn ${R.gps || (R.def.local === 'gps_ou_mapa' && R.mapa) ? '' : 'pri'}" id="bt-gps" onclick="pegarGps()">${ic('gps')}${R.gps ? 'Capturar de novo' : 'Usar meu GPS'}</button>` : ''}
      ${temMapa ? `<button class="btn ${R.mapa || (temGps && !R.gps) ? '' : 'pri'}" onclick="marcarNoMapaDoSistema()">${ic('mapa')}${R.mapa ? 'Mudar o ponto no mapa' : 'Marcar no mapa'}</button>` : ''}
    </div></div>`
}
function marcarNoMapaDoSistema() {
  avisarMapa('marcar', { lote: R.v.vinculos.find(l => l.tipo === 'imovel')?.ref_id || null, ponto: R.mapa || R.gps || null })
}
// O mapa devolve o ponto marcado (ou a posição do GPS tirada lá).
window.addEventListener('message', async ev => {
  if (ev.origin !== location.origin || ev.data?.vg !== 'ponto' || !R) return
  const d = ev.data
  try {
    if (d.tipo === 'gps') {
      R.gps = { lat: d.lat, lng: d.lng, prec: d.prec ? Math.round(d.prec) : null }
      await api('PUT', `/${R.v.id}/andamento`, { gps_lat: d.lat, gps_lng: d.lng, gps_precisao: R.gps.prec })
    } else {
      R.mapa = { lat: d.lat, lng: d.lng }
      await api('PUT', `/${R.v.id}/andamento`, { mapa_lat: d.lat, mapa_lng: d.lng })
    }
  } catch (e) { toast(e.message, true) }
  renderCorpo(); renderRodape()
})
function pegarGps() {
  const b = $('#bt-gps'); b.disabled = true; b.innerHTML = ic('gps') + 'Procurando satélites…'
  if (!navigator.geolocation) { toast('Este aparelho não informa a posição.', true); renderCorpo(); return }
  navigator.geolocation.getCurrentPosition(async p => {
    R.gps = { lat: p.coords.latitude, lng: p.coords.longitude, prec: Math.round(p.coords.accuracy) }
    try { await api('PUT', `/${R.v.id}/andamento`, { gps_lat: R.gps.lat, gps_lng: R.gps.lng, gps_precisao: R.gps.prec }) } catch (e) { toast(e.message, true) }
    renderCorpo(); renderRodape()
  }, e => {
    toast(e.code === 1 ? 'A permissão de localização foi negada. Libere nas configurações do navegador.' : 'Não foi possível obter a posição. Tente de novo em área aberta.', true)
    renderCorpo()
  }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 })
}
let mapaMarcar = null
function montarMapaMarcar() {
  const el = $('#mapa-marcar'); if (!el || !window.L) return
  const centro = R.mapa || R.gps || { lat: -15.5598, lng: -54.2967 }
  mapaMarcar = L.map(el, { zoomControl: true, attributionControl: false }).setView([centro.lat, centro.lng], R.mapa || R.gps ? 18 : 14)
  L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 17 }).addTo(mapaMarcar)
  L.tileLayer('https://{s}.basemaps.cartocdn.com/light_only_labels/{z}/{x}/{y}{r}.png', { subdomains: 'abcd', maxZoom: 20 }).addTo(mapaMarcar)
  let marca = R.mapa ? L.marker([R.mapa.lat, R.mapa.lng]).addTo(mapaMarcar) : null
  if (R.gps) L.circle([R.gps.lat, R.gps.lng], { radius: Math.max(R.gps.prec || 10, 5), color: '#1D4ED8', weight: 1, fillOpacity: .15 }).addTo(mapaMarcar)
  mapaMarcar.on('click', async ev => {
    R.mapa = { lat: ev.latlng.lat, lng: ev.latlng.lng }
    if (marca) marca.setLatLng(ev.latlng); else marca = L.marker(ev.latlng).addTo(mapaMarcar)
    try { await api('PUT', `/${R.v.id}/andamento`, { mapa_lat: R.mapa.lat, mapa_lng: R.mapa.lng }) } catch (e) { toast(e.message, true) }
    renderRodape()
    // Só o aviso abaixo do mapa muda: refazer o cartão recriaria o mapa.
    const ok = el.parentElement.querySelector('.loc-ok')
    const html = `<div class="loc-ok">${ic('pin')}<div>Ponto marcado<small>${R.mapa.lat.toFixed(6)}, ${R.mapa.lng.toFixed(6)}</small></div></div>`
    if (ok) ok.outerHTML = html; else el.insertAdjacentHTML('afterend', html)
  })
  setTimeout(() => mapaMarcar?.invalidateSize(), 50)
}
async function iniciar() {
  try {
    const rapida = !!(R.rapida && R.def.etapas.length)
    await api('PUT', `/${R.v.id}/andamento`, { iniciar: true, rapida })
    R.v.estado = 'em_andamento'; R.v.rapida = rapida
    if (rapida) { await itemDaRapida(); irFinal() } else if (R.def.etapas.length) irEtapa(0); else irFinal()
  } catch (e) { toast(e.message, true) }
}

/**
 * VISTORIA RÁPIDA (07/12/2026) — o atalho da ronda de rotina, como na vistoria
 * antiga: o roteiro do modelo fica sem resposta e valem a FOTO, o que o fiscal
 * viu (itens livres) e a conclusão. Obrigá-la a atravessar todas as etapas
 * cobraria mais do que a informação que elas coletam — e o custo disso é o
 * fiscal deixar de registrar. O relatório diz que foi rápida.
 */
function rapidaOpHtml() {
  const n = R.def.etapas.length
  if (!n || !podeEditar()) return ''
  return `<label class="cartao rapida-op ${R.rapida ? 'on' : ''}"><input type="checkbox" ${R.rapida ? 'checked' : ''} onchange="R.rapida=this.checked;renderCorpo();renderRodape()">
    <span><b>Vistoria rápida</b><small>Ronda de rotina: pula o roteiro de ${n} etapa${n > 1 ? 's' : ''} e vai direto às fotos, ao que você viu e à conclusão.</small></span></label>`
}
/** O item que recebe as fotos da rápida: criado ao iniciar, para a câmera abrir no mesmo toque. */
const ROT_RAPIDA = 'Registro fotográfico'
function itemRapida() { return R.v.livres.find(l => l.titulo === ROT_RAPIDA && !l.depois && l.meu) }
async function itemDaRapida() {
  if (itemRapida()) return itemRapida()
  const l = await api('POST', `/${R.v.id}/livres`, { titulo: ROT_RAPIDA, observacao: null, etapa: null })
  R.v.livres.push(l); return l
}
async function fotoRapida() {
  const l = itemRapida()
  if (l) { fotografar({ livre: l.id }); return }
  try { await itemDaRapida(); renderCorpo(); toast('Toque de novo em Fotografar.') } catch (e) { toast(e.message, true) }
}
/** Desiste da rápida e percorre o roteiro (as fotos e os itens já feitos ficam). */
async function fazerRoteiro() {
  try {
    await api('PUT', `/${R.v.id}/andamento`, { rapida: false })
    R.v.rapida = false; R.rapida = false; R.max = 0; irEtapa(0)
  } catch (e) { toast(e.message, true) }
}

/**
 * LEMBRETE DE VOLTAR (07/12/2026), como na vistoria antiga: ao concluir, o
 * fiscal marca quando voltar; vira um lembrete DELE, que aparece no painel
 * ("Para hoje") e na pesquisa do mapa a partir da data. Precisa de lugar:
 * o imóvel ligado ou a localização da vistoria.
 */
const LEMBRETE_OPS = [[0, 'Não'], [15, '15 dias'], [30, '30 dias'], [60, '60 dias'], [90, '90 dias']]
function dataDaqui(dias) { const d = new Date(); d.setDate(d.getDate() + dias); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
function dataLembrete() { const L = R.lembrete; return L.data || (L.dias ? dataDaqui(L.dias) : null) }
function lembreteHtml() {
  if (!podeEditar() || !(R.v.vinculos.some(l => l.tipo === 'imovel') || R.gps || R.mapa)) return ''
  const L = R.lembrete, quando = dataLembrete()
  return `<div class="cartao"><div class="rot"><span>Voltar ao local?</span><span class="tag-o opc">Opcional</span></div>
    <div class="ops livre lem-ops">${LEMBRETE_OPS.map(([d, t]) => `<button class="op ${!L.data && L.dias === d ? 'on' : ''}" onclick="R.lembrete.dias=${d};R.lembrete.data='';renderCorpo()">${t}</button>`).join('')}
      <input type="date" class="in lem-data ${L.data ? 'on' : ''}" aria-label="Outra data" min="${dataDaqui(1)}" value="${L.data}" onchange="R.lembrete.data=this.value;renderCorpo()"></div>
    ${quando ? `<input class="in" maxlength="300" placeholder="O que conferir (ex.: retirada do entulho)" value="${esc(L.motivo)}" oninput="R.lembrete.motivo=this.value">
      <div class="lem-dica">${ic('info')}<span>Lembrete só seu: aparece no painel, em “Para hoje”, a partir de ${quando.split('-').reverse().join('/')}.</span></div>` : ''}</div>`
}

// ── etapa ──
function fotosHtml(lista, apagavel) {
  return lista.map(f => `<div class="foto"><img src="${f.url}" alt="" loading="lazy" onclick="verFoto(${f.id},'${lista.map(x => x.id).join(',')}')">
    ${apagavel(f) && removivel(f) ? `<button title="Remover" onclick="apagarFoto(${f.id})">${ic('x')}</button>` : ''}</div>`).join('')
}
function etapaHtmlRun(et) {
  const fotos = fotosEtapa(et.id), faltaFoto = et.foto === 'obrigatoria' && fotos.length < et.foto_min
  const an = anexosV().find(a => a.anexo === et.anexo)
  const consultar = an ? `<div class="consultar">${ic('doc')}<span>Consulte: <b>${esc(an.nome)}</b></span><button class="btn sm" onclick="abrirPdf(${an.id})">Abrir</button></div>`
    : et.anexo ? `<div class="instr">${ic('info')}<span>O modelo sugere consultar um anexo que não foi juntado a esta vistoria.</span></div>` : ''
  const semResp = et.itens.filter(it => tipoI(it) === 'confere' && !R.resp[it.id]?.v).length
  const todos = podeEditar() && et.itens.filter(it => tipoI(it) === 'confere').length > 1 && semResp
    ? `<button class="itens-todos" onclick="marcarConfere()">${ic('ok')}Marcar o resto como confere</button>` : ''
  return `${tituloFase(R.i + 1, `Etapa ${R.i + 1} de ${R.def.etapas.length}`, et.titulo, et.instrucao)}${consultar}
    ${et.itens.length ? `<div class="cartao"><div class="itens-cab"><span class="cab-sec">Itens</span>${todos}</div>
      <div class="itens-lista">${et.itens.map(itemHtmlRun).join('')}</div></div>` : ''}
    ${et.foto !== 'nao' ? `<div class="cartao ${faltaFoto ? 'falta' : ''}">
      <div class="cab-sec"><span>Fotos${et.foto_dica ? ' · ' + esc(et.foto_dica) : ''}</span><span class="tag-o ${et.foto === 'opcional' ? 'opc' : ''}">${et.foto === 'obrigatoria' ? `${fotos.length}/${et.foto_min} obrigatórias` : 'Opcional'}</span></div>
      <div class="fotos">${fotosHtml(fotos, () => true)}
        ${podeEditar() ? `<button class="add-foto ${faltaFoto ? 'falta' : ''}" ${R.enviando ? 'disabled' : ''} onclick="fotografar({etapa:'${et.id}'})">${ic('camera')}${R.enviando ? 'Enviando…' : 'Fotografar'}</button>` : ''}</div></div>` : ''}
    ${livresHtml(et.id)}`
}
/**
 * O ITEM EM UMA LINHA (07/12/2026, aprovado no protótipo, opção A): a
 * pergunta à esquerda e três marcadores pequenos à direita — ✓ confere,
 * ✗ não confere, N/A não se aplica —, todos os itens da etapa num cartão só.
 * Antes cada item era um cartão com três botões da largura da tela. O "não
 * confere" abre logo abaixo a descrição e a foto do problema; enquadramento
 * e exigência ficam atrás de um toque, e abertos quando já têm conteúdo.
 * Escolhas, número, data e texto seguem o mesmo cartão, em chips menores.
 */
/**
 * Uma escolha entre várias. No computador e no tablet, os botões de sempre; no
 * celular, quando há quatro opções ou mais, uma caixa de seleção: seis botões
 * tomavam três linhas da tela (13/12/2026). Com até três, o botão continua,
 * que é um toque só. O CSS decide qual dos dois aparece.
 * @param {Array<[string,string]>} pares [valor, texto]
 * @param {string} acao o que fazer, com ESC no lugar do valor escolhido
 */
function escolhaHtml(pares, atual, dis, rotulo, acao, vazio = 'Escolha…') {
  const combo = pares.length > 3
  const bts = `<div class="ops livre ${combo ? 'so-largo' : ''}">${pares.map(([v, t]) => `<button class="op ${atual === v ? 'on' : ''}" data-v="${esc(v)}" aria-pressed="${atual === v}" ${dis} onclick="${acao.replace('ESC', "(this.classList.contains('on')?'':this.dataset.v)")}">${esc(t)}</button>`).join('')}</div>`
  return bts + (combo ? `<select class="in so-cel ${atual ? '' : 'vazia'}" aria-label="${esc(rotulo)}" ${dis} onchange="${acao.replace('ESC', 'this.value')}"><option value="">${vazio}</option>${pares.map(([v, t]) => `<option value="${esc(v)}" ${atual === v ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select>` : '')
}
const ITEM_ABRE = {}   // { [item]: { art, exig } } — o que o fiscal abriu no "não confere"
function itemHtmlRun(it) {
  const r = R.resp[it.id] || {}, f = fotoItem(it.id), t = tipoI(it), ed = podeEditar(), q = `'${it.id}'`
  const ro = ed ? '' : 'readonly', dis = ed ? '' : 'disabled'
  const tem = r.v !== null && r.v !== undefined && r.v !== ''
  const falta = (it.obrig && !tem) || (t === 'numero' && tem && it.metodo && !r.m)
  const rot = `<div class="rt">${esc(it.rotulo)}${it.papel === 'area' ? '<small title="Usada no cálculo da multa por m²">área da multa</small>' : ''}${it.obrig ? '' : '<small>opcional</small>'}</div>`
  if (t === 'confere') {
    const MARCA = { sim: [ic('ok'), 'Confere'], nao: [ic('x'), 'Não confere'], na: ['N/A', 'Não se aplica'] }
    const mk = `<div class="mk">${RESP.map(([v]) => `<button class="${v} ${r.v === v ? 'on' : ''}" title="${MARCA[v][1]}" aria-label="${MARCA[v][1]}" aria-pressed="${r.v === v}" ${dis} onclick="responder(${q},'${v}')">${MARCA[v][0]}</button>`).join('')}</div>`
    let extra = ''
    if (r.v === 'nao') {
      const ab = ITEM_ABRE[it.id] || {}, verArt = ab.art || (r.art || []).length, verExig = ab.exig || r.exig?.trim() || r.prazo
      const fotoP = R.def.nao_foto ? (f ? `<div class="fotos">${fotosHtml([f], () => true)}</div>` : '') : ''
      const bts = [
        R.def.nao_foto && !f && ed ? `<button class="btn sm ${R.enviando ? '' : 'falta'}" ${R.enviando ? 'disabled' : ''} onclick="fotografar({etapa:'${etapa().id}',item:${q}})">${ic('camera')}Foto do problema</button>` : '',
        !verArt && ed ? `<button class="btn sm" onclick="abrirNoItem(${q},'art')">Artigo</button>` : '',
        !verExig && ed ? `<button class="btn sm" onclick="abrirNoItem(${q},'exig')">Exigência e prazo</button>` : '',
      ].join('')
      extra = `<div class="lin-extra"><textarea class="in" id="ob-${it.id}" rows="2" maxlength="2000" placeholder="O que não confere?" oninput="anotar(${q},'obs',this.value)" ${ro}>${esc(r.obs || '')}</textarea>
        ${fotoP}${bts ? `<div class="lin-acoes">${bts}</div>` : ''}
        ${verArt ? artigosHtml(it, r) : ''}
        ${verExig ? `<div class="exig"><div class="arts-cab">Exigência <small>(opcional)</small></div><textarea class="in" id="ex-${it.id}" rows="2" maxlength="2000" placeholder="O que o responsável deve fazer" oninput="anotar(${q},'exig',this.value)" ${ro}>${esc(r.exig || '')}</textarea>
          <label class="mini">Prazo <input class="in" id="pz-${it.id}" type="number" min="1" max="365" inputmode="numeric" style="width:76px" value="${r.prazo || ''}" ${ro}
            onchange="anotar(${q},'prazo',this.value?Math.min(365,Math.max(1,+this.value)):null);this.value=R.resp[${q}]?.prazo||''"> dias</label></div>` : ''}</div>`
    }
    return `<div class="lin ${falta ? 'falta' : ''}">${rot}${mk}</div>${extra}`
  }
  let campo = ''
  if (t === 'numero') {
    campo = `<div class="val-num"><input class="in" id="nv-${it.id}" inputmode="decimal" placeholder="0,00" value="${esc(fmtNum(r.v))}" ${ro}
        onchange="gravarNum(${q},this)">${it.unidade ? `<span class="un">${esc(it.unidade)}</span>` : ''}</div>`
      + (it.metodo ? escolhaHtml(Object.entries(METODOS), r.m, dis, 'Como a medida foi obtida', `anotar(${q},'m',ESC||null,true)`, 'Como foi medida?') : '')
  } else if (t === 'opcoes') {
    campo = escolhaHtml((it.opcoes || []).map(o => [o, o]), r.v, dis, it.rotulo, `anotar(${q},'v',ESC||null,true)`)
  } else if (t === 'data') {
    campo = `<input class="in" type="date" id="dt-${it.id}" value="${esc(r.v || '')}" ${ro} onchange="anotar(${q},'v',this.value||null,true)">`
  } else {
    campo = `<textarea class="in" id="tx-${it.id}" rows="2" maxlength="2000" ${ro} oninput="anotar(${q},'v',this.value)">${esc(r.v || '')}</textarea>`
  }
  return `<div class="lin col ${falta ? 'falta' : ''}">${rot}${campo}</div>`
}
function abrirNoItem(id, k) { ITEM_ABRE[id] = { ...(ITEM_ABRE[id] || {}), [k]: true }; renderCorpo() }
/** "Marcar o resto como confere": só os itens de confere ainda sem resposta. */
function marcarConfere() {
  etapa().itens.forEach(it => { if (tipoI(it) === 'confere' && !R.resp[it.id]?.v) R.resp[it.id] = { ...(R.resp[it.id] || {}), v: 'sim' } })
  agendarRespostas(); renderCorpo(); renderRodape(); renderTrilho()
}
function responder(id, v) { const r = R.resp[id] || {}; R.resp[id] = { ...r, v: r.v === v ? null : v }; agendarRespostas(); renderCorpo(); renderRodape(); renderTrilho() }
/** Muda um campo da resposta; `refazer` redesenha o item (botões que acendem). */
function anotar(id, k, val, refazer) {
  R.resp[id] = { ...(R.resp[id] || {}), [k]: val }; agendarRespostas()
  if (refazer) { renderCorpo(); renderTrilho() }
  renderRodape()
}
function gravarNum(id, el) {
  const n = lerNum(el.value)
  if (Number.isNaN(n)) { toast('Número inválido. Use, por exemplo, 88,50.', true); el.value = fmtNum(R.resp[id]?.v); return }
  anotar(id, 'v', n, true)
}

// ── artigos citados no "não confere" ──
// A busca é a mesma da vistoria antiga (/api/artigos/busca): procura o
// PROBLEMA, não o número, nas leis do módulo ativo.
const ART = {}            // id → { numero, rotulo, lei, conduta, por_m2 }
const BA = {}             // item → { q, res, carregando }
function artigosHtml(it, r) {
  const b = BA[it.id] || (BA[it.id] = { q: '', res: [] }), ed = podeEditar()
  const chips = (r.art || []).map(id => { const a = ART[id] || { numero: '#' + id }
    return `<span class="art-chip" title="${esc(a.conduta || '')}">${esc(a.numero)}${a.lei ? ` · ${esc(a.lei)}` : ''}${a.por_m2 ? ' · por m²' : ''}
      ${ed ? `<button class="ib" title="Tirar" onclick="tirarArtigo('${it.id}',${id})">${ic('x')}</button>` : ''}</span>` }).join('')
  return `<div class="arts"><div class="arts-cab">Enquadramento <small>(opcional)</small></div>${chips}
    ${ed && (r.art || []).length < 10 ? `<input class="in" id="ba-${it.id}" placeholder="Procurar artigo pelo problema (ex.: recuo, calçada)" value="${esc(b.q)}" autocomplete="off" oninput="buscarArtigo('${it.id}',this.value)">
      <div class="bv-res" id="ba-res-${it.id}">${artResHtml(it.id)}</div>` : ''}</div>`
}
function artResHtml(iid) {
  const b = BA[iid]; if (!b || b.q.trim().length < 2) return ''
  if (b.carregando) return '<div class="bv-nada">Procurando…</div>'
  if (!b.res.length) return '<div class="bv-nada">Nenhum artigo encontrado.</div>'
  return b.res.map((a, k) => `<button onclick="citarArtigo('${iid}',${k})">${ic('mais')}<span><b>${esc(a.numero)}</b>${a.lei ? ` · ${esc(a.lei)}` : ''}${a.conduta ? ` — ${esc(a.conduta)}` : ''}</span></button>`).join('')
}
let tArt = null
function buscarArtigo(iid, q) {
  const b = BA[iid]; b.q = q; clearTimeout(tArt)
  const el = () => $('#ba-res-' + iid)
  if (q.trim().length < 2) { b.res = []; if (el()) el().innerHTML = ''; return }
  tArt = setTimeout(async () => {
    b.carregando = true; if (el()) el().innerHTML = artResHtml(iid)
    const vez = b.vez = (b.vez || 0) + 1
    try {
      const r = await fetch('/api/artigos/busca?q=' + encodeURIComponent(q.trim()), { headers: { Accept: 'application/json' } })
      if (!r.ok) throw new Error('A busca de artigos falhou (' + r.status + ').')
      const d = await r.json(); if (vez === b.vez) b.res = d.artigos || []
    } catch (e) { b.res = []; toast(e.message, true) }
    b.carregando = false; if (el()) el().innerHTML = artResHtml(iid)
  }, 300)
}
function citarArtigo(iid, k) {
  const b = BA[iid], a = b.res[k]; if (!a) return
  ART[a.id] = a
  const r = R.resp[iid] || {}, lista = [...(r.art || [])]
  if (!lista.includes(a.id)) lista.push(a.id)
  b.q = ''; b.res = []
  anotar(iid, 'art', lista, true)
}
function tirarArtigo(iid, id) { anotar(iid, 'art', (R.resp[iid]?.art || []).filter(x => x !== id), true) }

let tResp = null
function agendarRespostas() { clearTimeout(tResp); tResp = setTimeout(gravarRespostas, 600) }
/** Grava o que o servidor ainda não tem. Devolve false se não conseguiu (a cópia fica no aparelho). */
async function gravarRespostas() {
  clearTimeout(tResp); tResp = null
  if (!R || !podeEditar() || R.v.estado === 'concluida') return true
  const r = R, enviadas = JSON.stringify(r.resp)
  if (enviadas === r.respServ) return true
  try { await api('PUT', `/${r.v.id}/andamento`, { respostas: r.resp }); r.respServ = enviadas; return true }
  catch (e) { toast('Resposta guardada só no aparelho: ' + e.message, true); return false }
}
window.addEventListener('online', async () => { if (R && await gravarRespostas()) enviarPendentes() })

// ── o rascunho no aparelho (rascunho-vistoria.js) ──
/** As respostas que o servidor ainda não confirmou, por item. */
function respostasPendentes() {
  const serv = JSON.parse(R.respServ), d = {}
  for (const [k, v] of Object.entries(R.resp)) if (JSON.stringify(v) !== JSON.stringify(serv[k])) d[k] = v
  return d
}
/**
 * Guarda a tela: onde está e o que só existe na memória. Na saída normal
 * (`saindo`), o rascunho some se não sobrou nada por confirmar.
 */
async function guardarTela(saindo, camera) {
  if (!R || !podeEditar()) return
  if (R.fase === 'fim') return RascunhoVistoria.apagar(EU.id, R.v.id)
  const resp = respostasPendentes(), l = R.lembrete, n = R.novoLivre
  const sobra = Object.keys(resp).length || (R.v.estado !== 'concluida' && (R.conclusao || R.parecer?.texto || l.dias || l.data)) || n?.titulo || n?.obs
  if (saindo && !sobra) return RascunhoVistoria.apagar(EU.id, R.v.id)
  return RascunhoVistoria.guardar(EU.id, R.v.id, {
    fase: R.fase, i: R.i, max: R.max, resp, conclusao: R.conclusao, parecer: R.parecer || null, lembrete: { ...l }, novoLivre: n ? { ...n } : null, camera: !!camera,
  })
}
/** Devolve a tela guardada. @returns {Promise<boolean>} se havia rascunho */
async function restaurarTela() {
  if (!podeEditar()) return false
  const t = await RascunhoVistoria.ler(EU.id, R.v.id)
  if (!t) return false
  if (R.v.estado === 'concluida') {
    // Só o item livre do complemento sobrevive à conclusão.
    if (t.fase !== 'complemento' || !t.novoLivre) { RascunhoVistoria.apagar(EU.id, R.v.id); return false }
    R.fase = 'complemento'; R.novoLivre = t.novoLivre
    return true
  }
  Object.assign(R.resp, t.resp || {})
  if (R.v.iniciada_em) {
    if (t.fase === 'etapa' && !R.v.rapida && R.def.etapas[t.i]) { R.fase = 'etapa'; R.i = t.i; entrarEtapa() }
    else if (t.fase === 'final') R.fase = 'final'
  }
  if (R.v.resultados.some(x => x.nome === t.conclusao)) R.conclusao = t.conclusao
  if (t.parecer) R.parecer = t.parecer
  if (t.lembrete) R.lembrete = t.lembrete
  R.novoLivre = t.novoLivre || null
  if (Object.keys(t.resp || {}).length) agendarRespostas()
  // Saiu para a câmera do aparelho e a página foi descartada: essa foto o
  // navegador não devolve. Melhor dizer do que deixar procurar.
  if (t.camera) toast('A câmera do aparelho recarregou a página e a foto não chegou. Use o botão redondo da câmera desta tela.', true)
  return true
}
async function descartarTela() { const id = R.v.id; R = null; await RascunhoVistoria.apagar(EU.id, id); abrirVistoria(id) }
function avisoRascunho(descartar) {
  $('.rasc-aviso')?.remove()
  const d = document.createElement('div'); d.className = 'rasc-aviso'; d.setAttribute('role', 'status')
  d.innerHTML = `${ic('ok')}<span>Rascunho recuperado</span>${descartar ? '<button class="btn sm" data-d>Descartar</button>' : ''}<button class="ib" title="Fechar aviso">${ic('x')}</button>`
  d.onclick = e => { const b = e.target.closest('button'); if (!b) return; d.remove(); if ('d' in b.dataset) descartar() }
  document.body.appendChild(d); setTimeout(() => d.remove(), 12000)
}
// Digitar, escolher e tocar agendam a cópia; sair da página a faz na hora.
let tTela = null
function copiarTela() {
  clearTimeout(tTela); tTela = null
  if (R) guardarTela(); else if (NV && VG.aba === 'nova') guardarNova()
}
for (const ev of ['input', 'change', 'click']) document.addEventListener(ev, () => { clearTimeout(tTela); tTela = setTimeout(copiarTela, 300) })
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') { copiarTela(); gravarRespostas() } })
window.addEventListener('pagehide', copiarTela)
RascunhoVistoria.limparVencidos()

// ── fotos ──
// A foto é guardada no aparelho ANTES de qualquer preparo, e só sai de lá
// quando o servidor a recebe (ou o fiscal a descarta): página recarregada ou
// sinal perdido no meio do caminho não a levam.
async function fotografar(alvo) {
  gravarRespostas(); guardarTela()
  const c = await Camera.abrir({ antesDeSair: () => guardarTela(false, true) })
  if (!R) return
  guardarTela()
  if (!c) return
  const reg = { alvo, blob: c.arquivo, quando: c.quando, pronta: false }
  reg.id = await RascunhoVistoria.guardarFoto(EU.id, R.v.id, reg)
  await prepararEEnviar(reg)
}
/** Borra, carimba e envia. Desistir no "Proteger a foto" descarta a foto. */
async function prepararEEnviar(reg) {
  const r = R
  try {
    const p = await prepararFoto(reg.blob, reg.quando)
    if (!p) { RascunhoVistoria.apagarFoto(reg.id); return }
    reg.blob = await carimbar(p.canvas, p.quando); reg.pronta = true
    const { id, ...dados } = reg
    await RascunhoVistoria.trocarFoto(EU.id, r.v.id, id, dados)
  } catch (e) { RascunhoVistoria.apagarFoto(reg.id); toast(e.message, true); return }
  await subirFoto(r, reg)
}
async function subirFoto(r, reg) {
  const alvo = reg.alvo, atual = () => { if (R === r) { renderCorpo(); renderRodape(); renderTrilho() } }
  r.fotosPend = r.fotosPend.filter(x => x !== reg)
  r.enviando++; atual()
  try {
    const fd = new FormData(); fd.append('arquivo', reg.blob, 'foto.jpg')
    if (alvo.etapa) fd.append('etapa', alvo.etapa)
    if (alvo.item) fd.append('item', alvo.item)
    if (alvo.livre) fd.append('livre_id', alvo.livre)
    const a = await api('POST', `/${r.v.id}/fotos`, fd)
    RascunhoVistoria.apagarFoto(reg.id)
    if (alvo.item) r.v.arquivos = r.v.arquivos.filter(x => x.item !== alvo.item)
    r.v.arquivos.push(a)
  } catch (e) { r.fotosPend.push(reg); toast('Foto guardada no aparelho, ainda não enviada: ' + e.message, true) }
  finally { r.enviando--; atual() }
}
/** Ao reabrir: as fotos já prontas sobem; as que não passaram pelo borrão passam agora. */
async function retomarFotos() {
  if (!podeEditar()) return
  const r = R, lista = await RascunhoVistoria.fotos(EU.id, r.v.id)
  if (!lista?.length || R !== r) return
  avisoRascunho()   // sem "Descartar": cada foto se descarta no preparo ou no aviso de não enviada
  for (const reg of lista) { if (R !== r) return; if (reg.pronta) await subirFoto(r, reg); else await prepararEEnviar(reg) }
}
async function enviarPendentes() { const r = R; for (const reg of [...(r?.fotosPend || [])]) if (R === r) await subirFoto(r, reg) }
function descartarPendentes() {
  if (!confirm('Descartar as fotos que ainda não foram enviadas? Elas serão apagadas deste aparelho.')) return
  R.fotosPend.forEach(x => RascunhoVistoria.apagarFoto(x.id)); R.fotosPend = []; renderCorpo(); renderRodape()
}
function fotosPendHtml() {
  const n = R.fotosPend.length; if (!n || R.enviando) return ''
  return `<div class="cartao falta"><div class="falta-lista">${ic('alerta')}<span>${n} foto${n > 1 ? 's' : ''} no aparelho, ainda não enviada${n > 1 ? 's' : ''}.</span></div>
    <div class="lin-acoes"><button class="btn sm pri" onclick="enviarPendentes()">Enviar agora</button><button class="btn sm" onclick="descartarPendentes()">Descartar</button></div></div>`
}
async function apagarFoto(id) {
  try { await api('DELETE', '/arquivos/' + id); R.v.arquivos = R.v.arquivos.filter(a => a.id !== id); renderCorpo(); renderRodape(); renderTrilho() } catch (e) { toast(e.message, true) }
}
/**
 * A FOTO EM TELA CHEIA. Passa para o lado como os anexos dos documentos
 * (07/12/2026): setas, "2 de 5", o dedo deslizando e as setas do teclado,
 * dentro das fotos do MESMO quadro (a etapa, o item livre). Toque fora fecha.
 * @param {number} id a foto tocada @param {string} ids as fotos do quadro, "1,2,3"
 */
function verFoto(id, ids) {
  const lista = String(ids || id).split(',').map(Number).map(n => R.v.arquivos.find(a => a.id === n)).filter(Boolean)
  if (!lista.length) return
  let i = Math.max(0, lista.findIndex(a => a.id === id))
  const multi = lista.length > 1
  const d = document.createElement('div'); d.className = 'ver-foto'
  d.innerHTML = `<img alt=""><button class="vf-x" title="Fechar">${ic('x')}</button>`
    + (multi ? `<button class="vf-nav vf-ant" title="Anterior">${ic('esq')}</button><button class="vf-nav vf-prox" title="Próxima">${ic('dir')}</button><div class="vf-cont"></div>` : '')
  const img = d.querySelector('img')
  const mostrar = () => { img.src = lista[i].url; if (multi) d.querySelector('.vf-cont').textContent = `${i + 1} de ${lista.length}` }
  const ir = k => { if (multi) { i = (i + k + lista.length) % lista.length; mostrar() } }
  const tecla = e => { if (e.key === 'ArrowLeft') ir(-1); else if (e.key === 'ArrowRight') ir(1); else if (e.key === 'Escape') fechar() }
  const fechar = () => { d.remove(); document.removeEventListener('keydown', tecla) }
  // O dedo: deslizou mais de 50 px na horizontal, passa; senão é toque.
  let x0 = null, y0 = 0, deslizou = false
  d.addEventListener('touchstart', e => { if (e.touches.length === 1) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY } else x0 = null }, { passive: true })
  d.addEventListener('touchend', e => {
    if (x0 == null) return
    const t = e.changedTouches[0], dx = t.clientX - x0, dy = t.clientY - y0
    x0 = null
    if (multi && Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) { deslizou = true; ir(dx < 0 ? 1 : -1) }
  })
  d.onclick = e => {
    if (deslizou) { deslizou = false; return }
    const n = e.target.closest('.vf-nav')
    if (n) { ir(n.classList.contains('vf-ant') ? -1 : 1); return }
    fechar()
  }
  document.addEventListener('keydown', tecla)
  mostrar(); document.body.appendChild(d)
}
/**
 * PROTEGER A FOTO antes de enviar (07/12/2026) — o mesmo borrão dos anexos da
 * peça (borrao-foto.js): os rostos são procurados e borrados sozinhos, NO
 * APARELHO; placas, documentos e o que mais for sensível, o fiscal borra
 * tocando na foto (três tamanhos; Desfazer tira o último). A foto só sai daqui
 * borrada. Devolve { canvas, quando } ou null se ele cancelar.
 *
 * A hora é a da FOTO: `lastModified` é o instante em que a câmera gravou o
 * arquivo (da galeria, quando foi tirada); sem ele, agora.
 */
function prepararFoto(arquivo, quandoFoi) {
  return new Promise((res, rej) => {
    const url = URL.createObjectURL(arquivo), img = new Image()
    img.onerror = () => { URL.revokeObjectURL(url); rej(new Error('Arquivo de imagem inválido.')) }
    img.onload = () => {
      URL.revokeObjectURL(url)
      const s = Math.min(1, 1600 / Math.max(img.width, img.height))
      const w = Math.round(img.width * s), h = Math.round(img.height * s)
      const orig = document.createElement('canvas'); orig.width = w; orig.height = h
      orig.getContext('2d').drawImage(img, 0, 0, w, h)
      const quando = quandoFoi || (arquivo.lastModified ? new Date(arquivo.lastModified) : new Date())
      const borroes = []
      let tamanho = 6, procurando = true, fechada = false

      const d = document.createElement('div'); d.className = 'pf'
      d.innerHTML = `
        <header class="pf-cab"><b>Proteger a foto</b><span class="pf-st"></span></header>
        <div class="pf-palco"><canvas></canvas></div>
        <footer class="pf-pe">
          <div class="pf-tam" role="group" aria-label="Tamanho do borrão">
            <span>Borrão</span>
            <button data-t="4">P</button><button data-t="6" class="at">M</button><button data-t="10">G</button>
          </div>
          <button class="btn" data-a="desfazer" disabled>${ic('volta')}Desfazer</button>
          <span class="pf-esp"></span>
          <button class="btn" data-a="cancelar">Cancelar</button>
          <button class="btn pri" data-a="usar" disabled>${ic('ok')}Usar foto</button>
        </footer>`
      document.body.appendChild(d)
      const cv = d.querySelector('canvas'); cv.width = w; cv.height = h
      const st = d.querySelector('.pf-st'), bDesf = d.querySelector('[data-a=desfazer]'), bUsar = d.querySelector('[data-a=usar]')

      const desenhar = () => {
        const x = cv.getContext('2d'); x.drawImage(orig, 0, 0)
        BorraoFoto.aplicar(cv, borroes)
        bDesf.disabled = !borroes.length
      }
      const status = t => { st.textContent = t }
      const liberar = () => { procurando = false; bUsar.disabled = false }
      const fechar = r => { if (fechada) return; fechada = true; d.remove(); res(r) }

      desenhar()
      status('Procurando rostos…')
      // Sem resposta do reconhecedor em 15 s (sinal fraco no campo), libera
      // assim mesmo: o toque continua valendo.
      const espera = setTimeout(() => { if (procurando) { liberar(); status('O reconhecimento está demorando. Toque nos rostos e no que for sensível para borrar.') } }, 15000)
      BorraoFoto.achar(orig, w, h).then(achados => {
        if (fechada) return
        clearTimeout(espera)
        if (achados === null) status('Reconhecimento de rostos indisponível. Toque nos rostos e no que for sensível para borrar.')
        else if (!achados.length) status('Nenhum rosto encontrado. Toque em placas, documentos ou rostos para borrar.')
        else {
          borroes.unshift(...achados); desenhar()
          status(achados.length === 1 ? '1 rosto borrado. Toque para borrar mais.' : achados.length + ' rostos borrados. Toque para borrar mais.')
        }
        liberar()
      })

      cv.addEventListener('click', ev => {
        const r = cv.getBoundingClientRect()
        borroes.push({ x: (ev.clientX - r.left) * w / r.width, y: (ev.clientY - r.top) * h / r.height, r: Math.min(w, h) * tamanho / 100 })
        desenhar()
      })
      d.querySelector('.pf-tam').addEventListener('click', ev => {
        const b = ev.target.closest('button'); if (!b) return
        tamanho = +b.dataset.t
        d.querySelectorAll('.pf-tam button').forEach(x => x.classList.toggle('at', x === b))
      })
      bDesf.onclick = () => { borroes.pop(); desenhar() }
      d.querySelector('[data-a=cancelar]').onclick = () => { clearTimeout(espera); fechar(null) }
      bUsar.onclick = () => { clearTimeout(espera); fechar({ canvas: cv, quando }) }
    }
    img.src = url
  })
}

/**
 * Grava o CARIMBO na foto já reduzida e borrada — o mesmo dos anexos da peça
 * (carimbo-foto.js, o clean de 07/12/2026): o brasão como marca d'água e, no
 * canto, data e hora da foto, o local e a posição.
 */
async function carimbar(cv, quando) {
  const brasao = await CarimboFoto.brasao(window.VG_BRASAO || null)
  const x = cv.getContext('2d')
  const p = R.gps || R.mapa
  // O vínculo chega como "Qd. 3 · Lt. 10 — JARDIM EUROPA IV" (com ou sem
  // a inscrição na frente); o carimbo clean lê "JARDIM EUROPA IV · Qd 3 Lt 10",
  // como nos anexos da peça. Sem imóvel, o local digitado da vistoria.
  const rotulo = R.v.vinculos.find(l => l.tipo === 'imovel')?.rotulo.replace(/^Inscrição [^·]+·\s*/, '')
  const m = rotulo?.match(/^Qd\.?\s*(\S+)\s*·\s*Lt\.?\s*(\S+)\s*—\s*(.+)$/)
  const imovel = m ? `${m[3].trim()} · Qd ${m[1]} Lt ${m[2]}` : rotulo
  CarimboFoto.desenhar(x, cv.width, cv.height, {
    quando, brasao,
    local: imovel || R.v.local || null,
    pos: p ? { lat: p.lat, lon: p.lng } : null,
  })
  return new Promise((res, rej) => cv.toBlob(b => b ? res(b) : rej(new Error('Não foi possível preparar a foto.')), 'image/jpeg', .8))
}

// ── itens livres ──
function livresHtml(ctx) {
  const todos = ctx === 'fim' || ctx === 'depois'
  // Na conclusão da rápida, o item das fotos já aparece no cartão "Fotos".
  const lista = todos ? R.v.livres.filter(l => !(R.fase === 'final' && R.v.rapida && l === itemRapida())) : R.v.livres.filter(l => l.etapa === ctx)
  const aberto = R.novoLivre?.ctx === ctx
  if (!todos && !lista.length && !aberto)
    return podeEditar() ? `<button class="btn ghost" style="align-self:flex-start" onclick="novoLivre('${ctx}')">${ic('mais')}Item livre nesta etapa</button>` : ''
  const ondeFoi = e => R.def.etapas.find(x => x.id === e)?.titulo
  const travado = l => R.v.estado === 'concluida' && !l.depois
  const itens = lista.map(l => `<div class="livre"><div class="l1"><div><b>${esc(l.titulo)}</b>${l.observacao ? `<p>${esc(l.observacao)}</p>` : ''}
      <div class="meta">${esc(l.autor || '')} · ${esc(l.quando)}${todos && ondeFoi(l.etapa) ? ' · em ' + esc(ondeFoi(l.etapa)) : ''}${l.depois ? ' · acrescentado depois de concluída' : ''}</div></div>
      ${removivel(l) ? `<button class="ib" title="Remover item" onclick="apagarLivre(${l.id})">${ic('lixo')}</button>` : ''}</div>
    <div class="fotos">${fotosHtml(fotosLivre(l.id), () => !travado(l))}
      ${!travado(l) && podeEditar() ? `<button class="add-foto" ${R.enviando ? 'disabled' : ''} onclick="fotografar({livre:${l.id}})">${ic('camera')}Foto</button>` : ''}</div></div>`).join('')
  const form = aberto ? `<div class="cartao">
      <input class="in" id="lv-tit" maxlength="160" placeholder="Assunto (ex.: muro sem reboco na divisa)" value="${esc(R.novoLivre.titulo)}" oninput="R.novoLivre.titulo=this.value">
      <textarea class="in" id="lv-obs" rows="3" maxlength="4000" placeholder="Observação" oninput="R.novoLivre.obs=this.value">${esc(R.novoLivre.obs)}</textarea>
      <div style="font-size:12px;color:var(--tx3)">As fotos entram depois de salvar o item.</div>
      <div style="display:flex;gap:8px;justify-content:flex-end"><button class="btn sm" onclick="R.novoLivre=null;renderCorpo()">Cancelar</button>
        <button class="btn sm pri" onclick="salvarLivre()">Salvar item</button></div></div>` : ''
  return `<div class="cartao"><div class="cab-sec"><span>Itens livres${todos ? '' : ' desta etapa'}</span><span class="tag-o opc">${lista.length}</span></div>
    ${todos && !lista.length && !aberto ? `<div style="font-size:12.5px;color:var(--tx2)">O que você viu e o roteiro não perguntou: assunto, fotos e observação.</div>` : ''}
    ${itens}${form}${aberto || !podeEditar() || R.fase === 'fim' ? '' : `<button class="btn" onclick="novoLivre('${ctx}')">${ic('mais')}Adicionar item livre</button>`}</div>`
}
function novoLivre(ctx) { R.novoLivre = { ctx, titulo: '', obs: '' }; renderCorpo(); $('#lv-tit')?.focus() }
async function salvarLivre() {
  const n = R.novoLivre
  if (!n.titulo.trim()) { toast('Dê um assunto ao item.', true); return }
  try {
    const l = await api('POST', `/${R.v.id}/livres`, { titulo: n.titulo.trim(), observacao: n.obs.trim() || null, etapa: ['fim', 'depois'].includes(n.ctx) ? null : n.ctx })
    R.v.livres.push(l); R.novoLivre = null; renderCorpo()
  } catch (e) { toast(e.message, true) }
}
async function apagarLivre(id) {
  try { await api('DELETE', '/livres/' + id); R.v.livres = R.v.livres.filter(l => l.id !== id); R.v.arquivos = R.v.arquivos.filter(a => a.livre_id !== id); renderCorpo() } catch (e) { toast(e.message, true) }
}

// ── rodapé e navegação ──
function renderRodape() {
  const r = $('#rodape'); let msg = '', bts = ''
  if (R.fase === 'portao') {
    const ok = localOk(), L = R.def.local
    msg = ok ? `<div class="falta-lista ok">${ic('ok')}Pronto. A hora de início fica gravada ao iniciar.</div>`
      : `<div class="falta-lista">${ic('pin')}Falta: ${L === 'gps_e_mapa' ? [!R.gps && 'a posição do aparelho', !R.mapa && 'o ponto no mapa'].filter(Boolean).join(' e ')
        : { gps: 'a posição do aparelho', mapa: 'o ponto no mapa', gps_ou_mapa: 'a posição do aparelho ou o ponto no mapa' }[L]}</div>`
    // "Iniciar depois": a vistoria criada no escritório fica como demanda ("A
    // fazer") e é iniciada no local, com a localização de lá.
    bts = `<button class="btn" onclick="fecharVistoria()">${ic(EMB ? 'x' : 'esq')}${EMB ? 'Iniciar depois' : 'Voltar'}</button><button class="btn pri" ${ok && podeEditar() ? '' : 'disabled'} onclick="iniciar()">${R.rapida && R.def.etapas.length ? 'Iniciar rápida' : 'Iniciar'}${ic('dir')}</button>`
  } else if (R.fase === 'etapa') {
    const p = pendencias(etapa()), ult = R.i === R.def.etapas.length - 1
    msg = p.length ? `<div class="falta-lista">${ic('alerta')}<span>Falta: ${esc(p.slice(0, 3).join(' · '))}${p.length > 3 ? ` e mais ${p.length - 3}` : ''}</span></div>`
      : `<div class="falta-lista ok">${ic('ok')}Etapa completa${nNao(etapa()) ? ` · ${nNao(etapa())} não confere` : ''}</div>`
    bts = `<button class="btn" ${R.i === 0 ? 'disabled' : ''} onclick="irEtapa(${R.i - 1})">${ic('esq')}Voltar</button>
      <button class="btn pri" ${p.length ? 'disabled' : ''} onclick="${ult ? 'irFinal()' : `irEtapa(${R.i + 1})`}">${ult ? 'Conclusão' : 'Próxima'}${ic('dir')}</button>`
  } else if (R.fase === 'final') {
    // Anexo ou vínculo exigido pode ter sido removido pela ficha depois de criada.
    const g = [...R.def.anexos.filter(a => a.obrig && !anexosV().some(x => x.anexo === a.id)).map(a => 'anexo ' + a.nome),
      ...(R.def.vinculos || []).filter(t => !R.v.vinculos.some(l => l.tipo === t)).map(t => 'vínculo com ' + TIPOS[t].toLowerCase())]
    if (R.v.rapida && !R.v.arquivos.some(a => a.papel === 'foto')) g.push('uma foto')
    if (R.fotosPend.length || R.enviando) g.push('enviar as fotos')
    if (!R.conclusao) g.push('escolher a conclusão')
    msg = !g.length ? `<div class="falta-lista ok">${ic('ok')}Pronta para concluir.</div>` : `<div class="falta-lista">${ic('alerta')}Falta: ${esc(g.join(' · '))}</div>`
    bts = R.v.rapida ? `<button class="btn" ${podeEditar() ? '' : 'disabled'} onclick="fazerRoteiro()" title="Desistir da rápida e responder o roteiro">${ic('esq')}Fazer o roteiro</button>`
      : `<button class="btn" ${R.def.etapas.length ? '' : 'disabled'} onclick="irEtapa(${R.def.etapas.length - 1})">${ic('esq')}Voltar</button>`
    bts += `
      <button class="btn pri" ${!g.length && podeEditar() ? '' : 'disabled'} onclick="concluir()">Concluir vistoria</button>`
  } else if (R.fase === 'complemento') {
    bts = `<button class="btn pri" onclick="R.novoLivre=null;R.fase='fim';renderExec()">${ic('ok')}Terminar complemento</button>`
  } else {
    bts = `<button class="btn" onclick="fecharVistoria()">${ic(EMB ? 'x' : 'esq')}${EMB ? 'Fechar' : 'Lista'}</button>`
      + `<button class="btn" onclick="abrirRelatorio()">${ic('doc')}Relatório</button>`
      // A peça nasce no mapa, presa a esta vistoria: artigos citados, área e
      // exigências já vêm preenchidos (DocumentoController::sugestaoGuiada).
      + (EU.lavra ? (EMB ? `<button class="btn" onclick="avisarMapa('doc',{id:${R.v.id}})">${ic('nota')}Notificação ou auto</button>`
        : `<a class="btn" href="/?vg_doc=${R.v.id}">${ic('nota')}Notificação ou auto</a>`) : '')
      + (podeEditar() ?`<button class="btn pri" onclick="R.fase='complemento';renderExec()">${ic('mais')}Complementar</button>` : '')
  }
  r.innerHTML = msg + `<div class="bts">${bts}</div>`
  if (R.fase === 'etapa') renderCab()
}
function entrarEtapa() {
  const an = etapa().anexo && anexosV().find(a => a.anexo === etapa().anexo)
  if (an && R.pdf.anexo !== an.id) { R.pdf.anexo = an.id; R.pdf.sugerido = an.id }
}
async function irEtapa(k) { await gravarRespostas(); R.fase = 'etapa'; R.i = k; R.max = Math.max(R.max, k); R.novoLivre = null; entrarEtapa(); renderExec(); $('#corpo').scrollTop = 0 }
async function irFinal() { await gravarRespostas(); R.fase = 'final'; R.max = R.def.etapas.length; R.novoLivre = null; renderExec(); $('#corpo').scrollTop = 0 }
async function concluir() {
  if (!await gravarRespostas()) return
  try {
    const quando = lembreteHtml() ? dataLembrete() : null
    const d = await api('POST', `/${R.v.id}/concluir`, { conclusao: R.conclusao, parecer: R.parecer?.texto?.trim() || null, lembrar_em: quando, lembrete_motivo: quando ? R.lembrete.motivo.trim() || null : null })
    toast(d.message)
    RascunhoVistoria.apagar(EU.id, R.v.id)
    avisarMapa('mudou')
    R.v = await api('GET', '/' + R.v.id)
    R.fase = 'fim'; R.pdf.modo = 'mini'; renderExec()
  } catch (e) { toast(e.message, true) }
}

// ── resultado e parecer (13/12/2026) ──
// A lista vem do servidor (VgResultado): os do modelo e, em Posturas, os do
// módulo. A cor é a da situação que o resultado significa.
const COR_SIT = { regular: 'r-ok', irregular: 'r-er', em_acompanhamento: 'r-pe', nao_localizado: 'r-pe' }
const ICO_SIT = { regular: 'ok', irregular: 'x', em_acompanhamento: 'alerta', nao_localizado: 'alerta' }
function resultadoHtml() {
  const bt = x => `<button class="op res-op ${COR_SIT[x.situacao]} ${R.conclusao === x.nome ? 'on' : ''}" data-v="${esc(x.nome)}" aria-pressed="${R.conclusao === x.nome}" ${podeEditar() ? '' : 'disabled'} onclick="R.conclusao=this.dataset.v;renderCorpo();renderRodape()">${ic(ICO_SIT[x.situacao])}${esc(x.nome)}</button>`
  const meus = R.v.resultados.filter(x => x.do_modelo), outros = R.v.resultados.filter(x => !x.do_modelo)
  return `<div class="cartao ${R.conclusao ? '' : 'falta'}"><div class="rot"><span>Resultado da vistoria</span></div>
    <div class="ops livre">${meus.map(bt).join('')}</div>
    ${outros.length ? `<div class="mini">Outros resultados</div><div class="ops livre">${outros.map(bt).join('')}</div>` : ''}</div>`
}
/** O texto do parecer: livre, ou partindo de um texto padrão (que não muda). */
function parecerHtml() {
  if (!VG.pareceres) carregarPareceres().then(() => { if (R?.fase === 'final') renderCorpo() })
  const servem = (VG.pareceres || []).filter(p => !p.resultado || p.resultado === R.conclusao)
  return `<div class="cartao"><div class="rot"><span>Parecer</span><span class="tag-o opc">Opcional</span></div>
    ${servem.length && podeEditar() ? `<select class="in" aria-label="Usar um texto padrão" onchange="usarParecer(+this.value);this.value=''"><option value="">Usar um texto padrão…</option>
      ${servem.map(p => `<option value="${p.id}">${esc(p.titulo)}${p.resultado ? ' · ' + esc(p.resultado) : ''}</option>`).join('')}</select>` : ''}
    <textarea class="in" id="tx-parecer" rows="5" maxlength="8000" placeholder="Escreva ou dite o parecer. Ele sai na primeira página do relatório." oninput="R.parecer={...R.parecer,texto:this.value}" ${podeEditar() ? '' : 'readonly'}>${esc(R.parecer?.texto || '')}</textarea></div>`
}
function usarParecer(id) {
  const p = VG.pareceres.find(x => x.id === id); if (!p) return
  const atual = R.parecer?.texto?.trim()
  // Só pergunta se há algo do fiscal a perder: texto padrão intocado troca direto.
  if (atual && atual !== R.parecer.padrao?.trim() && !confirm('Trocar o parecer escrito pelo texto padrão "' + p.titulo + '"?')) return
  R.parecer = { texto: p.texto, padrao: p.texto }
  renderCorpo()
}
async function carregarPareceres() {
  try { const d = await api('GET', '/pareceres'); VG.pareceres = d.pareceres; VG.resultados = d.resultados } catch (e) { VG.pareceres = []; toast(e.message, true) }
}

/** "Confere" em cinza; "2 não confere" em vermelho — a única cor que diz algo. */
const resultadoEtapa = d => d ? `<span class="res-nao">${d} não confere</span>` : '<span class="res-ok">confere</span>'
function finalHtml() {
  const def = R.def
  if (R.v.rapida) {
    const nf = R.v.arquivos.filter(a => a.papel === 'foto').length, l = itemRapida()
    return `${tituloFase(ic('camera'), `Vistoria rápida · o roteiro de ${def.etapas.length} etapa${def.etapas.length > 1 ? 's' : ''} fica sem resposta`, 'Registro e conclusão',
        'Fotografe o que viu, acrescente o que precisar ser descrito e escolha a conclusão.')}
      <div class="cartao ${nf ? '' : 'falta'}"><div class="rot"><span>Fotos</span><span class="tag-o ${nf ? 'opc' : ''}">${nf ? nf + ' foto(s)' : 'Ao menos uma'}</span></div>
        ${l ? `<div class="fotos">${fotosHtml(fotosLivre(l.id), () => true)}</div>` : ''}
        ${podeEditar() ? `<button class="btn pri" style="justify-content:center;padding:11px" ${R.enviando ? 'disabled' : ''} onclick="fotoRapida()">${ic('camera')}Fotografar</button>` : ''}</div>
      ${livresHtml('fim')}
      ${resultadoHtml()}
      ${parecerHtml()}
      ${lembreteHtml()}`
  }
  const linhas = def.etapas.map((e, k) => { const d = nNao(e), nf = fotosEtapa(e.id).length
    return `<tr><td><span class="res-n">${k + 1}</span>${esc(e.titulo)}<div class="res-sub">${nf} foto(s)</div></td><td>${resultadoEtapa(d)}</td></tr>` }).join('')
  return `${tituloFase(ic('ok'), def.etapas.length ? `Etapa final · depois de ${def.etapas.length} etapa${def.etapas.length > 1 ? 's' : ''}` : 'Etapa única',
      def.etapas.length ? 'Conclusão' : 'Itens e conclusão', 'Confira o resumo, acrescente o que o roteiro não perguntou e escolha a conclusão.')}
    ${def.etapas.length ? `<div class="cartao"><div class="cab-sec">Resumo</div><table class="tab-res"><tbody>${linhas}</tbody></table></div>` : ''}
    ${livresHtml('fim')}
    ${resultadoHtml()}
    ${parecerHtml()}
    ${lembreteHtml()}`
}
function complementoHtml() {
  return `${tituloFase(ic('mais'), `Concluída como ${R.v.conclusao} em ${R.v.concluida_em}`, 'Complementar',
      'O que for acrescentado agora fica marcado como posterior; o que já estava não muda.')}
    ${livresHtml('depois')}`
}
function fimHtml() {
  const def = R.def, v = R.v
  const nf = v.arquivos.filter(a => a.papel === 'foto').length, nd = def.etapas.reduce((s, e) => s + nNao(e), 0), nDep = v.livres.filter(l => l.depois).length
  const linhas = def.etapas.map((e, k) => `<tr><td><span class="res-n">${k + 1}</span>${esc(e.titulo)}</td><td>${resultadoEtapa(nNao(e))}</td></tr>`).join('')
  const pos = [v.gps && `GPS ${v.gps.lat.toFixed(5)}, ${v.gps.lng.toFixed(5)} ±${v.gps.prec} m`, v.mapa && `Mapa ${v.mapa.lat.toFixed(5)}, ${v.mapa.lng.toFixed(5)}`].filter(Boolean).join(' · ')
  // Conclusão de irregularidade (lida no servidor, VgResultado): o círculo fica vermelho.
  const ruim = v.situacao === 'irregular'
  return `${tituloFase(ruim ? ic('alerta') : ic('ok'), `Vistoria concluída em ${v.concluida_em}`, v.conclusao,
      [def.etapas.length && !v.rapida && `${def.etapas.length} etapas · ${nd} não confere`, `${nf} foto(s)`, `${v.livres.length} item(ns) livre(s)${nDep ? ` (${nDep} depois)` : ''}`].filter(Boolean).join(' · '),
      ruim ? 'ruim' : '')}
    <div class="cartao recibo-l"><div><small>Modelo</small>${esc(v.modelo)} v${v.versao}</div><div><small>Início</small>${esc(v.iniciada_em || '—')}</div>
      <div><small>Conclusão</small>${esc(v.concluida_em || '—')}</div>${pos ? `<div><small>Local</small>${esc(pos)}</div>` : ''}
      ${v.rapida ? '<div><small>Modalidade</small>Vistoria rápida</div>' : ''}
      ${v.lembrete ? `<div><small>Voltar ao local</small>${esc(v.lembrete.data)}${v.lembrete.motivo ? ' · ' + esc(v.lembrete.motivo) : ''}${v.lembrete.status !== 'aberta' ? ' (resolvido)' : ''}</div>` : ''}</div>
    ${v.parecer ? `<div class="cartao"><div class="cab-sec">Parecer</div><p class="parecer-txt">${esc(v.parecer)}</p></div>` : ''}
    ${assinaturasHtml()}
    ${def.etapas.length && !v.rapida ? `<div class="cartao"><div class="cab-sec">Etapas</div><table class="tab-res"><tbody>${linhas}</tbody></table></div>` : ''}
    ${v.livres.length ? livresHtml('fim') : ''}`
}
function assinaturasHtml() {
  const v = R.v, eu = v.fiscais.find(f => f.eu)
  const falta = v.fiscais.filter(f => !f.assinada_em).length
  return `<div class="cartao"><div class="cab-sec"><span>Relatório e assinaturas</span><span class="tag-o ${falta ? '' : 'opc'}">${falta ? `${falta} sem assinar` : 'todos assinaram'}</span></div>
    ${v.fiscais.map(f => `<div class="assina-l">${ic(f.assinada_em ? 'ok' : 'nota')}<span><b>${esc(f.nome)}</b>${f.matricula ? ` · ${esc(f.matricula)}` : ''}<small>${f.assinada_em ? 'assinou em ' + esc(f.assinada_em) : 'ainda não assinou'}</small></span></div>`).join('')}
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button class="btn" onclick="abrirRelatorio()">${ic('doc')}Ver relatório</button>
      ${eu && !eu.assinada_em && podeEditar() ? (EU.tem_assinatura ? `<button class="btn pri" onclick="assinar()">${ic('ok')}Assinar</button>`
        : `<span class="falta-lista">${ic('alerta')}Cadastre sua assinatura no perfil para assinar.</span>`) : ''}</div></div>`
}
async function assinar() {
  try { const d = await api('POST', `/${R.v.id}/assinar`); R.v.fiscais = d.fiscais; toast(d.message); renderCorpo() } catch (e) { toast(e.message, true) }
}

// ══════════════ FICHA: vínculos, fiscais, anexos e descrição ══════════════
// Abre por cima da execução em qualquer fase. Só os fiscais relacionados
// alteram; os outros veem.
function abrirFicha() {
  let f = $('#ficha')
  if (!f) { f = document.createElement('div'); f.id = 'ficha'; f.className = 'ficha-fundo'; f.onclick = ev => { if (ev.target === f) fecharFicha() }; document.body.appendChild(f) }
  delete BV.ficha // cada vez que a ficha abre, a busca de vínculo começa recolhida
  carregarAgentes().then(renderFicha); renderFicha()
}
function fecharFicha() { $('#ficha')?.remove(); if (R) renderExec() }
function renderFicha() {
  const f = $('#ficha'); if (!f || !R) return
  const v = R.v, def = R.def, ed = podeEditar(), concl = v.estado === 'concluida'
  const agentes = (VG.agentes || []).filter(a => !v.fiscais.some(x => x.id === a.id))
  const slot = a => {
    const arq = anexosV().find(x => x.anexo === a.id)
    return `<div class="anexo-slot ${arq ? 'tem' : a.obrig ? 'falta' : ''}">${ic('doc')}<div class="info"><b>${esc(a.nome)} <span class="tag-o ${a.obrig ? '' : 'opc'}">${a.obrig ? 'Obrigatório' : 'Opcional'}</span></b>
      <small>${arq ? esc(arq.nome_original || '') + ' · ' + kb(arq.tamanho) : 'Nenhum arquivo'}</small></div>
      ${arq ? `<button class="btn sm" onclick="fecharFicha();abrirPdf(${arq.id})">${ic('doc')}Abrir</button>` + (removivel(arq) ? `<button class="ib" title="Remover" onclick="tirarAnexo2(${arq.id})">${ic('lixo')}</button>` : '')
        : ed ? `<button class="btn sm pri" onclick="escolherPdf('ficha:${a.id}')">${ic('mais')}Anexar</button>` : ''}</div>`
  }
  const extras = anexosV().filter(x => !x.anexo)
  f.innerHTML = `<div class="ficha" role="dialog" aria-label="Ficha da vistoria">
    <div class="ficha-cab"><div><small>${esc(v.numero)} · ${esc(MODULOS[v.modulo] || v.modulo)}</small><b>${esc(v.modelo)}</b></div>
      <button class="ib" title="Fechar" onclick="fecharFicha()">${ic('x')}</button></div>
    <div class="ficha-corpo">
      <section><h3>Ligada a</h3>
        ${v.vinculos.length ? v.vinculos.map(l => vinculoChip(l, ed && (!concl || l.depois) ? `desligar(${l.id})` : '')).join('') : '<p class="nada">Nenhum vínculo.</p>'}
        ${(def.vinculos || []).filter(t => !v.vinculos.some(l => l.tipo === t)).map(t => `<div class="falta-lista">${ic('alerta')}O modelo exige: ${TIPOS[t].toLowerCase()}</div>`).join('')}
        ${ed ? campoVinculoHtml('ficha', v.vinculos, def.vinculos) : ''}</section>
      <section><h3>Local</h3>
        ${ed && !concl ? `<input class="in" maxlength="255" value="${esc(v.local || '')}" placeholder="Rua, número, ponto de referência" onchange="salvarCampo('local',this.value)">` : `<p>${esc(v.local || '—')}</p>`}</section>
      <section><h3>Descrição</h3>
        ${ed && !concl ? `<textarea class="in" rows="4" maxlength="4000" placeholder="Motivo da vistoria, o que foi pedido…" onchange="salvarCampo('descricao',this.value)">${esc(v.descricao || '')}</textarea>`
          : `<p>${esc(v.descricao || '—')}</p>`}</section>
      <section><h3>Fiscais</h3>
        ${v.fiscais.map(x => `<div class="assina-l">${ic(x.assinada_em ? 'ok' : 'nota')}<span><b>${esc(x.nome)}</b>${x.eu ? ' <small style="display:inline">(você)</small>' : ''}<small>${x.assinada_em ? 'assinou em ' + esc(x.assinada_em) : 'sem assinatura'}</small></span>
          ${ed && !x.assinada_em && v.fiscais.length > 1 ? `<button class="ib" title="Tirar da vistoria" onclick="desrelacionar(${x.id})">${ic('x')}</button>` : ''}</div>`).join('')}
        ${ed && agentes.length ? `<select class="in" aria-label="Acrescentar fiscal" onchange="if(this.value)relacionar(+this.value)"><option value="">+ Acrescentar fiscal</option>
          ${agentes.map(a => `<option value="${a.id}">${esc(a.nome)}</option>`).join('')}</select>` : ''}</section>
      <section><h3>Anexos</h3>
        ${def.anexos.map(slot).join('')}
        ${extras.map(arq => `<div class="anexo-slot tem">${ic('doc')}<div class="info"><b>${esc(arq.nome)}</b><small>${kb(arq.tamanho)}${arq.depois ? ' · depois de concluída' : ''}</small></div>
          <button class="btn sm" onclick="fecharFicha();abrirPdf(${arq.id})">${ic('doc')}Abrir</button>${removivel(arq) ? `<button class="ib" title="Remover" onclick="tirarAnexo2(${arq.id})">${ic('lixo')}</button>` : ''}</div>`).join('')}
        ${ed ? `<div><button class="btn sm" onclick="escolherPdf('ficha:')">${ic('mais')}Outro PDF</button></div>` : ''}
        <p class="nada">Só quem anexou pode remover.</p></section>
      <section><h3>Relatório</h3><div style="display:flex;gap:8px;flex-wrap:wrap">
        <button class="btn sm" onclick="abrirRelatorio()">${ic('doc')}Ver relatório</button></div></section>
    </div></div>`
}
async function salvarCampo(k, val) {
  try { await api('PUT', `/${R.v.id}/andamento`, { [k]: val }); R.v[k] = val.trim() || null; renderCab() } catch (e) { toast(e.message, true) }
}
async function desligar(id) {
  try { await api('DELETE', '/vinculos/' + id); R.v.vinculos = R.v.vinculos.filter(l => l.id !== id); renderFicha() } catch (e) { toast(e.message, true) }
}
async function relacionar(uid) {
  try { R.v.fiscais = (await api('POST', `/${R.v.id}/fiscais`, { user_id: uid })).fiscais; renderFicha() } catch (e) { toast(e.message, true) }
}
async function desrelacionar(uid) {
  try {
    R.v.fiscais = (await api('DELETE', `/${R.v.id}/fiscais/${uid}`)).fiscais
    if (uid === EU.id) { R.v.relacionado = false; toast('Você saiu desta vistoria.') }
    renderFicha()
  } catch (e) { toast(e.message, true) }
}
async function anexarNaFicha(chave, arquivo) {
  const fd = new FormData(); fd.append('arquivo', arquivo); if (chave) fd.append('chave', chave)
  const fim = cobrir('Enviando o PDF…')
  try { R.v.arquivos.push(await api('POST', `/${R.v.id}/anexos`, fd)); renderFicha() } catch (e) { toast(e.message, true) } finally { fim() }
}
async function tirarAnexo2(id) {
  try { await api('DELETE', '/arquivos/' + id); R.v.arquivos = R.v.arquivos.filter(a => a.id !== id); PDF_DOCS.delete(id); if (R.pdf.anexo === id) R.pdf.anexo = anexosV()[0]?.id; renderFicha() }
  catch (e) { toast(e.message, true) }
}

// ══════════════ ANEXOS (PDF) ══════════════
const PDFJS = '/vendor/pdfjs-3.11.174/'
let pdfjsP = null
function carregarPdfjs() {
  if (!pdfjsP) {
    pdfjsP = new Promise((ok, falha) => {
      const s = document.createElement('script'); s.src = PDFJS + 'pdf.min.js'
      s.onload = () => { if (!window.pdfjsLib) return falha(new Error('pdfjs')); pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS + 'pdf.worker.min.js'; ok(window.pdfjsLib) }
      s.onerror = () => falha(new Error('Leitor de PDF indisponível.'))
      document.head.appendChild(s)
    })
    pdfjsP.catch(() => { pdfjsP = null })
  }
  return pdfjsP
}
const PDF_DOCS = new Map()
// O PDF ABRE OCUPANDO A JANELA DA VISTORIA (decisões dele, 06/12/2026): só nos
// limites da janela, sem a tela cheia do aparelho. MINIMIZAR e MAXIMIZAR são
// os botões que mandam: minimizar só esconde o visualizador — o zoom, a
// posição e a página ficam —, e o botão flutuante maximiza de volta no mesmo
// ponto. Trocar de anexo ou de página é que redesenha.
function abrirPdf(id) {
  if (!anexosV().length) return
  if (id) R.pdf.anexo = id
  R.pdf.sugerido = ''
  R.pdf.modo = 'cheio'
  renderPdf()
}
function minimizarPdf() { R.pdf.modo = 'mini'; renderPdf() }
const fecharPdf = minimizarPdf
/**
 * A área do PDF mudou de tamanho. Só reencaixa se o tamanho for OUTRO (girou o
 * aparelho, redimensionou a janela): sumir ao minimizar e voltar ao maximizar
 * não é mudança, e reencaixar ali perderia o zoom que ele deixou.
 */
function pdfReencaixar() {
  if (!PV || !PV.view.isConnected) return
  const v = PV.view, vw = v.clientWidth, vh = v.clientHeight
  if (!vw || !vh) return                                   // escondido (minimizado)
  if (vw === PV.vw && vh === PV.vh) { pdfAplicar(); return } // voltou do mesmo tamanho
  const base = PV.page.getViewport({ scale: 1 })
  PV.esc = Math.min((vw - 16) / base.width, (vh - 16) / base.height)
  PV.w = base.width * PV.esc; PV.h = base.height * PV.esc; PV.vw = vw; PV.vh = vh
  PV.palco.style.width = PV.w + 'px'; PV.palco.style.height = PV.h + 'px'
  PV.z = 1; PV.q = 0
  pdfAplicar()
}
function modoPdf(m) { R.pdf.modo = m === 'mini' ? 'mini' : 'cheio'; renderPdf() }
const anexoAtual = () => anexosV().find(a => a.id === R.pdf.anexo) || anexosV()[0]
function renderPdf() {
  const slot = $('#pdf-slot'), lado = $('#lado-slot')
  lado.hidden = true; lado.className = ''; lado.innerHTML = ''
  if (!R || !anexosV().length || R.fase === 'portao') { slot.innerHTML = ''; slot.dataset.chave = ''; PV?.ro?.disconnect(); PV = null; return }
  const p = R.pdf, an = anexoAtual()
  const chave = an.id + ':' + (p.pag[an.id] || 1)
  let w = $('#pdfw'), mini = $('#pdf-mini-bt')
  if (p.modo !== 'cheio') {
    // Minimizado: o visualizador fica, escondido, com o zoom e a posição.
    if (w) w.hidden = true
    const rotulo = `${ic('max')}${esc(an.nome.split(' ').slice(0, 3).join(' '))} <small>${p.sugerido ? 'indicado nesta etapa' : 'pág. ' + (p.pag[an.id] || 1) + (PV && PV.z > 1.05 && slot.dataset.chave === chave ? ' · ' + Math.round(PV.z * 100) + '%' : '')}</small>`
    if (!mini) { slot.insertAdjacentHTML('beforeend', `<button class="pdf-mini" id="pdf-mini-bt" onclick="abrirPdf()" title="Maximizar o anexo"></button>`); mini = $('#pdf-mini-bt') }
    mini.className = 'pdf-mini' + (p.sugerido ? ' pulso' : ''); mini.innerHTML = rotulo
    return
  }
  mini?.remove()
  // O mesmo anexo e a mesma página: só mostra de novo, no ponto em que estava.
  if (w && slot.dataset.chave === chave) { w.hidden = false; return }
  slot.dataset.chave = chave
  w?.remove()
  slot.insertAdjacentHTML('afterbegin', `<div class="pdfw cheio" id="pdfw">${janelaPdfHtml(an)}</div>`)
  desenharPagina($('#pdfw'), an)
}
function janelaPdfHtml(an) {
  const lista = anexosV()
  return `<div class="pdf-barra">
      <span class="nm">${esc(an.nome)}</span>
      ${lista.length > 1 ? `<select id="pdf-qual" onchange="R.pdf.anexo=+this.value;renderPdf()" aria-label="Anexo">${lista.map(a => `<option value="${a.id}" ${a.id === an.id ? 'selected' : ''}>${esc(a.nome)}</option>`).join('')}</select>` : ''}
      <span class="pdf-pag"><button class="ib" onclick="pagPdf(-1)" title="Página anterior">${ic('esq')}</button><span id="pdf-num">…</span><button class="ib" onclick="pagPdf(1)" title="Próxima página">${ic('dir')}</button></span>
      <span class="zm"><button class="ib" onclick="zoomPdf(1/1.5)" title="Afastar">${ic('zmenos')}</button><button class="zm-n" id="pdf-zoom" onclick="ajustarPdf()" title="Ajustar à tela">100%</button><button class="ib" onclick="zoomPdf(1.5)" title="Aproximar">${ic('zmais')}</button></span>
      <a class="ib" href="${an.url}" target="_blank" rel="noopener" title="Abrir em outra aba">${ic('jan')}</a>
      <button class="btn pdf-minim" onclick="minimizarPdf()" title="Minimizar: o zoom e a posição ficam guardados">${ic('min')}Minimizar</button></div>
    <div class="pdf-view" id="pdf-view"><div class="pdf-palco" id="pdf-palco"><div class="pdf-carregando">Abrindo…</div></div></div>`
}
let totalPags = 1
function pagPdf(d) { const an = anexoAtual(), atual = R.pdf.pag[an.id] || 1, n = Math.min(totalPags, Math.max(1, atual + d)); if (n !== atual) { R.pdf.pag[an.id] = n; renderPdf() } }

// ── ZOOM E ARRASTO, com os gestos de sempre ──
// Pinça com dois dedos; Ctrl + rolagem (e a pinça do touchpad, que chega como
// ela); toque duplo ou duplo clique alterna entre a folha inteira e 2,5×; um
// dedo (ou o mouse) arrasta. Durante o gesto só se aplica transform (rápido);
// parado, a página é redesenhada na resolução do zoom, para ler nítido.
const PDF_ZMAX = 8
let PV = null   // { page, an, w, h, z, x, y, q, view, palco }
function pdfLimitar() {
  const v = PV.view, vw = v.clientWidth, vh = v.clientHeight, cw = PV.w * PV.z, ch = PV.h * PV.z
  PV.x = cw <= vw ? (vw - cw) / 2 : Math.min(0, Math.max(vw - cw, PV.x))
  PV.y = ch <= vh ? (vh - ch) / 2 : Math.min(0, Math.max(vh - ch, PV.y))
}
/** Canvas descartado é zerado na hora: o Safari soma a memória de todos os
 *  canvas da página e, passando do limite, recusa os novos sem aviso. */
function pdfSoltar(cv) { if (cv) { cv.remove(); cv.width = cv.height = 0 } }
function pdfAplicar() {
  pdfLimitar()
  // Mexeu: a TELA nítida (ver pdfNitido) é da posição antiga; sai já.
  if (PV.tela) { pdfSoltar(PV.tela); PV.tela = null }
  PV.palco.style.willChange = 'transform'
  PV.palco.style.transform = `translate(${PV.x}px,${PV.y}px) scale(${PV.z})`
  pdfRotuloZoom()
  clearTimeout(PV.tNitido); PV.tNitido = setTimeout(pdfNitido, 220)
}
/** O zoom na barra; um "!" quando o aparelho recusou o desenho nítido. */
function pdfRotuloZoom() {
  const n = $('#pdf-zoom'); if (!n || !PV) return
  n.textContent = Math.round(PV.z * 100) + '%' + (PV.falha ? ' !' : '')
  n.title = PV.falha ? 'O aparelho recusou o desenho nítido: ' + PV.falha : 'Ajustar à tela'
}
/** Zoom em torno de um ponto da tela (cx, cy relativos à área do PDF). */
function pdfZoomEm(f, cx, cy) {
  if (!PV) return
  const z = Math.min(PDF_ZMAX, Math.max(1, PV.z * f))
  const k = z / PV.z
  PV.x = cx - (cx - PV.x) * k; PV.y = cy - (cy - PV.y) * k; PV.z = z
  pdfAplicar()
}
function zoomPdf(f) { if (PV) pdfZoomEm(f, PV.view.clientWidth / 2, PV.view.clientHeight / 2) }
function ajustarPdf() { if (!PV) return; PV.z = 1; pdfAplicar() }
/**
 * Deixa a página nítida no zoom atual, em duas camadas:
 *
 *   FOLHA  a página inteira, dentro do palco que o gesto amplia e arrasta,
 *          com teto de 4096 px no lado maior — o que cabe na memória do
 *          celular. Serve para o gesto ser leve; ampliada, borra.
 *   TELA   parado, o trecho que aparece é redesenhado num canvas FORA do
 *          palco, sem ampliação nenhuma: um pixel do desenho, um pixel da
 *          tela. Some ao primeiro toque e volta quando o dedo para.
 *
 * Antes o trecho nítido ia DENTRO do palco ampliado; no iPhone o Safari
 * mostrava o palco ampliado como imagem e o zoom saía borrado mesmo assim
 * (07/12/2026). Fora do palco, não há ampliação para borrar.
 *
 * A ORDEM importa: um projeto tem dezenas de milhares de traços, e a folha
 * inteira leva segundos. A tela vem PRIMEIRO; a folha melhor, depois. E é um
 * redesenho por vez: um gesto no meio cancela o que está em andamento.
 */
let _nitidoEmCurso = null, _nitidoDeNovo = false
function pdfNitido() {
  if (PV) PV.palco.style.willChange = 'auto'
  if (_nitidoEmCurso) { _nitidoDeNovo = true; PV?.tarefa?.cancel?.(); return _nitidoEmCurso }
  _nitidoEmCurso = (async () => {
    try { do { _nitidoDeNovo = false; await _pdfNitido() } while (_nitidoDeNovo && PV) }
    finally { _nitidoEmCurso = null }
  })()
  return _nitidoEmCurso
}
async function _pdfNitido() {
  if (!PV || !PV.view.isConnected) return
  const meu = PV, { x, y, z } = PV
  const dprTela = Math.min(window.devicePixelRatio || 1, 3)   // iPhone: 3 pixels por ponto
  const dpr = Math.min(dprTela, 2)                            // a folha, grande, fica em 2
  const teto = 4096 / Math.max(PV.w, PV.h)
  PV.palco.style.position = 'relative'

  /** Desenha; false se foi cancelado, falhou, a página mudou ou já há gesto novo. */
  const desenhar = async (cv, escala, transform) => {
    const ctx = cv.getContext('2d')
    if (!ctx) { meu.falha = 'sem memória para o canvas'; pdfRotuloZoom(); pdfSoltar(cv); return false }
    const t = meu.page.render({ canvasContext: ctx, viewport: meu.page.getViewport({ scale: meu.esc * escala }), transform })
    meu.tarefa = t
    try { await t.promise } catch (e) {
      if (e?.name !== 'RenderingCancelledException') { meu.falha = String(e?.message || e).slice(0, 80); pdfRotuloZoom() }
      pdfSoltar(cv); return false
    }
    if (PV === meu && meu.palco.isConnected && !_nitidoDeNovo) return true
    pdfSoltar(cv); return false
  }
  const folhaNova = async q => {
    const cv = document.createElement('canvas')
    cv.width = Math.round(meu.w * q); cv.height = Math.round(meu.h * q)
    cv.style.width = meu.w + 'px'; cv.style.height = meu.h + 'px'; cv.style.display = 'block'
    if (!(await desenhar(cv, q))) return false
    pdfSoltar(meu.folha); meu.palco.querySelector('.pdf-carregando')?.remove()
    meu.palco.prepend(cv); meu.folha = cv; meu.q = q
    return true
  }

  // 1. Abrindo: a folha antes de tudo.
  if (!PV.folha && !(await folhaNova(Math.min(z * dpr, teto)))) return

  // 2. A TELA: o pedaço da folha que aparece, em pixels da tela.
  if (z > 1.05) {
    const v = PV.view, vw = v.clientWidth, vh = v.clientHeight
    const esq = Math.max(0, x), topo = Math.max(0, y)
    const dir = Math.min(vw, x + PV.w * z), base = Math.min(vh, y + PV.h * z)
    if (dir - esq > 1 && base - topo > 1) {
      const cv = document.createElement('canvas')
      cv.className = 'pdf-tela'
      cv.width = Math.round((dir - esq) * dprTela); cv.height = Math.round((base - topo) * dprTela)
      Object.assign(cv.style, { left: esq + 'px', top: topo + 'px', width: (dir - esq) + 'px', height: (base - topo) + 'px' })
      const e = z * dprTela
      if (!(await desenhar(cv, e, [1, 0, 0, 1, (x - esq) * dprTela, (y - topo) * dprTela]))) return
      if (PV.x !== x || PV.y !== y || PV.z !== z) { pdfSoltar(cv); return }
      pdfSoltar(PV.tela); PV.view.appendChild(cv); PV.tela = cv
      if (PV.falha) { PV.falha = null; pdfRotuloZoom() }
    }
  }

  // 3. A folha na resolução deste zoom (para o arrasto não borrar tanto, ou
  // menor, ao afastar, para soltar memória). Por último: é a mais lenta.
  const q = Math.min(z * dpr, teto)
  if (Math.abs(q - PV.q) >= 0.25 * dpr) await folhaNova(q)
}
function pdfGestos(view) {
  const toques = new Map()
  let ini = null, ultimoToque = 0
  const pos = e => { const r = view.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top } }
  view.addEventListener('pointerdown', e => {
    view.setPointerCapture(e.pointerId)
    toques.set(e.pointerId, pos(e))
    if (toques.size === 1) {
      // toque duplo (dedo) — o duplo clique do mouse vem pelo dblclick
      if (e.pointerType === 'touch' && Date.now() - ultimoToque < 300) { const p = pos(e); pdfZoomEm(PV.z > 1.2 ? 1 / PV.z : 2.5, p.x, p.y); ultimoToque = 0 }
      else ultimoToque = Date.now()
    }
    ini = null
  })
  view.addEventListener('pointermove', e => {
    if (!PV || !toques.has(e.pointerId)) return
    const ant = toques.get(e.pointerId), agora = pos(e)
    toques.set(e.pointerId, agora)
    if (toques.size === 1) { PV.x += agora.x - ant.x; PV.y += agora.y - ant.y; pdfAplicar(); return }
    const [a, b] = [...toques.values()]
    const d = Math.hypot(a.x - b.x, a.y - b.y), m = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }
    if (ini) { pdfZoomEm(d / ini.d, m.x, m.y); PV.x += m.x - ini.m.x; PV.y += m.y - ini.m.y; pdfAplicar() }
    ini = { d, m }
  })
  const solta = e => { toques.delete(e.pointerId); ini = null }
  view.addEventListener('pointerup', solta); view.addEventListener('pointercancel', solta)
  view.addEventListener('dblclick', e => { const p = pos(e); pdfZoomEm(PV.z > 1.2 ? 1 / PV.z : 2.5, p.x, p.y) })
  view.addEventListener('wheel', e => {
    if (!PV) return
    e.preventDefault()
    const p = pos(e)
    if (e.ctrlKey || e.metaKey) pdfZoomEm(Math.exp(-e.deltaY * 0.0025), p.x, p.y)   // Ctrl + rolagem e pinça do touchpad
    else { PV.x -= e.deltaX; PV.y -= e.deltaY; pdfAplicar() }                     // rolagem comum: anda pela folha
  }, { passive: false })
}

let vezPdf = 0
async function desenharPagina(raiz, an) {
  const vez = ++vezPdf
  const view = raiz.querySelector('#pdf-view'), palco = raiz.querySelector('#pdf-palco'), num = raiz.querySelector('#pdf-num')
  const pag = R.pdf.pag[an.id] || 1
  PV?.ro?.disconnect(); PV = null
  try {
    const lib = await carregarPdfjs()
    if (!PDF_DOCS.has(an.id)) PDF_DOCS.set(an.id, lib.getDocument({ url: an.url, withCredentials: true }).promise)
    const doc = await PDF_DOCS.get(an.id)
    if (vez !== vezPdf) return
    totalPags = doc.numPages; num.textContent = `${pag} / ${totalPags}`
    const page = await doc.getPage(pag)
    if (vez !== vezPdf || !view.isConnected) return
    // A folha INTEIRA na tela (o projeto costuma ser A1 deitado): cabe na
    // largura e na altura; o zoom é que aproxima.
    const base = page.getViewport({ scale: 1 })
    const esc = Math.min((view.clientWidth - 16) / base.width, (view.clientHeight - 16) / base.height)
    PV = { page, an, esc, w: base.width * esc, h: base.height * esc, z: 1, x: 0, y: 0, q: 0, view, palco, vw: view.clientWidth, vh: view.clientHeight }
    palco.style.width = PV.w + 'px'; palco.style.height = PV.h + 'px'
    palco.innerHTML = ''
    pdfGestos(view)
    // A área do PDF mudou de tamanho (girou o aparelho, entrou ou saiu da tela
    // cheia, a janela foi redimensionada): a folha se reencaixa. Observar a
    // própria área é mais certo do que o "resize" da janela, que nem sempre
    // chega dentro do quadro embutido.
    // Guardado em PV: observador sem referência pode ser descartado pelo navegador.
    let primeiro = true
    PV.ro = new ResizeObserver(() => {
      if (primeiro) { primeiro = false; return }
      pdfAjusteAdiado()
    })
    PV.ro.observe(view)
    pdfAplicar()
    await pdfNitido()
  } catch (e) {
    console.warn('PDF', e); PDF_DOCS.delete(an.id)
    if (view.isConnected) palco.innerHTML = `<div class="pdf-carregando">Não foi possível abrir este PDF aqui. Use o botão de abrir em outra aba.</div>`
  }
}

// ══════════════ O RELATÓRIO NA PRÓPRIA TELA (13/12/2026) ══════════════
// Antes abria outra aba. Com o sistema instalado na tela inicial do celular não
// existe aba: o PDF tomava a tela, sem voltar nem fechar. Agora ele abre por
// cima da vistoria, as folhas uma embaixo da outra, com Fechar sempre à vista.
let REL = null   // { doc, arq, zoom, larg, obs, url }
async function abrirRelatorio() {
  fecharRelatorio()
  const v = R.v, el = document.createElement('div')
  el.id = 'rel'; el.className = 'rel'
  el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.setAttribute('aria-label', 'Relatório da vistoria')
  el.innerHTML = `<div class="rel-barra"><b>Relatório <span>${esc(v.numero)}</span></b>
      <span class="rel-zoom"><button class="ib" onclick="zoomRelatorio(-1)" title="Afastar" aria-label="Afastar">${ic('zmenos')}</button><button class="ib" onclick="zoomRelatorio(1)" title="Aproximar" aria-label="Aproximar">${ic('zmais')}</button></span>
      <span id="rel-acao"></span>
      <button class="btn pri" id="rel-fechar" onclick="fecharRelatorio()">${ic('x')}Fechar</button></div>
    <div class="rel-corpo" id="rel-corpo"><div class="pdf-carregando">Gerando o relatório…</div></div>`
  document.body.appendChild(el)
  const meu = REL = { zoom: 1, foco: document.activeElement }
  $('#rel-fechar').focus()
  try {
    const [lib, r] = await Promise.all([carregarPdfjs(), fetch(v.relatorio_pdf)])
    if (!r.ok) throw new Error(r.status === 429 ? 'Muitos relatórios em pouco tempo. Espere um minuto.' : 'Não foi possível gerar o relatório.')
    const blob = await r.blob()
    const doc = await lib.getDocument({ data: await blob.arrayBuffer() }).promise
    if (REL !== meu) { doc.destroy(); return }
    meu.doc = doc
    meu.arq = new File([blob], v.numero.replace(/[\/ ]+/g, '-') + '.pdf', { type: 'application/pdf' })
    // No celular e no tablet, o menu do aparelho: enviar, salvar, imprimir. No
    // computador, a aba do navegador, que imprime e baixa.
    $('#rel-acao').innerHTML = matchMedia('(pointer:coarse)').matches && navigator.canShare?.({ files: [meu.arq] })
      ? '<button class="btn" onclick="compartilharRelatorio()">Enviar</button>'
      : matchMedia('(pointer:coarse)').matches
        ? `<a class="btn" href="${meu.url = URL.createObjectURL(blob)}" download="${esc(meu.arq.name)}">Baixar</a>`
        : `<a class="btn" href="${v.relatorio_pdf}" target="_blank" rel="noopener" title="Abrir em outra aba, para imprimir ou baixar">${ic('jan')}Imprimir</a>`
    await montarFolhas()
  } catch (e) {
    console.warn('relatório', e)
    if (REL === meu) $('#rel-corpo').innerHTML = `<div class="pdf-carregando">${esc(e.message?.startsWith('M') || e.message?.startsWith('N') ? e.message : 'Não foi possível abrir o relatório. Confira a internet e tente de novo.')}</div>`
  }
}
/** Uma moldura por folha; a folha só é desenhada perto de aparecer, e solta a memória ao se afastar. */
async function montarFolhas() {
  const meu = REL, corpo = $('#rel-corpo')
  const antes = corpo.scrollHeight ? (corpo.scrollTop + corpo.clientHeight / 2) / corpo.scrollHeight : 0
  meu.obs?.disconnect()
  corpo.querySelectorAll('canvas').forEach(pdfSoltar)
  const larg = Math.min(corpo.clientWidth - 16, 900) * meu.zoom
  const pags = await Promise.all(Array.from({ length: meu.doc.numPages }, (_, i) => meu.doc.getPage(i + 1)))
  if (REL !== meu) return
  corpo.innerHTML = pags.map((p, i) => { const b = p.getViewport({ scale: 1 })
    return `<div class="rel-folha" data-i="${i}" style="width:${larg}px;height:${larg * b.height / b.width}px" role="img" aria-label="Folha ${i + 1} de ${pags.length}"></div>` }).join('')
  if (meu.montado) { corpo.scrollTop = antes * corpo.scrollHeight - corpo.clientHeight / 2; corpo.scrollLeft = (corpo.scrollWidth - corpo.clientWidth) / 2 }
  meu.montado = true
  meu.obs = new IntersectionObserver(vs => vs.forEach(({ target: f, isIntersecting }) => {
    if (!isIntersecting) { f._t?.cancel(); f.querySelectorAll('canvas').forEach(pdfSoltar); f._t = null; return }
    if (f._t) return
    const p = pags[+f.dataset.i], b = p.getViewport({ scale: 1 })
    const px = Math.min(larg * Math.min(window.devicePixelRatio || 1, 3), 2400)
    const vp = p.getViewport({ scale: px / b.width }), cv = document.createElement('canvas')
    cv.width = Math.round(vp.width); cv.height = Math.round(vp.height)
    f.appendChild(cv)
    f._t = p.render({ canvasContext: cv.getContext('2d'), viewport: vp })
    f._t.promise.catch(() => {})
  }), { root: corpo, rootMargin: '60% 0px' })
  corpo.querySelectorAll('.rel-folha').forEach(f => meu.obs.observe(f))
}
function zoomRelatorio(d) {
  if (!REL?.doc) return
  const passos = [1, 1.5, 2, 3], i = Math.min(passos.length - 1, Math.max(0, passos.indexOf(REL.zoom) + d))
  if (passos[i] !== REL.zoom) { REL.zoom = passos[i]; montarFolhas() }
}
async function compartilharRelatorio() {
  try { await navigator.share({ files: [REL.arq], title: REL.arq.name }) }
  catch (e) { if (e.name !== 'AbortError') toast('Não foi possível enviar o relatório por este aparelho.', true) }
}
function fecharRelatorio() {
  if (!REL) return
  const { obs, doc, url, foco } = REL
  REL = null
  obs?.disconnect(); $('#rel')?.querySelectorAll('canvas').forEach(pdfSoltar); $('#rel')?.remove()
  doc?.destroy(); if (url) URL.revokeObjectURL(url)
  if (foco?.isConnected) foco.focus()
}
document.addEventListener('keydown', e => { if (e.key === 'Escape' && REL) { e.stopPropagation(); fecharRelatorio() } })
let _tRel = null
window.addEventListener('resize', () => { clearTimeout(_tRel); _tRel = setTimeout(() => { if (REL?.montado) montarFolhas() }, 250) })

// ══════════════ ABERTURA PELO ENDEREÇO ══════════════
// O mapa, a Documentos, o protocolo e a sinalização abrem esta página já
// dizendo o que fazer:
//   ?v=12                         abre a vistoria 12
//   ?nova=1&imovel=5&protocolo=3  nova vistoria, já ligada ao imóvel e ao protocolo
//   &denuncia=… &pessoa=…         idem, denúncia e pessoa
//   &sinalizacao=8&local=texto    a sinalização que ela resolve, e o local (a de rua não tem imóvel)
// O endereço é limpo em seguida, para o "recarregar" não criar de novo.
async function abrirPeloEndereco() {
  const p = new URLSearchParams(location.search)
  if ((p.has('v') || p.has('nova')) && !EMB) history.replaceState(null, '', location.pathname)
  // Parâmetros › Vistorias: só o montador de modelos.
  if (p.has('modelos') && EU.admin) return irAba('modelos')
  if (p.has('v')) { if (!EMB) irAba('vistorias'); return abrirVistoria(+p.get('v')) }
  if (p.has('nova') && EU.edita) {
    NV = novaVazia()
    NV.local = p.get('local') || ''
    NV.sinalizacao = +p.get('sinalizacao') || null
    for (const tipo of Object.keys(TIPOS)) {
      const id = +p.get(tipo); if (!id) continue
      try { const r = await api('GET', `/vinculos/rotulo?tipo=${tipo}&id=${id}`); NV.vinculos.push({ tipo, id, rotulo: r.rotulo, dados: r.dados }); if (r.dados) localDoImovel(r.dados) }
      catch (e) { toast(e.message, true) }
    }
    if (EMB && await restaurarNova()) avisoRascunho(() => { apagarNova(); location.reload() })
    return irAba('nova')
  }
  if (EMB) { avisarMapa('fechar'); return }
  irAba('vistorias')
}
abrirPeloEndereco()
