// ══════════════════════════════════════════════
// COMPONENTES DE UI
// Portados do AppPOSTURAS (components/toast.js, components/modals.js,
// components/ui.js). Mantidos com os mesmos nomes de função para que a
// migração para o Laravel seja recorte-e-cola, e para que quem já mexeu no
// outro sistema reconheça o código.
// ══════════════════════════════════════════════

/**
 * Aviso curto e efêmero. Substitui `alert()` em todo o sistema.
 *
 * @param {string} msg
 * @param {'ok'|'err'|'aviso'} [tipo='ok']
 * @param {{campo?: string}} [opts] campo: id do campo que impediu a ação
 */
function toast(msg, tipo = 'ok', opts = {}) {
  const el = document.getElementById('toast')

  // Aviso em SUPERFÍCIE, não em bloco colorido.
  //
  // O formato anterior era uma pílula inteiramente vermelha ou verde ocupando
  // quase a largura da tela. Duas consequências: mensagem longa virava um
  // paredão sobre a interface, e a cor gritava com a mesma intensidade para
  // "salvo" e para "campo obrigatório" — avisos de peso muito diferente.
  // Agora a cor vive na barra lateral e no ícone, o texto fica escuro e
  // legível, e a caixa tem o tamanho do que precisa dizer.
  const t = TIPOS_AVISO[tipo] ? tipo : 'ok'
  el.className = 'toast toast-' + t + ' show'
  el.innerHTML = `<span class="toast-ico">${TIPOS_AVISO[t]}</span>`
    + `<span class="toast-txt">${esc(msg)}</span>`

  // Clicar dispensa: aviso que só sai sozinho obriga a esperar.
  el.onclick = () => { el.className = 'toast'; clearTimeout(el._t) }

  clearTimeout(el._t)
  // Erro fica mais tempo: costuma pedir uma ação, não só informar.
  // `opts.duracao`: aviso longo, que lista o que mudou, precisa de mais tempo de leitura.
  el._t = setTimeout(() => { el.className = 'toast' }, opts.duracao ?? (t === 'err' ? 5000 : 3200))

  if (opts.campo) marcarCampoInvalido(opts.campo, msg)
}

/** Ícone de cada tipo de aviso. */
const TIPOS_AVISO = {
  ok: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"
    stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>`,
  err: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"
    stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5h.01"/></svg>`,
  aviso: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"
    stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>`,
}

/**
 * ALERTA DE CAMPO — um jeito só, em qualquer formulário: o campo fica
 * VERMELHO e um BALÃO, preso a ele, diz o que há de errado ("CPF incorreto",
 * "Informe o nome do autuado").
 *
 * O balão FLUTUA por cima da tela (não entra no formulário), então não empurra
 * nem desalinha os campos vizinhos — a mensagem escrita ao lado do campo, que
 * existia antes, ocupava uma casa da grade e jogava o campo seguinte para a
 * linha de baixo. Ele acompanha o campo na rolagem e some sozinho quando o
 * campo é corrigido, ou quando sai de vista (troca de aba, janela fechada).
 *
 * Um aviso de "campo obrigatório" que não diz QUAL campo obriga a varrer o
 * formulário inteiro; por isso o campo também é trazido para a vista e
 * recebe o foco.
 *
 * @param {string} id   o campo (o select vestido de combobox também serve)
 * @param {string} [msg] o que o balão diz; sem mensagem, só o vermelho
 * @param {{focar?: boolean}} [opts] focar=false marca sem roubar o foco (conferência ao sair do campo)
 */
function marcarCampoInvalido(id, msg = '', opts = {}) {
  // Select vestido de combobox: quem se vê (e recebe o foco) é o campo dele.
  const el = document.getElementById(id + '-busca') || document.getElementById(id)
  if (!el) return false

  el.classList.add('campo-invalido')
  el.setAttribute('aria-invalid', 'true')
  if (opts.focar !== false) {
    el.scrollIntoView({ block: 'center', behavior: 'smooth' })
    setTimeout(() => el.focus?.(), 220)
  }
  if (msg) _balaoDeCampo(el, msg)

  if (!el._limparAlerta) {
    el._limparAlerta = () => limparCampoInvalido(id)
    el.addEventListener('input', el._limparAlerta)
    el.addEventListener('change', el._limparAlerta)
  }
  return true
}

/** Tira o alerta do campo: o vermelho e o balão. @param {string} id */
function limparCampoInvalido(id) {
  const el = document.getElementById(id + '-busca') || document.getElementById(id)
  if (!el) return
  el.classList.remove('campo-invalido')
  el.removeAttribute('aria-invalid')
  if (el._limparAlerta) {
    el.removeEventListener('input', el._limparAlerta)
    el.removeEventListener('change', el._limparAlerta)
    el._limparAlerta = null
  }
  _baloesDeCampo.get(el)?.remove()
  _baloesDeCampo.delete(el)
}

/** @type {Map<HTMLElement, HTMLElement>} campo => o balão dele */
const _baloesDeCampo = new Map()

/** Cria (ou atualiza) o balão de um campo e o põe no lugar. */
function _balaoDeCampo(el, msg) {
  let balao = _baloesDeCampo.get(el)
  if (!balao) {
    balao = document.createElement('div')
    balao.className = 'campo-balao'
    balao.setAttribute('role', 'alert')
    document.body.appendChild(balao)
    _baloesDeCampo.set(el, balao)
  }
  balao.textContent = msg
  _posicionarBaloesDeCampo()
}

/**
 * Põe cada balão embaixo do campo dele (ou em cima, se não couber embaixo).
 * Balão de campo que saiu de vista — outra aba, janela fechada, campo
 * removido — é desfeito junto com o alerta.
 */
function _posicionarBaloesDeCampo() {
  for (const [el, balao] of _baloesDeCampo) {
    const caixa = el.closest('.field') || el
    const r = caixa.getBoundingClientRect()
    if (!el.isConnected || !caixa.offsetParent || r.width === 0) {
      balao.remove(); _baloesDeCampo.delete(el)
      el.classList.remove('campo-invalido')
      continue
    }
    const semEspaco = r.bottom + balao.offsetHeight + 10 > window.innerHeight
    balao.classList.toggle('acima', semEspaco)
    balao.style.left = Math.max(8, Math.min(r.left + 6, window.innerWidth - balao.offsetWidth - 8)) + 'px'
    balao.style.top = (semEspaco ? r.top - balao.offsetHeight - 7 : r.bottom + 7) + 'px'
    // Rolado para fora da área visível do formulário: o balão não fica solto na tela.
    balao.hidden = r.bottom < 0 || r.top > window.innerHeight
  }
}
// O balão segue o campo: rolagem de qualquer quadro, janela redimensionada,
// troca de aba (clique) e janelas que abrem e fecham.
window.addEventListener('scroll', _posicionarBaloesDeCampo, true)
window.addEventListener('resize', _posicionarBaloesDeCampo)
// Na captura: as janelas seguram o clique (stopPropagation) antes de ele subir.
document.addEventListener('click', () => setTimeout(_posicionarBaloesDeCampo, 60), true)
document.addEventListener('keydown', ev => { if (ev.key === 'Escape') setTimeout(_posicionarBaloesDeCampo, 60) })

/**
 * Exigência de preenchimento: o campo fica vermelho, com o balão dizendo o que
 * se espera dele. Se o campo não existir na tela, a mensagem sai como aviso.
 *
 * @param {string} id  campo que falta
 * @param {string} msg o que se espera dele
 */
function exigirCampo(id, msg) {
  if (!marcarCampoInvalido(id, msg)) toast(msg, 'err')
}

/** Abre o modal e trava o scroll do body. @param {string} id */
function openModal(id) {
  document.getElementById(id).classList.add('open')
  document.body.style.overflow = 'hidden'
}

/** Fecha o modal e devolve o scroll. @param {string} id */
function fModalBtn(id) {
  const el = document.getElementById(id)
  if (!el) return
  el.classList.remove('open')
  document.body.style.overflow = ''
}

/**
 * Handler do clique no fundo do modal — intencionalmente vazio.
 * Clicar fora NÃO fecha, de propósito: evita perder dados já digitados.
 * Os modais só fecham pelo × ou por um botão "Fechar"/"Cancelar" explícito.
 */
function fModal() { /* vazio de propósito — ver comentário acima */ }

/** Ação pendente do modal genérico de confirmação. @type {Function|null} */
let _confirmAcao = null

/**
 * Confirmação antes de uma ação — substitui `confirm()` nativo em qualquer
 * módulo. O botão fica "Aguarde…" durante o await, e o modal só fecha depois
 * que a ação resolve.
 *
 * @param {{titulo?:string, mensagem?:string, textoBtn?:string, perigo?:boolean,
 *          onConfirm:() => (void|Promise<void>)}} opts
 */
function confirmarAcao({ titulo = 'Confirmar ação', mensagem = 'Tem certeza?',
                         textoBtn = 'Confirmar', perigo = false, onConfirm }) {
  document.getElementById('mcg-titulo').textContent = titulo
  document.getElementById('mcg-msg').textContent = mensagem
  const btn = document.getElementById('mcg-btn-ok')
  btn.textContent = textoBtn
  btn.className = 'btn ' + (perigo ? 'danger' : 'primary')
  btn.disabled = false
  btn.dataset.textoOriginal = textoBtn
  _confirmAcao = onConfirm
  openModal('m-confirm')
}

/** Handler do OK do modal genérico de confirmação. */
async function _mcgConfirmar() {
  if (!_confirmAcao) return
  const btn = document.getElementById('mcg-btn-ok')
  const acao = _confirmAcao
  btn.disabled = true
  btn.textContent = 'Aguarde...'
  try {
    await acao()
    fModalBtn('m-confirm')
  } finally {
    btn.disabled = false
    btn.textContent = btn.dataset.textoOriginal || 'Confirmar'
  }
}

/* ── TEMPOS DO OVERLAY DE CARREGAMENTO ──
   Duas medidas, e cada uma resolve um defeito oposto.

   ATRASO: abaixo disso o overlay não chega a aparecer. Em rede boa a carga
   dos lotes termina em 100 ms, e um overlay que pisca por 100 ms é lido como
   falha de renderização, não como "estou trabalhando".

   MÍNIMO: uma vez aparecido, fica no mínimo esse tempo. Sem ele, uma carga de
   250 ms produz um lampejo — o overlay entra e sai antes de o olho concluir o
   que viu, e o usuário fica com a sensação de que a tela deu um salto.
   520 ms é uma volta inteira da marca mais o tempo de esmaecer. */
const CARREGANDO_ATRASO = 180
const CARREGANDO_MINIMO = 520

let _carregandoTimer = null
let _carregandoDesde = 0

/**
 * Overlay de tela cheia para transições que dependem de carga de dados.
 * Sempre usar em try/finally, para não deixar o overlay preso se a carga falhar.
 * @param {string} [txt]
 */
function mostrarCarregandoTela(txt = 'Carregando...') {
  document.getElementById('tela-carregando-txt').textContent = txt

  // Já visível (ou já agendado): só troca o texto. Reagendar reiniciaria a
  // contagem e o overlay nunca sairia numa sequência de cargas curtas.
  if (_carregandoTimer || _carregandoDesde) { return }

  _carregandoTimer = setTimeout(() => {
    _carregandoTimer = null
    _carregandoDesde = Date.now()
    document.getElementById('tela-carregando').classList.add('show')
  }, CARREGANDO_ATRASO)
}

/** Esconde o overlay de carregamento — respeitando o tempo mínimo em tela. */
function esconderCarregandoTela() {
  // Terminou antes de o overlay aparecer: cancela e ninguém viu nada.
  if (_carregandoTimer) {
    clearTimeout(_carregandoTimer)
    _carregandoTimer = null
    return
  }
  if (!_carregandoDesde) { return }

  const falta = CARREGANDO_MINIMO - (Date.now() - _carregandoDesde)
  const fechar = () => {
    _carregandoDesde = 0
    document.getElementById('tela-carregando').classList.remove('show')
  }
  falta > 0 ? setTimeout(fechar, falta) : fechar()
}

/**
 * ETAPAS DE UM SALVAMENTO, num modal (#m-etapas): uma linha por etapa, que
 * passa de pendente a "fazendo" (girando) a feita (check) ou falhou (x).
 *
 * Feito para os segundos depois de "Salvar" em que o lote já foi gravado mas
 * o mapa e a conferência ainda estão mudando (31/10/2026): com o aviso de
 * "salvo" já na tela, parecia possível clicar em outra coisa. O modal cobre a
 * tela inteira até a última etapa.
 *
 * O RESULTADO TAMBÉM FICA NELE (03/11/2026): `concluir(texto, tipo)` põe a
 * linha final — "Lote salvo", "2 pendências resolvidas" — no próprio modal,
 * em vez de um aviso solto na tela depois que ele fecha. Deu certo: fecha
 * sozinho em 2,5 s. Ficou um porém (`'aviso'`): fica aberto até "Fechar".
 *
 * @param {string} titulo @param {string[]} rotulos
 */
function abrirEtapas(titulo, rotulos) {
  document.getElementById('met-titulo').textContent = titulo
  document.getElementById('met-acoes').hidden = true
  const lista = document.getElementById('met-lista')
  lista.innerHTML = rotulos.map((r, i) =>
    `<li class="met-pend" data-i="${i}"><span class="met-ico" aria-hidden="true"></span><span class="met-txt">${esc(r)}</span></li>`).join('')
  openModal('m-etapas')
  const desde = Date.now(), vez = abrirEtapas.vez = (abrirEtapas.vez || 0) + 1
  const marca = (i, cls, txt) => {
    const li = lista.querySelector(`[data-i="${i}"]`)
    if (!li) return
    li.className = cls
    if (txt) li.querySelector('.met-txt').textContent = txt
  }
  return {
    vai: (i, txt) => marca(i, 'met-vai', txt),
    ok: (i, txt) => marca(i, 'met-ok', txt),
    /** Falhou: a etapa fica em vermelho e o modal ganha "Fechar". */
    erro: (i, txt) => { marca(i, 'met-erro', txt); document.getElementById('met-acoes').hidden = false },
    /** A linha do resultado, no fim da lista. @param {string} texto @param {'ok'|'aviso'} tipo */
    concluir(texto, tipo = 'ok') {
      lista.insertAdjacentHTML('beforeend',
        `<li class="met-fim ${tipo === 'aviso' ? 'met-aviso' : 'met-ok'}"><span class="met-ico" aria-hidden="true"></span><span class="met-txt">${esc(texto)}</span></li>`)
      document.getElementById('met-acoes').hidden = false
      // Fecha sozinho só se ninguém abriu OUTRO salvamento nesse meio-tempo.
      if (tipo !== 'aviso') setTimeout(() => { if (abrirEtapas.vez === vez) fModalBtn('m-etapas') }, 2500)
    },
    /** Fecha — no mínimo 600 ms depois de abrir, para não piscar. */
    async fechar() {
      const falta = 600 - (Date.now() - desde)
      if (falta > 0) await new Promise(r => setTimeout(r, falta))
      fModalBtn('m-etapas')
    },
  }
}

/**
 * Roda uma tarefa com o aviso de carregamento na tela, dizendo O QUE está
 * sendo carregado. O aviso sai mesmo se a tarefa falhar.
 *
 * Tarefas aninhadas (abrir a peça, que carrega as opções, que…) contam: o
 * aviso só sai quando a de FORA termina — sem isso a de dentro o apagaria no
 * meio do caminho.
 *
 * @template T
 * @param {string} texto @param {() => Promise<T>|T} tarefa @returns {Promise<T>}
 */
async function comCarregando(texto, tarefa) {
  comCarregando.nivel = (comCarregando.nivel || 0) + 1
  if (comCarregando.nivel === 1) mostrarCarregandoTela(texto)
  try {
    return await tarefa()
  } finally {
    comCarregando.nivel--
    if (comCarregando.nivel === 0) esconderCarregandoTela()
  }
}

/**
 * Liga o aviso de carregamento a funções que já existem, pelo nome: a função
 * continua igual, só passa a anunciar o que faz enquanto trabalha. Nome que
 * não existe nesta tela (script que só o administrador recebe) é ignorado.
 *
 * Carga rápida não chega a mostrar nada — o aviso só aparece depois de
 * CARREGANDO_ATRASO —, então ligar aqui não faz a tela piscar.
 *
 * @param {Object<string, string>} tabela nome da função → o que dizer
 */
function anunciarCarregamento(tabela) {
  for (const [nome, texto] of Object.entries(tabela)) {
    const original = window[nome]
    if (typeof original !== 'function' || original.anunciada) continue
    const anunciada = function (...args) { return comCarregando(texto, () => original.apply(this, args)) }
    anunciada.anunciada = true
    window[nome] = anunciada
  }
}

/* ── FILTRO ALTERADO E AINDA NÃO BUSCADO ──
   Tirar a busca instantânea resolve um problema e cria outro: a pessoa troca o
   seletor, NADA acontece, e ela não sabe se o filtro não pegou ou se a lista já
   é aquela. O ponto no botão responde exatamente isso — "há filtro escolhido
   que esta lista ainda não reflete" — e some sozinho quando a busca volta.
   É por isso que ele é aceso pelo filtro e apagado pelo SUCESSO da consulta, e
   não pelo clique: busca que falhou continua sendo filtro não aplicado. */

/** @param {string} idBotao */
function marcarBuscaPendente(idBotao) {
  document.getElementById(idBotao)?.classList.add('pendente')
}

/** @param {string} idBotao */
function limparBuscaPendente(idBotao) {
  document.getElementById(idBotao)?.classList.remove('pendente')
}

/**
 * Enter num campo de filtro vale como clicar em Buscar.
 *
 * Não é volta da busca instantânea: continua sendo um ato deliberado, com hora
 * marcada por quem digita. É o gesto que todo mundo já tem no dedo depois de
 * escrever num campo de busca, e negá-lo faria o campo parecer travado.
 *
 * @param {string[]} ids @param {Function} buscar
 */
function enterBusca(ids, buscar) {
  for (const id of ids) {
    const e = document.getElementById(id)
    if (!e) { continue }
    e.addEventListener('keydown', ev => {
      if (ev.key !== 'Enter') { return }
      ev.preventDefault()
      // Uma sugestão aberta manda no Enter: ali ele escolhe a linha da lista,
      // e não dispara a busca da tela.
      if (document.querySelector('.ac-list.open')) { return }
      buscar()
    })
  }
}

/** Escapa texto antes de injetar em innerHTML. @param {*} s @returns {string} */
function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
  ))
}

/**
 * Valor para virar ARGUMENTO de função dentro de um atributo de evento
 * (`onclick="f(${jsArg(x)})"`). Gera o literal JS com JSON.stringify e escapa
 * para HTML por cima.
 *
 * `esc()` sozinho NÃO serve aqui, nem `JSON.stringify(x).replace(/"/g,'&quot;')`:
 * o navegador desfaz as entidades do atributo ANTES de rodar o JS, então um
 * `&#39;` ou `&quot;` que já vinha no dado volta a ser aspa e fecha a string.
 * Um nome de bairro como `x&quot;);alert(1);//` vindo do GeoJSON executaria.
 * Aqui o HTML devolve exatamente o literal JSON, que o JS lê como texto.
 */
function jsArg(v) {
  return esc(JSON.stringify(v ?? null))
}

/** Formata número com separador de milhar pt-BR. @param {number} n */
function fmtNum(n) {
  return Number(n).toLocaleString('pt-BR', { maximumFractionDigits: 2 })
}

// ── NÚMEROS NO PADRÃO BRASILEIRO ─────────────────────────────
//
// Regra do sistema (30/10/2026): vírgula para decimais e ponto para milhares,
// na tela e na digitação — 1.234,56. A exceção são as COORDENADAS (-15.519896,
// -54.306069), que ficam no formato do GPS para colar no Google Maps.
//
// O que vai ao servidor continua no formato de máquina (1234.56): a conversão
// é só na borda, entre o que se vê e o que se lê.

/** "1.234,56" → 1234.56. Aceita também "1234.56" (ponto decimal) e "1.234" (milhar). NaN se não for número. */
function lerNumeroBR(v) {
  if (typeof v === 'number') return v
  let s = String(v ?? '').trim().replace(/\s/g, '')
  if (!s) return NaN
  if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.')
  else if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '')
  return /^[-+]?(\d+\.?\d*|\.\d+)$/.test(s) ? Number(s) : NaN
}

/** 1234.5 → "1.234,50": casas fixas, com milhar. @param {number} n @param {number} [casas] */
function fmtBR(n, casas = 2) {
  return Number(n).toLocaleString('pt-BR', { minimumFractionDigits: casas, maximumFractionDigits: casas })
}

/**
 * CAMPOS NUMÉRICOS. O `<input type="number">` mostra e aceita o número
 * conforme o idioma do NAVEGADOR — 1234.56 num, 1234,56 noutro, e nunca o
 * milhar. Todo campo numérico vira campo de texto no padrão brasileiro, e a
 * propriedade `value` passa a converter nas duas mãos:
 *   - lida pelo código, devolve o número de máquina ("1234.56"), então
 *     `Number(campo.value)` e os envios ao servidor continuam como estavam;
 *   - escrita pelo código (`campo.value = 1234.5`), mostra "1.234,5".
 * Campo de inteiro (sem casas no `step`) não ganha milhar: ano, prazo e
 * número de casa não viram "2.026".
 */
const _VALOR_NATIVO = typeof HTMLInputElement === 'undefined' ? null : Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')

/** As casas decimais que o campo pede (step="0.01" → 2); 0 para inteiro. */
function _casasDoCampo(el) {
  const passo = el.dataset.passo
  if (passo === 'any') return 2
  return (String(passo || '').split('.')[1] || '').length
}

/** O texto que o campo mostra para um número. */
function _textoDoCampo(el, n, casasDigitadas = 0) {
  const minimo = _casasDoCampo(el)
  const casas = Math.min(10, Math.max(minimo, casasDigitadas))
  return n.toLocaleString('pt-BR', { minimumFractionDigits: minimo ? Math.min(minimo, casas) : 0,
    maximumFractionDigits: casas, useGrouping: minimo > 0 })
}

/** @param {HTMLInputElement} el */
function prepararCampoNumero(el) {
  if (!_VALOR_NATIVO || el.dataset.numBr) return
  el.dataset.numBr = '1'
  el.dataset.passo = el.getAttribute('step') || ''
  const inicial = _VALOR_NATIVO.get.call(el)
  el.type = 'text'
  if (!el.hasAttribute('inputmode')) el.setAttribute('inputmode', _casasDoCampo(el) ? 'decimal' : 'numeric')
  el.classList.add('campo-num')
  Object.defineProperty(el, 'value', {
    configurable: true,
    get() {
      const t = _VALOR_NATIVO.get.call(this)
      if (!t.trim()) return ''
      const n = lerNumeroBR(t)
      return Number.isFinite(n) ? String(n) : t
    },
    // Quem escreve pelo código escreve em formato de máquina (12.5, "608.19").
    set(v) {
      if (v === '' || v == null) { _VALOR_NATIVO.set.call(this, ''); return }
      const n = typeof v === 'number' ? v : (Number.isFinite(Number(v)) ? Number(v) : lerNumeroBR(v))
      const casas = (String(v).split('.')[1] || '').length
      _VALOR_NATIVO.set.call(this, Number.isFinite(n) ? _textoDoCampo(this, n, typeof v === 'number' ? 10 : casas) : String(v))
    },
  })
  Object.defineProperty(el, 'valueAsNumber', { configurable: true, get() { return lerNumeroBR(_VALOR_NATIVO.get.call(this)) } })
  if (inicial !== '') el.value = inicial
  // Ao sair do campo, o que foi digitado é reescrito no padrão: 1234,5 → 1.234,5.
  el.addEventListener('blur', () => {
    const t = _VALOR_NATIVO.get.call(el), n = lerNumeroBR(t)
    if (t.trim() && Number.isFinite(n)) _VALOR_NATIVO.set.call(el, _textoDoCampo(el, n, (t.split(',')[1] || '').length))
  })
}

function _prepararCamposNumero(raiz) {
  if (raiz.matches?.('input[type=number]')) prepararCampoNumero(raiz)
  raiz.querySelectorAll?.('input[type=number]').forEach(prepararCampoNumero)
}
document.addEventListener?.('DOMContentLoaded', () => {
  _prepararCamposNumero(document)
  // As telas montadas depois (Parâmetros, documento, prancheta) também.
  new MutationObserver(lista => {
    for (const m of lista) for (const n of m.addedNodes) if (n.nodeType === 1) _prepararCamposNumero(n)
  }).observe(document.body, { childList: true, subtree: true })
})

// ── SETAS DE ABA ─────────────────────────────────────────────
//
// Todo formulário de várias abas ganha os mesmos quatro controles NO RODAPÉ,
// à esquerda das ações: primeira, anterior, próxima e última. É onde o
// formulário de documento já os punha, e onde a mão vai parar de qualquer
// jeito para gravar. A barra de abas continua sendo o caminho de quem sabe
// onde quer chegar; as setas são para quem preenche em ordem — e para o
// celular, onde o trilho rola de lado e a última aba fica fora da vista.

/**
 * Para onde uma seta leva, dentro de uma lista de abas.
 *
 * Não dá a volta nas pontas de propósito: aqui a ordem é a do preenchimento,
 * e saltar da última para a primeira num formulário de peça parece perda do
 * que foi digitado. Quem está na ponta simplesmente fica (o botão aparece
 * desligado — ver `pintarSetasDeAba`).
 *
 * @param {Array<string>} lista abas em ordem
 * @param {string} atual
 * @param {'primeira'|'anterior'|'proxima'|'ultima'} destino
 * @returns {string}
 */
function abaAlvo(lista, atual, destino) {
  const i = Math.max(0, lista.indexOf(atual))
  if (destino === 'primeira') { return lista[0] }
  if (destino === 'ultima')   { return lista[lista.length - 1] }
  if (destino === 'anterior') { return lista[Math.max(0, i - 1)] }
  return lista[Math.min(lista.length - 1, i + 1)]
}

/**
 * Desliga as setas que não levam a lugar nenhum.
 *
 * Desabilita em vez de esconder, como o rodapé do formulário de documento já
 * fazia: o botão desligado diz "aqui é o início/fim", e o que some faz os
 * outros três dançarem de posição a cada troca de aba.
 *
 * @param {string} idBarra id do rodapé que contém as setas
 * @param {Array<string>} lista @param {string} atual
 */
function pintarSetasDeAba(idBarra, lista, atual) {
  const barra = document.getElementById(idBarra)
  if (!barra) { return }

  const i = lista.indexOf(atual)
  const noComeco = i <= 0
  const noFim = i >= lista.length - 1

  barra.querySelectorAll('[data-ir]').forEach(b => {
    const ir = b.dataset.ir
    b.disabled = (ir === 'primeira' || ir === 'anterior') ? noComeco : noFim
  })
}

// ── DATA E HORA ──────────────────────────────────────────────
// Nunca usar `new Date().toISOString()` para "hoje"/"agora": o ISO converte
// para UTC e, no fuso de Cuiabá, das 20h em diante já devolve o dia seguinte.
// Uma vistoria feita às 21h ficaria registrada como do dia seguinte — bug que
// o AppPOSTURAS já pagou para aprender.

/** Data de hoje em aaaa-mm-dd, no fuso do aparelho. @returns {string} */
function dataHojeLocal() {
  const d = new Date()
  const p = n => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}

/** Hora atual em hh:mm, no fuso do aparelho. @returns {string} */
function horaAgoraLocal() {
  const d = new Date()
  const p = n => String(n).padStart(2, '0')
  return `${p(d.getHours())}:${p(d.getMinutes())}`
}

/**
 * Um instante qualquer em aaaa-mm-ddThh:mm:ss, NO FUSO DO APARELHO.
 *
 * É o mesmo formato que o campo de data/hora da vistoria manda, e pela mesma
 * razão: o banco guarda hora de parede (a aplicação roda em UTC, e o que se
 * grava é o que o relógio de quem estava lá marcava). `toISOString()` aqui
 * adiantaria a foto em 4 horas em Cuiabá — ver o aviso no alto desta seção.
 *
 * @param {Date} d @returns {string}
 */
function instanteLocal(d) {
  const p = n => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
       + `T${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
}

/**
 * Converte aaaa-mm-dd em dd/mm/aaaa sem passar por `new Date()`, que
 * interpretaria a string como UTC e poderia devolver o dia anterior.
 * @param {string} iso @returns {string}
 */
function formatarDataBR(iso) {
  if (!iso) return ''
  const [a, m, d] = iso.split('-')
  return `${d}/${m}/${a}`
}

/**
 * Atualiza o texto sobreposto ao <input type=date>. É esse span que mostra
 * dd/mm/aaaa; o input nativo fica com o texto transparente, preservando o
 * calendário do navegador sem exibir o formato do sistema operacional.
 * @param {HTMLInputElement} input
 */
function atualizarDisplayData(input) {
  const span = input.parentElement?.querySelector('.date-ov-txt')
  if (!span) return
  if (input.value) {
    span.textContent = formatarDataBR(input.value)
    span.classList.remove('vazio')
  } else {
    span.textContent = 'dd/mm/aaaa'
    span.classList.add('vazio')
  }
}

/** Pré-preenche com hoje ao focar, se vazio. @param {HTMLInputElement} i */
function preencherDataHojeSeVazio(i) {
  if (!i.value) { i.value = dataHojeLocal(); atualizarDisplayData(i) }
}

/** Pré-preenche com agora ao focar, se vazio. @param {HTMLInputElement} i */
function preencherHoraAgoraSeVazio(i) {
  if (!i.value) i.value = horaAgoraLocal()
}

// ── MENU "NOVO" ANCORADO ─────────────────────────────────────
// Componente único para qualquer botão de criar que tenha MAIS DE UMA opção.
// Antes cada botão desses resolvia do seu jeito — um abria modal, outro já
// criava direto —, e o usuário precisava descobrir o comportamento de cada um.
//
// O menu nasce do próprio botão (speed-dial), como no AppPOSTURAS: a lista
// aparece colada nele, não no centro da tela, para não perder a relação entre
// o que foi clicado e o que abriu.

/**
 * Abre o menu de opções ancorado a um botão.
 *
 * Aceita o EVENTO ou o próprio elemento. A distinção importa: `currentTarget`
 * só existe enquanto o evento está sendo despachado, e vira `null` assim que o
 * manipulador devolve o controle. Quem abre o menu depois de um `await` —
 * carregar os tipos de documento, por exemplo — recebe `null` ali e o menu
 * ficava sem posição nenhuma, encalhado no canto superior esquerdo da tela.
 * Acontecia só na PRIMEIRA vez, porque na segunda a resposta vinha do cache e
 * não havia espera.
 *
 * Cada opção pode trazer `obs` — uma linha dizendo PARA QUE serve. Não é
 * enfeite: a dúvida real de quem abre este menu não é onde clicar, é qual peça
 * lavrar (notificação ou auto? embargo ou infração?), e a resposta custa uma
 * linha aqui contra um processo anulado depois.
 *
 * `separar: true` desenha um traço ANTES da opção, para agrupar o que é da
 * mesma natureza — aviso de um lado, sanção do outro.
 *
 * @param {MouseEvent|HTMLElement} origem  o clique, ou o botão que ancora
 * @param {Array<{rotulo:string, obs?:string, icone?:string, separar?:boolean,
 *                acao:Function}>} opcoes
 */
function abrirMenuNovo(origem, opcoes) {
  const ev = origem instanceof Event ? origem : null
  ev?.stopPropagation()
  fecharMenuNovo()

  const botao = ev ? (ev.currentTarget || ev.target) : origem
  if (!botao?.getBoundingClientRect) {
    console.error('abrirMenuNovo: sem elemento para ancorar o menu.')
    return
  }

  const fundo = document.createElement('div')
  fundo.className = 'menu-novo-fundo'
  fundo.id = 'menu-novo-fundo'
  fundo.onclick = fecharMenuNovo

  const menu = document.createElement('div')
  menu.className = 'menu-novo'
  menu.id = 'menu-novo'

  opcoes.forEach((o, i) => {
    if (o.separar) {
      const traco = document.createElement('div')
      traco.className = 'menu-novo-sep'
      menu.appendChild(traco)
    }

    const b = document.createElement('button')
    b.type = 'button'
    // `perigo` marca o item que desfaz alguma coisa. Ele fica no mesmo menu,
    // e não num canto à parte, porque é ali que a pessoa procura — o que muda
    // é a cor, que faz o dedo hesitar meio segundo antes de acertar o alvo.
    b.className = 'menu-novo-op' + (o.perigo ? ' perigo' : '')
    b.innerHTML = (o.icone ? `<span class="menu-novo-ico">${o.icone}</span>` : '')
      + `<span class="menu-novo-txt"><span class="menu-novo-nome">${esc(o.rotulo)}</span>`
      + (o.obs ? `<span class="menu-novo-obs">${esc(o.obs)}</span>` : '')
      + '</span>'
    b.onclick = () => { fecharMenuNovo(); o.acao() }
    // Entrada escalonada: as opções descem uma após a outra, o que mostra de
    // onde a lista saiu. Sem isso ela apenas aparece, e o vínculo com o botão
    // se perde.
    b.style.animationDelay = (i * 35) + 'ms'
    menu.appendChild(b)
  })

  document.body.append(fundo, menu)
  posicionarMenuNovo(menu, botao)
  botao.classList.add('menu-aberto')
}

/**
 * Coloca o menu junto ao botão, dentro da tela.
 *
 * Abre para baixo quando há espaço e para cima quando não há — um menu que
 * nasce fora da viewport é um menu que não existe. O alinhamento acompanha a
 * borda direita do botão, que é onde esses botões costumam ficar.
 */
function posicionarMenuNovo(menu, botao) {
  const r = botao.getBoundingClientRect()
  const alt = menu.offsetHeight
  const larg = menu.offsetWidth

  const cabeAbaixo = r.bottom + 8 + alt <= window.innerHeight - 8
  menu.style.top = cabeAbaixo ? (r.bottom + 8) + 'px' : Math.max(8, r.top - 8 - alt) + 'px'

  const esquerda = Math.min(
    Math.max(8, r.right - larg),
    window.innerWidth - larg - 8
  )
  menu.style.left = esquerda + 'px'
}

function fecharMenuNovo() {
  document.getElementById('menu-novo')?.remove()
  document.getElementById('menu-novo-fundo')?.remove()
  document.querySelectorAll('.menu-aberto').forEach(b => b.classList.remove('menu-aberto'))
}

// Esc fecha, como qualquer menu.
document.addEventListener('keydown', ev => {
  if (ev.key === 'Escape') fecharMenuNovo()
})

// ── SESSÃO EXPIRADA ──────────────────────────────────────────
//
// A sessão dura duas horas. Quando ela cai, o servidor passa a responder 401
// a tudo, e cada tela falhava do seu jeito: o histórico do imóvel mostrava
// "Error: HTTP 401" no console, a lista de documentos escrevia "não foi
// possível carregar", e o mapa simplesmente não trazia lote nenhum. Nenhuma
// dizia a única coisa que importa — que é preciso entrar de novo.
//
// Sete lugares já tratavam 419 (token vencido) copiando as mesmas três linhas.
// Nenhum tratava 401. Em vez de escrever a oitava cópia, o tratamento passa a
// morar aqui, uma vez, valendo para toda chamada que qualquer módulo fizer —
// inclusive as que ainda serão escritas.

/** Para não disparar dez vezes quando dez chamadas caem juntas. */
let _sessaoCaiu = false

/**
 * Avisa que a sessão expirou — numa JANELA que fica na tela, e não num aviso
 * de dois segundos seguido de um redirecionamento.
 *
 * Antes a tela ia sozinha para o login 1,6 s depois de um aviso no rodapé: quem
 * estava olhando para outro lado só via o formulário sumir. Agora a janela
 * diz o que aconteceu e espera. "Entrar novamente" leva ao login (que repete
 * o motivo); "Continuar nesta tela" deixa copiar o que estava digitado e ainda
 * não tinha sido salvo, com uma faixa no alto lembrando que nada mais será
 * gravado até entrar de novo.
 */
function sessaoExpirou() {
  if (_sessaoCaiu) { return }
  _sessaoCaiu = true

  const fundo = document.createElement('div')
  fundo.className = 'sessao-fundo'
  fundo.id = 'aviso-sessao'
  fundo.innerHTML = `<div class="sessao-caixa" role="alertdialog" aria-modal="true" aria-labelledby="sessao-tit">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
      <h3 id="sessao-tit">Sua sessão expirou</h3>
      <p>Por segurança, a sessão termina depois de um tempo sem uso. Entre novamente para continuar.</p>
      <p class="sessao-obs">O que foi digitado e ainda não tinha sido salvo não foi gravado. Se precisar copiar algo desta tela, use "Continuar nesta tela".</p>
      <div class="sessao-acoes">
        <button type="button" class="btn" id="sessao-ficar">Continuar nesta tela</button>
        <button type="button" class="btn primary" id="sessao-entrar">Entrar novamente</button>
      </div>
    </div>`
  document.body.appendChild(fundo)
  const entrar = () => { location.href = '/entrar?expirou=1' }
  fundo.querySelector('#sessao-entrar').addEventListener('click', entrar)
  fundo.querySelector('#sessao-ficar').addEventListener('click', () => {
    fundo.remove()
    const faixa = document.createElement('div')
    faixa.className = 'sessao-faixa'
    faixa.setAttribute('role', 'status')
    faixa.innerHTML = '<span>Sessão expirada: nada mais é gravado até você entrar de novo.</span>'
      + '<button type="button" class="btn sm">Entrar novamente</button>'
    faixa.querySelector('button').addEventListener('click', entrar)
    document.body.appendChild(faixa)
  })
  setTimeout(() => fundo.querySelector('#sessao-entrar')?.focus(), 50)
}

/**
 * Envelope em volta do `fetch` do navegador.
 *
 * Não engole a resposta: devolve-a como veio, para o tratamento de erro de
 * cada chamada continuar valendo. Só acrescenta o que faltava — perceber que
 * a sessão caiu e agir uma vez só.
 */
;(() => {
  const original = window.fetch

  window.fetch = async (entrada, opcoes) => {
    const resposta = await original(entrada, opcoes)

    // Só o que é DESTE servidor: uma chamada a serviço de terceiro que
    // responda 401 não diz nada sobre a nossa sessão.
    const url = new URL(
      typeof entrada === 'string' ? entrada : (entrada?.url ?? ''),
      location.origin
    )
    const nossa = url.origin === location.origin

    if (nossa && (resposta.status === 401 || resposta.status === 419)
        && ! location.pathname.startsWith('/entrar')) {
      sessaoExpirou()
    }

    return resposta
  }
})()

// ── TABELA OU CARTÃO ─────────────────────────────────────────
//
// As três listas do sistema — documentos, protocolos e ordens de serviço —
// mudam de FORMA conforme a tela: cartão no celular, tabela no computador.
// A escolha mora aqui, num lugar só, porque o ponto de quebra tem de ser o
// mesmo nas três: duas listas trocando de forma em larguras diferentes é o
// tipo de incoerência que ninguém reporta e todo mundo sente.
//
// 1000px é onde sete colunas ainda leem sem cortar palavra no meio — medido
// no navegador, não escolhido no escuro.

const TELA_LARGA = window.matchMedia('(min-width: 1000px)')

/** @returns {boolean} se a lista cabe em tabela */
function ehTelaLarga() { return TELA_LARGA.matches }

// Girar o tablet ou arrastar a borda da janela atravessa o ponto de quebra
// com a lista já na tela. Sem isto ela ficaria na forma antiga até a próxima
// busca — e o filtro do computador ficaria escondido numa tela larga.
TELA_LARGA.addEventListener('change', () => {
  if (typeof dState !== 'undefined' && dState.lista?.length) { renderDocumentos() }
  // Protocolo e ordem de serviço viraram UMA fila (demandas.js): antes eram
  // dois redesenhos, um por aba.
  if (typeof dmState !== 'undefined' && dmState.lista?.length) { renderDemandas() }
})

// ── PEDIR UM TEXTO ───────────────────────────────────────────
//
// O primo do `confirmarAcao` para quando a confirmação exige MOTIVO escrito, e
// não só um "sim". Nasceu do ato cadastral direto: sem protocolo a apontar, a
// responsabilidade é de quem executou, e ela precisa estar escrita.
//
// Modal genérico e não um por caso: já são três lugares que pedem justificativa
// (unificação direta, desmembramento direto, exclusão de lote residual), e três
// janelas quase iguais divergem na primeira vez que alguém mexer numa delas.

/** @type {Function|null} */
let _textoOk = null

/**
 * @param {Object} o
 * @param {string} o.titulo
 * @param {string} o.rotulo    o que se pede, acima do campo
 * @param {string} [o.dica]    exemplo ou consequência, abaixo do campo
 * @param {number} [o.minimo]  tamanho mínimo aceito
 * @param {string} [o.textoBtn]
 * @param {Function} o.onOk    recebe o texto digitado
 * @param {string} [o.valor]   texto já preenchido (ex.: o número atual)
 * @param {number} [o.linhas]  altura do campo; 1 para um valor curto, como um número
 */
function pedirTexto({ titulo, rotulo, dica = '', minimo = 0, textoBtn = 'Confirmar', onOk, valor = '', linhas = 4 }) {
  document.getElementById('mtx-titulo').textContent = titulo
  document.getElementById('mtx-rotulo').textContent = rotulo
  document.getElementById('mtx-dica').textContent = dica
  document.getElementById('mtx-dica').hidden = !dica

  const campo = document.getElementById('mtx-campo')
  campo.value = valor
  campo.rows = linhas
  campo.dataset.minimo = String(minimo)

  document.getElementById('mtx-btn').textContent = textoBtn
  _textoOk = onOk
  openModal('m-texto')
  // O foco vai para o campo: quem abriu esta janela veio escrever.
  setTimeout(() => campo.focus(), 120)
}

/** Handler do OK do modal de texto. */
async function _mtxConfirmar() {
  const campo = document.getElementById('mtx-campo')
  const texto = campo.value.trim()
  const minimo = Number(campo.dataset.minimo || 0)

  // A checagem é aqui E no servidor. Aqui, para o operador não perder o
  // trabalho descobrindo o limite depois de um pedido recusado.
  if (texto.length < minimo) {
    toast(`Escreva ao menos ${minimo} caracteres.`, 'err')
    campo.focus()
    return
  }

  const acao = _textoOk
  _textoOk = null
  fModalBtn('m-texto')
  if (acao) { await acao(texto) }
}

/**
 * ☰ Recolhe (só ícones) ou expande o menu lateral da tela larga.
 *
 * A largura mora em --menu-largura (painel-responsivo.css), e é dela que o
 * mapa, as listas e as mesas da curadoria tiram a margem — então recolher é
 * trocar uma classe. A escolha fica neste navegador; ela é aplicada antes do
 * primeiro pintar por um script ao lado do menu (mapa.blade.php).
 */
function alternarMenuLateral() {
  const recolhido = document.documentElement.classList.toggle('menu-recolhido')
  try { localStorage.setItem('menu-recolhido', recolhido ? '1' : '0') } catch { /* vale até recarregar */ }
  const b = document.querySelector('.aba-recolher')
  if (b) {
    b.title = recolhido ? 'Expandir menu' : 'Recolher menu'
    b.setAttribute('aria-label', b.title)
  }
  // O mapa mede o próprio contêiner: sem avisar, ficaria com a largura antiga.
  if (typeof mapaState !== 'undefined' && mapaState.obj) mapaState.obj.invalidateSize()
  window.dispatchEvent(new Event('resize'))
}
// Aberto já recolhido (preferência guardada): o ☰ diz "Expandir".
document.addEventListener('DOMContentLoaded', () => {
  const b = document.querySelector('.aba-recolher')
  if (b && document.documentElement.classList.contains('menu-recolhido')) {
    b.title = 'Expandir menu'
    b.setAttribute('aria-label', b.title)
  }
})

// ── GPS: A MELHOR LEITURA, E NÃO A PRIMEIRA ──────────────────

/** Precisão (m) a partir da qual a leitura já serve e a espera acaba. */
const GPS_ALVO_M = 10
/** Quanto tempo se espera o GPS firmar antes de ficar com a melhor leitura. */
const GPS_ESPERA_MS = 12000
/** Acima disto (m) a posição não aponta um lote com segurança: o fiscal é avisado. */
const GPS_FRACO_M = 30

/**
 * A posição do aparelho, com a MELHOR precisão que ele der em alguns segundos.
 *
 * A primeira leitura do GPS é quase sempre a pior: ele acabou de ligar e
 * ainda está usando Wi-Fi e antena de celular. Em vez de ficar com ela
 * (getCurrentPosition), acompanha as leituras (watchPosition), guarda a de
 * menor erro e para quando chega a GPS_ALVO_M ou quando o tempo acaba.
 *
 * `aCadaMelhora` é chamada a cada leitura melhor que a anterior — é o que
 * deixa o ponto ir se ajustando no mapa enquanto o fiscal espera.
 *
 * Rejeita com o erro do navegador (code 1 = permissão negada) só quando NENHUMA
 * leitura veio.
 *
 * @param {{aCadaMelhora?: (p:{lat:number,lon:number,prec:number}) => void, alvoM?: number, esperaMs?: number}} [o]
 * @returns {Promise<{lat:number, lon:number, prec:number}>}
 */
function melhorPosicaoGps({ aCadaMelhora, alvoM = GPS_ALVO_M, esperaMs = GPS_ESPERA_MS } = {}) {
  return new Promise((resolve, reject) => {
    let melhor = null, acabou = false
    const fim = erro => {
      if (acabou) return
      acabou = true
      navigator.geolocation.clearWatch(vigia)
      clearTimeout(relogio)
      if (melhor) resolve(melhor)
      else reject(erro || { code: 3 })
    }
    const vigia = navigator.geolocation.watchPosition(
      pos => {
        const p = { lat: pos.coords.latitude, lon: pos.coords.longitude, prec: pos.coords.accuracy }
        if (!melhor || p.prec < melhor.prec) {
          melhor = p
          try { aCadaMelhora?.(p) } catch (_) { /* a tela não derruba a leitura */ }
        }
        if (melhor.prec <= alvoM) fim()
      },
      // Erro com leitura já em mãos não é falha: fica-se com ela.
      erro => { if (erro.code === 1 || !melhor) fim(erro) },
      { enableHighAccuracy: true, timeout: esperaMs + 3000, maximumAge: 0 },
    )
    const relogio = setTimeout(() => fim(), esperaMs)
  })
}

// ── CAIXA ALTA NOS FORMULÁRIOS DE PREENCHIMENTO ──────────────

/**
 * Tudo que se DIGITA nos formulários marcados com `data-caixa-alta` vira
 * maiúsculo na hora — e é assim que é gravado e impresso, sem depender de
 * quem digitou ter lembrado do Caps Lock.
 *
 * Só campos de texto: número, data, e-mail e senha ficam como são. Um campo
 * (ou bloco) que precise de minúsculas leva `data-caixa-livre`.
 * O cursor é reposto: sem isso, corrigir uma letra no meio do texto jogava
 * o cursor para o fim.
 */
document.addEventListener('input', e => {
  const el = e.target
  if (!(el instanceof HTMLTextAreaElement) && !(el instanceof HTMLInputElement && ['text', 'search', ''].includes(el.getAttribute('type') || ''))) return
  if (!el.closest('[data-caixa-alta]') || el.closest('[data-caixa-livre]')) return
  const alta = el.value.toUpperCase()
  if (alta === el.value) return
  const ini = el.selectionStart, fim = el.selectionEnd
  el.value = alta
  try { el.setSelectionRange(ini, fim) } catch (_) { /* campo sem seleção de texto */ }
}, true)

// ── A MOLDURA INTEIRA É O CAMPO ──────────────────────────────

/**
 * No campo "Modelo E" a moldura (.field) tem uns 54px e o <input> dentro dela,
 * 17: quem tocava na borda não tocava em nada, e no celular isso era "o combo
 * às vezes não abre". O toque na moldura vale como toque no campo dela, quando
 * há um só. Só campo de texto: o seletor e a data abrem pelo toque neles.
 * Na captura: alguns modais não deixam o clique subir até o documento.
 */
document.addEventListener('click', e => {
  const alvo = e.target
  if (!(alvo instanceof HTMLElement) || !alvo.matches('.field, .field .ac-wrap')) return
  const campos = [...alvo.closest('.field').querySelectorAll('input:not([type=hidden]),textarea,select')].filter(c => c.offsetParent)
  const c = campos[0]
  if (campos.length !== 1 || c.disabled || c.readOnly || !c.matches('textarea,input:not([type]),input[type=text],input[type=search],input[type=tel],input[type=email],input[type=number],input[type=password]')) return
  if (String(getSelection())) return   // estava selecionando um texto
  c.focus()
}, true)

// ── COMBOBOX PADRÃO SOBRE UM <select> ────────────────────────

/** Texto comparável: sem acento e sem caixa. */
const _semAcento = t => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

/**
 * Veste um `<select data-combo>` com o COMBOBOX PADRÃO do sistema (o do
 * "Artigo infringido": campo que se digita, lista flutuante, × para limpar —
 * ver docs/ai/DESIGN-SYSTEM.md).
 *
 * O `<select>` CONTINUA NA PÁGINA, escondido, e continua sendo a fonte da
 * verdade: quem lê `sel.value`, troca as opções por `innerHTML` ou escuta o
 * `change` não percebe diferença. Por isso converter um campo é só marcar
 * `data-combo` — nenhuma tela precisa ser reescrita.
 *
 *  - escolher uma opção grava no select e dispara o `change` dele;
 *  - o que o código gravar no select (valor ou opções novas) aparece no campo;
 *  - `disabled` do select trava o campo; o `onfocus` do select (usado para
 *    carregar as opções na hora) dispara quando o campo recebe o foco;
 *  - a opção de valor vazio ("Todos os bairros", "— escolha —") vira o texto
 *    de exemplo do campo, e é para ela que o × volta.
 *
 * @param {HTMLSelectElement} sel
 */
function comboDeSelect(sel) {
  if (sel.dataset.comboPronto) return
  sel.dataset.comboPronto = '1'

  const solto = !sel.closest('.field')   // fora do campo "Modelo E": barras de filtro
  const caixa = document.createElement('div')
  caixa.className = 'ac-wrap combo-sel' + (solto ? ' combo-solto' : '')
  caixa.innerHTML = `<input type="text" class="combo-entrada" autocomplete="off" role="combobox" aria-expanded="false">
    <button class="clr-btn" type="button" tabindex="-1" title="Limpar">&times;</button>
    <div class="ac-list"></div>`
  sel.after(caixa)
  sel.classList.add('combo-oculto')

  const inp = caixa.querySelector('input'), limpar = caixa.querySelector('.clr-btn'), lista = caixa.querySelector('.ac-list')
  if (sel.id) {
    inp.id = sel.id + '-busca'
    document.querySelectorAll(`label[for="${sel.id}"]`).forEach(l => { l.htmlFor = inp.id })
  }
  if (sel.getAttribute('aria-label')) inp.setAttribute('aria-label', sel.getAttribute('aria-label'))

  let digitando = false   // só filtra depois de digitar: no foco, mostra tudo
  let ativo = -1          // a opção realçada pelas setas

  const opcaoVazia = () => [...sel.options].find(o => o.value === '')
  const escolhida = () => sel.options[sel.selectedIndex] || null

  /** Põe no campo o que o select tem agora. */
  const sincronizar = () => {
    const o = escolhida(), vazia = opcaoVazia()
    inp.placeholder = (vazia?.textContent || 'Digite para buscar…').trim()
    if (document.activeElement !== inp || !digitando) inp.value = o && o.value !== '' ? o.textContent.trim() : ''
    // :disabled, e não só o atributo: o select pode estar travado por um
    // <fieldset disabled> em volta (a visualização de Parâmetros).
    const travado = sel.matches(':disabled')
    inp.disabled = sel.disabled
    caixa.classList.toggle('so-leitura', travado)
    // O × só existe quando há para onde voltar (a opção vazia) e algo escolhido.
    limpar.hidden = !vazia || !o || o.value === '' || travado
  }

  /** As opções que casam com o que foi digitado, com o rótulo do grupo de cada uma. */
  const filtradas = () => {
    const q = digitando ? _semAcento(inp.value.trim()) : ''
    return [...sel.options].filter(o => o.value !== '' && !o.disabled && (!q || _semAcento(o.textContent).includes(q)))
  }

  const pintar = () => {
    const ops = filtradas()
    let grupo = null
    lista.innerHTML = ops.length
      ? ops.map((o, i) => {
        const g = o.parentElement.tagName === 'OPTGROUP' ? o.parentElement.label : null
        const cab = g && g !== grupo ? `<div class="ac-grupo">${esc(g)}</div>` : ''
        grupo = g
        return `${cab}<div class="ac-item${i === ativo ? ' ativo' : ''}${o.selected ? ' escolhido' : ''}" data-i="${i}" role="option">${esc(o.textContent.trim())}</div>`
      }).join('')
      : `<div class="ac-empty">${sel.options.length > (opcaoVazia() ? 1 : 0) ? 'Nenhuma opção encontrada' : 'Nenhuma opção disponível'}</div>`
    lista.classList.add('open')
    inp.setAttribute('aria-expanded', 'true')
    lista.querySelector('.ac-item.ativo')?.scrollIntoView({ block: 'nearest' })
  }

  const fechar = () => {
    lista.classList.remove('open')
    inp.setAttribute('aria-expanded', 'false')
    digitando = false
    ativo = -1
    sincronizar()
  }

  /** Grava a escolha no select e avisa quem escuta. @param {string} valor */
  const escolher = valor => {
    valorNativo.set.call(sel, valor)
    digitando = false
    fechar()
    sel.dispatchEvent(new Event('change', { bubbles: true }))
  }

  inp.addEventListener('focus', () => {
    // O select pode carregar as opções só agora (onfocus dele).
    sel.dispatchEvent(new Event('focus'))
    digitando = false
    inp.select()
    pintar()
  })
  inp.addEventListener('input', () => { digitando = true; ativo = -1; pintar() })
  inp.addEventListener('blur', () => setTimeout(fechar, 150))
  inp.addEventListener('keydown', ev => {
    const ops = filtradas()
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      ev.preventDefault()
      if (!lista.classList.contains('open')) { pintar(); return }
      ativo = Math.max(0, Math.min(ops.length - 1, ativo + (ev.key === 'ArrowDown' ? 1 : -1)))
      pintar()
    } else if (ev.key === 'Enter' && lista.classList.contains('open')) {
      ev.preventDefault()
      const o = ops[ativo >= 0 ? ativo : 0]
      if (o) { escolher(o.value); inp.blur() }
    } else if (ev.key === 'Escape' && lista.classList.contains('open')) {
      ev.stopPropagation()
      fechar()
      inp.blur()
    }
  })
  // mousedown, e não click: acontece ANTES do blur que fecharia a lista.
  lista.addEventListener('mousedown', ev => {
    const item = ev.target.closest('.ac-item')
    if (!item) return
    ev.preventDefault()
    const o = filtradas()[Number(item.dataset.i)]
    if (o) { escolher(o.value); inp.blur() }
  })
  limpar.addEventListener('click', () => { escolher(''); inp.focus() })

  // O QUE O CÓDIGO GRAVA NO SELECT APARECE NO CAMPO. Atribuir `sel.value` não
  // dispara evento nenhum, então a atribuição é interceptada NESTE select.
  const valorNativo = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value')
  const indiceNativo = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex')
  Object.defineProperty(sel, 'value', { configurable: true, get() { return valorNativo.get.call(this) },
    set(v) { valorNativo.set.call(this, v); sincronizar() } })
  Object.defineProperty(sel, 'selectedIndex', { configurable: true, get() { return indiceNativo.get.call(this) },
    set(v) { indiceNativo.set.call(this, v); sincronizar() } })
  // Opções trocadas (innerHTML) ou campo travado/destravado.
  new MutationObserver(() => { sincronizar(); if (lista.classList.contains('open')) pintar() })
    .observe(sel, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'selected'] })
  sel.addEventListener('change', sincronizar)

  sincronizar()
}

/**
 * A partir de quantas opções um select ganha a pesquisa SOZINHO, sem
 * `data-combo` (24/10/2026: "tem que ter pesquisar em combos grandes como o de
 * bairro"). Abaixo disso a lista nativa se lê de uma olhada. `data-sem-combo`
 * deixa um select de fora; múltipla escolha e lista aberta (size) não mudam.
 */
const COMBO_MINIMO_OPCOES = 12

/** O select vira combobox: marcado com data-combo, ou grande o bastante. @param {HTMLSelectElement} sel */
function talvezCombo(sel) {
  if (sel.dataset.comboPronto || sel.dataset.semCombo !== undefined || sel.multiple || sel.size > 1) return
  if (sel.dataset.combo !== undefined || sel.options.length >= COMBO_MINIMO_OPCOES) comboDeSelect(sel)
}

/** Veste os selects de um trecho da página que pedem combobox. @param {ParentNode} [raiz] */
function vestirCombos(raiz = document) {
  raiz.querySelectorAll?.('select').forEach(talvezCombo)
  if (raiz instanceof HTMLSelectElement) talvezCombo(raiz)
}

// Os que já estão na página, os que as telas montarem depois (janelas e
// listas desenhadas em JavaScript) e os que CRESCEM depois — a lista de
// bairros nasce só com "— escolha —" e recebe as opções quando chega do
// servidor: aí o select passa do limite e ganha a pesquisa.
document.addEventListener('DOMContentLoaded', () => {
  vestirCombos()
  new MutationObserver(mudancas => {
    for (const m of mudancas) {
      if (m.target instanceof HTMLSelectElement) talvezCombo(m.target)
      else if (m.target.parentElement instanceof HTMLSelectElement) talvezCombo(m.target.parentElement)   // <optgroup>
      for (const no of m.addedNodes) if (no.nodeType === 1 && no.tagName !== 'OPTION') vestirCombos(no)
    }
  }).observe(document.body, { childList: true, subtree: true })
})

// ── CPF / CNPJ ───────────────────────────────────────────────

/**
 * CPF ou CNPJ de verdade: tamanho certo e dígitos verificadores certos. A
 * mesma conta do servidor (App\\Rules\\CpfCnpj), para o aviso sair na hora.
 * @param {string} valor com ou sem pontuação
 * @returns {''|'cpf'|'cnpj'|'incompleto'} vazio se está certo (ou em branco)
 */
function erroDeCpfCnpj(valor) {
  const n = String(valor ?? '').replace(/\D/g, '')
  if (!n) return ''
  const repetido = /^(\d)\1+$/.test(n)
  if (n.length === 11) {
    if (repetido) return 'cpf'
    for (let t = 9; t < 11; t++) {
      let soma = 0
      for (let i = 0; i < t; i++) soma += Number(n[i]) * (t + 1 - i)
      if (Number(n[t]) !== ((10 * soma) % 11) % 10) return 'cpf'
    }
    return ''
  }
  if (n.length === 14) {
    if (repetido) return 'cnpj'
    for (const [pos, pesos] of [[12, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]], [13, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]]]) {
      const resto = pesos.reduce((s, p, i) => s + Number(n[i]) * p, 0) % 11
      if (Number(n[pos]) !== (resto < 2 ? 0 : 11 - resto)) return 'cnpj'
    }
    return ''
  }
  return 'incompleto'
}

const MSG_CPF_CNPJ = {
  cpf: 'CPF incorreto',
  cnpj: 'CNPJ incorreto',
  incompleto: 'CPF ou CNPJ incompleto',
}

/**
 * Confere o CPF/CNPJ de um campo e MOSTRA o erro nele, com o alerta de campo
 * do sistema: vermelho, e o balão "CPF incorreto". Usado ao sair do campo
 * (sem roubar o foco) e antes de gravar.
 * @param {HTMLInputElement} inp
 * @returns {boolean} se o campo está certo (ou em branco)
 */
function conferirCpfCnpjCampo(inp) {
  if (!inp) return true
  const erro = erroDeCpfCnpj(inp.value)
  if (!erro) { limparCampoInvalido(inp.id); return true }
  marcarCampoInvalido(inp.id, MSG_CPF_CNPJ[erro], { focar: false })
  // O alerta de campo sai a cada tecla; o de CPF só sai quando o número fica
  // certo — então a marcação é refeita enquanto ele continuar errado.
  inp.removeEventListener('input', inp._limparAlerta)
  return false
}

/** Máscara de CPF (até 11 dígitos) ou CNPJ (daí em diante), enquanto se digita. */
function mascararCpfCnpj(inp) {
  const n = inp.value.replace(/\D/g, '').slice(0, 14)
  inp.value = n.length <= 11
    ? n.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d{1,2})$/, '.$1-$2')
    : n.replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3')
       .replace(/\.(\d{3})(\d)/, '.$1/$2').replace(/(\d{4})(\d{1,2})$/, '$1-$2')
  // Corrigindo, o alerta sai assim que o número fica certo.
  if (inp.getAttribute('aria-invalid') === 'true' && !erroDeCpfCnpj(inp.value)) limparCampoInvalido(inp.id)
}

// ── TELEFONE E E-MAIL ────────────────────────────────────────

const _EMAIL = /^[^\s@]+@[^\s@.]+(\.[^\s@.]+)+$/

/** (00) 0000-0000 ou (00) 00000-0000. @param {string} v */
function fmtTelefone(v) {
  const n = String(v ?? '').replace(/\D/g, '').slice(0, 11)
  if (n.length <= 2) return n
  const corte = n.length > 10 ? 7 : 6
  return '(' + n.slice(0, 2) + ') ' + n.slice(2, corte) + (n.length > corte ? '-' + n.slice(corte) : '')
}

/** Campo que aceita telefone OU e-mail: só põe a máscara enquanto houver só número. @param {HTMLInputElement} inp */
function mascararContato(inp) {
  if (!/[^\d\s()-]/.test(inp.value)) inp.value = fmtTelefone(inp.value)
}

/** A mesma regra do servidor (App\\Rules\\TelefoneOuEmail). @returns {string} vazio se está certo ou em branco */
function erroDeContato(valor) {
  const v = String(valor ?? '').trim()
  if (!v) return ''
  if (v.includes('@')) return _EMAIL.test(v) ? '' : 'E-mail incorreto'
  return !/[^\d\s()+.-]/.test(v) && /^[1-9][1-9](\d{8}|9\d{8})$/.test(v.replace(/\D/g, '')) ? '' : 'Informe o telefone com DDD, ou um e-mail'
}

/** Confere ao sair do campo e mostra o erro nele. @param {HTMLInputElement} inp @returns {boolean} */
function conferirContatoCampo(inp) { return _mostrarErroCampo(inp, erroDeContato(inp.value)) }
/** @param {HTMLInputElement} inp @returns {boolean} */
function conferirEmailCampo(inp) { const v = inp.value.trim(); return _mostrarErroCampo(inp, !v || _EMAIL.test(v) ? '' : 'E-mail incorreto') }
function _mostrarErroCampo(inp, erro) {
  if (!erro) { limparCampoInvalido(inp.id); return true }
  marcarCampoInvalido(inp.id, erro, { focar: false })
  return false
}

// ── CONSULTA DE CNPJ ─────────────────────────────────────────

/**
 * Consulta o CNPJ de um campo e preenche os outros. Enquanto espera, o próprio
 * campo diz; depois, mostra embaixo a situação na Receita e o nome fantasia.
 *
 * O dado da Receita SUBSTITUI o que estava no campo (pode ser o de outra
 * empresa), mas nunca em silêncio: o campo trocado fica marcado até ser
 * editado, e o aviso diz o que havia. Tudo continua editável, e sem consulta
 * (não achou, fora do ar, muitas consultas) preenche-se à mão.
 *
 * @param {HTMLInputElement} inp
 * @param {Object<string,[string,string]>} campos id → [rótulo, chave da resposta]
 * @param {{soVazios?:string[]}} [op] soVazios: ids que só se preenchem se estiverem vazios
 * @returns {Promise<Object|null>}
 */
async function consultarCnpj(inp, campos, op = {}) {
  const digitos = inp.value.replace(/\D/g, '')
  if (digitos.length !== 14 || erroDeCpfCnpj(digitos) || inp.dataset.cnpjConsultado === digitos) return null
  inp.dataset.cnpjConsultado = digitos
  const nota = _notaDoCnpj(inp)
  nota.className = 'cnpj-nota buscando'; nota.textContent = 'Consultando a Receita…'
  const falhou = msg => {
    // Falha não conta como consultado: sair do campo de novo tenta outra vez.
    delete inp.dataset.cnpjConsultado
    nota.className = 'cnpj-nota erro'; nota.textContent = msg
    return null
  }
  let d
  try {
    const r = await fetch('/api/cnpj/' + digitos, { headers: { Accept: 'application/json' } })
    d = await r.json().catch(() => ({}))
    if (!r.ok) return falhou(r.status === 429 ? 'Muitas consultas em pouco tempo. Aguarde um minuto ou preencha manualmente.' : d.message || 'Não foi possível consultar o CNPJ. Preencha manualmente.')
  } catch { return falhou('Sem conexão para consultar o CNPJ. Preencha manualmente.') }
  // Trocou o CNPJ enquanto a resposta vinha: ela já não é deste campo.
  if (inp.value.replace(/\D/g, '') !== digitos) return null

  const trocados = []
  for (const [id, [rotulo, chave]] of Object.entries(campos)) {
    const el = document.getElementById(id)
    const novo = String(d[chave] ?? '').trim()
    if (!el || !novo) continue
    const antes = el.value.trim()
    el.classList.remove('campo-trocado')
    if (novo.toLowerCase() === antes.toLowerCase() || (antes && op.soVazios?.includes(id))) continue
    el.value = novo
    if (el.tagName === 'SELECT') el.dispatchEvent(new Event('change'))
    limparCampoInvalido(id)
    if (antes) {
      trocados.push(`${rotulo} (era "${antes}")`)
      el.classList.add('campo-trocado')
      el.addEventListener('input', () => el.classList.remove('campo-trocado'), { once: true })
    }
  }
  const ativa = /^ativa$/i.test(d.situacao || '')
  nota.className = 'cnpj-nota' + (d.situacao && !ativa ? ' erro' : '')
  nota.textContent = [d.situacao && 'Situação na Receita: ' + d.situacao.toLowerCase(), d.nome_fantasia && 'fantasia: ' + d.nome_fantasia,
    d.antiga && 'consulta de ' + d.consultado_em + ' (a Receita não respondeu agora)'].filter(Boolean).join(' · ')
  if (trocados.length) toast(`CNPJ consultado. ${trocados.length} campo(s) já preenchido(s) foram substituídos: ${trocados.join('; ')}.`, 'aviso', { duracao: 9000 })
  return d
}

/** Formulário reaberto ou limpo por código (que não dispara `input`): a nota sai e a consulta volta a valer. */
function esquecerCnpj(id) {
  const inp = document.getElementById(id); if (!inp) return
  delete inp.dataset.cnpjConsultado
  inp.parentElement.querySelector('.cnpj-nota')?.remove()
}

/** A linha sob o campo do CNPJ; some quando o número muda. */
function _notaDoCnpj(inp) {
  let n = inp.parentElement.querySelector('.cnpj-nota')
  if (!n) {
    n = document.createElement('small'); n.setAttribute('role', 'status')
    inp.after(n)
  }
  inp.addEventListener('input', () => { n.remove(); delete inp.dataset.cnpjConsultado }, { once: true })
  return n
}
