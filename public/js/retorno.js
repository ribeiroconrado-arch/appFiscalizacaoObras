// ══════════════════════════════════════════════
// VOLTAR DE ONDE PAROU (07/12/2026)
//
// No tablet, o Android descarta da memória a página que vai para segundo
// plano (minimizar para ver outra coisa, abrir a câmera). Ao voltar, ela é
// carregada do zero: a sessão vale, mas o sistema abria no Painel, sem a tela
// e sem o que estava sendo digitado — tudo isso só existia na memória.
//
// Três partes:
//   1. ONDE ESTAVA   a aba, a posição do mapa, a ficha do lote e o registro
//                    aberto (documento, denúncia, protocolo, OS, vistoria)
//                    ficam no sessionStorage, e voltam ao recarregar.
//   2. O QUE DIGITAVA o formulário ainda não gravado ganha uma cópia
//                    automática (ao digitar e ao sair do aplicativo). Volta
//                    preenchido, com o aviso e um "Descartar".
//   3. MEMÓRIA       ao ir para segundo plano, solta os lotes do mapa que
//                    estão fora da vista: página mais leve é descartada menos.
//
// sessionStorage: só desta aba, deste aparelho; some ao fechar a aba. Nada vai
// ao servidor. Vale por 30 minutos, para o mesmo usuário, no mesmo módulo e na
// mesma sessão de login (o token CSRF muda a cada login).
//
// Carregado por ÚLTIMO: como a ponte da vistoria, redefine funções globais
// (abrirFormDoc, irPara, fModalBtn…) por envoltórios, e quem as chama não
// precisa saber.
// ══════════════════════════════════════════════

window.Retorno = (() => {
  const CHAVE = 'geurb:retorno'
  const VALIDADE_MS = 30 * 60 * 1000
  let restaurando = false
  let vistaPendente = null
  let relogio = null

  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || ''

  function ler() {
    try { return JSON.parse(sessionStorage.getItem(CHAVE) || 'null') } catch { return null }
  }
  function gravar(s) {
    try {
      s.t = Date.now(); s.uid = window.USUARIO_ID; s.modulo = window.MODULO; s.csrf = csrf()
      sessionStorage.setItem(CHAVE, JSON.stringify(s))
    } catch { /* cota cheia ou armazenamento bloqueado: segue sem */ }
  }
  function mudar(fn) {
    const s = ler() || {}
    fn(s)
    gravar(s)
  }
  function apagar() { try { sessionStorage.removeItem(CHAVE) } catch { /* nada */ } }

  // ── CAMPOS DE UM FORMULÁRIO ──

  /** Valores de todos os campos com id (e os rádios, pelo nome) dentro de `raiz`. */
  function lerCampos(raiz) {
    const c = {}, r = {}
    raiz.querySelectorAll('input[id], select[id], textarea[id]').forEach(e => {
      if (['file', 'password', 'button', 'submit', 'radio'].includes(e.type)) return
      c[e.id] = e.type === 'checkbox' ? { marcado: e.checked } : e.value
    })
    raiz.querySelectorAll('input[type="radio"][name]:checked').forEach(e => { r[e.name] = e.value })
    return { c, r }
  }

  /**
   * Devolve os valores. Select cuja opção ainda não chegou (a lista vem depois,
   * da lei escolhida) guarda o valor em `data-valor` — o padrão que os selects
   * de Posturas já seguem para aplicar quando as opções chegam.
   */
  function porCampos(raiz, { c = {}, r = {} }) {
    for (const [id, v] of Object.entries(c)) {
      const e = raiz.querySelector('#' + CSS.escape(id))
      if (!e) continue
      if (v && typeof v === 'object') { e.checked = !!v.marcado; continue }
      if (e.tagName === 'SELECT' && ![...e.options].some(o => o.value === v)) { e.dataset.valor = v; continue }
      e.value = v
    }
    for (const [nome, v] of Object.entries(r)) {
      raiz.querySelectorAll(`input[type="radio"][name="${CSS.escape(nome)}"]`).forEach(e => { e.checked = e.value === v })
    }
  }

  // ── OS FORMULÁRIOS ──
  // Cada um diz: em que janela vive, quando aceita cópia, o que guardar além
  // dos campos, como abrir de novo e como terminar de aplicar a cópia.

  const g = id => document.getElementById(id)

  const FORMS = {
    doc: {
      modal: 'm-doc',
      editavel: () => fdState.estado === 'novo' || fdState.editando || fdState.estado === 'rascunho',
      extra: () => ({
        aba: fdState.aba,
        editando: !!fdState.editando,
        fd: {
          artigos: fdState.artigos, multiplicadores: fdState.multiplicadores, lote: fdState.lote,
          vistoriaId: fdState.vistoriaId ?? null, vgVistoriaId: fdState.vgVistoriaId ?? null,
          denunciaId: fdState.denunciaId ?? null, denunciaProtocolo: fdState.denunciaProtocolo ?? null,
          origemId: fdState.origemId ?? null, origemRotulo: fdState.origemRotulo ?? null,
          origemOsId: fdState.origemOsId ?? null, origemOsRotulo: fdState.origemOsRotulo ?? null,
          reincidenciaId: fdState.reincidenciaId ?? null, reincidenciaNumero: fdState.reincidenciaNumero ?? null,
          reincidenciaFator: fdState.reincidenciaFator ?? null,
        },
        itens: typeof _itensDoDoc === 'function' && g('nd-itens') ? _itensDoDoc() : [],
      }),
      async abrir(a, rascunho) {
        if (a.id) {
          await abrirDocumento(a.id)
          if (rascunho?.extra?.editando && fdState.estado === 'gravado' && typeof editarDoc === 'function') editarDoc()
        } else {
          await abrirFormDoc({ lote: a.lote || null, tipoInicial: a.tipoInicial || null })
        }
      },
      aplicar(r) {
        const ex = r.extra || {}
        Object.assign(fdState, ex.fd || {})
        porCampos(g('m-doc'), r)
        trocarTipoDoc()
        syncDataDoc()
        if (g('nd-itens') && typeof adicionarItemDoc === 'function') {
          g('nd-itens').innerHTML = ''
          ;(ex.itens || []).forEach(adicionarItemDoc)
        }
        if (g('nd-gps-lat')?.value && typeof _marcarGpsDoc === 'function') {
          _marcarGpsDoc({ lat: Number(g('nd-gps-lat').value), lon: Number(g('nd-gps-lng').value), prec: g('nd-gps-prec').value ? Number(g('nd-gps-prec').value) : null })
        }
        if (g('nd-mesmo-endereco') && typeof mesmoEnderecoDoc === 'function') mesmoEnderecoDoc(g('nd-mesmo-endereco').checked)
        renderImovelDoc()
        trocarLeiDoc()
        if (typeof aplicarPosturasDoc === 'function') aplicarPosturasDoc()
        fdState.sujo = true
        if (ex.aba) irAbaDoc(ex.aba)
      },
    },
    den: {
      modal: 'm-den',
      editavel: () => true,
      extra: () => ({ fonte: dnState.fonte }),
      async abrir(a) {
        if (a.id) { await abrirDenuncia(a.id); editarDenuncia() } else novaDenuncia()
      },
      aplicar(r) {
        porCampos(g('m-den'), r)
        if (r.extra?.fonte) fonteDen(r.extra.fonte)
        if (g('dn-lat').value) _dnMarcarGps({ lat: Number(g('dn-lat').value), lon: Number(g('dn-lng').value), prec: g('dn-prec').value ? Number(g('dn-prec').value) : null })
      },
    },
    proto: {
      modal: 'm-novo-proto',
      editavel: () => true,
      extra: () => ({ imovel: g('np-imovel')?.textContent || '' }),
      abrir(a) { novoProtocolo(a.tipoProto || null) },
      aplicar(r) {
        porCampos(g('m-novo-proto'), r)
        if (r.extra?.imovel && g('np-imovel')) g('np-imovel').textContent = r.extra.imovel
        if (typeof ajustarFormProtocolo === 'function') ajustarFormProtocolo()
        if (typeof atualizarDisplayData === 'function') atualizarDisplayData(g('np-data'))
      },
    },
    os: {
      modal: 'm-os-nova',
      editavel: () => true,
      extra: () => ({
        designados: [...(osState.designados || [])], jornadas: osState.jornadas,
        natureza: osState.natureza, regime: osState.regime, prioridade: osState.prioridade,
      }),
      abrir() { return novaOs() },
      aplicar(r) {
        porCampos(g('m-os-nova'), r)
        const ex = r.extra || {}
        Object.assign(osState, { jornadas: ex.jornadas || [], natureza: ex.natureza, regime: ex.regime, prioridade: ex.prioridade })
        osState.designados = new Set(ex.designados || [])
        pintarOs()
        renderJornadas()
      },
    },
  }

  // ── A CÓPIA AUTOMÁTICA ──

  /** Grava agora a cópia do formulário aberto, se ele aceita. */
  function copiarAgora() {
    clearTimeout(relogio)
    const s = ler()
    const a = s?.aberto
    const f = a && FORMS[a.form]
    if (!f || !g(f.modal)?.classList.contains('open')) return
    try {
      if (!f.editavel()) { if (s.rascunho) mudar(x => { delete x.rascunho }); return }
      const campos = lerCampos(g(f.modal))
      mudar(x => { x.rascunho = { form: a.form, ...campos, extra: f.extra() } })
    } catch (e) { console.warn('retorno: cópia não gravada', e) }
  }
  function copiarLogo() {
    clearTimeout(relogio)
    relogio = setTimeout(copiarAgora, 700)
  }
  // Digitar, escolher e clicar (artigo incluído, fonte da denúncia) dentro de
  // uma janela de formulário agenda a cópia.
  for (const ev of ['input', 'change', 'click']) {
    document.addEventListener(ev, e => {
      const a = ler()?.aberto
      const f = a && FORMS[a.form]
      if (f && e.target.closest?.('#' + f.modal)) copiarLogo()
    }, true)
  }

  // ── O QUE ESTÁ ABERTO ──

  function abriu(aberto) {
    mudar(s => {
      // Trocar de registro descarta a cópia do anterior.
      if (s.rascunho && (!aberto || s.rascunho.form !== aberto.form || (s.aberto?.id ?? null) !== (aberto.id ?? null))) delete s.rascunho
      s.aberto = aberto
    })
  }
  function fechou(modal) {
    const s = ler()
    if (!s) return
    if (modal === 'm-ficha' && s.ficha) mudar(x => { delete x.ficha })
    if (s.aberto?.modal === modal) mudar(x => { delete x.aberto; delete x.rascunho })
  }

  // ── ENVOLTÓRIOS ──

  function envolver(nome, depois) {
    const orig = window[nome]
    if (typeof orig !== 'function') return
    window[nome] = function (...args) {
      const r = orig.apply(this, args)
      if (r && typeof r.then === 'function') return r.then(v => { try { depois(args, v) } catch (e) { console.warn(e) } return v })
      try { depois(args, r) } catch (e) { console.warn(e) }
      return r
    }
  }
  function envolverAntes(nome, antes) {
    const orig = window[nome]
    if (typeof orig !== 'function') return
    window[nome] = function (...args) { try { antes(args) } catch (e) { console.warn(e) } return orig.apply(this, args) }
  }

  function instalar() {
    envolver('irPara', ([destino]) => mudar(s => { s.tela = destino }))
    envolverAntes('fModalBtn', ([id]) => fechou(id))

    envolver('abrirFicha', ([feicao]) => {
      const p = feicao?.properties
      if (p?.id != null) mudar(s => { s.ficha = { props: p, sub: null } })
    })
    envolver('subFicha', ([nome]) => mudar(s => { if (s.ficha) s.ficha.sub = nome }))

    envolver('abrirFormDoc', ([op = {}]) => abriu({
      form: 'doc', modal: 'm-doc', id: fdState.id || null,
      lote: op.documento ? null : (op.lote || null), tipoInicial: op.tipoInicial || null,
    }))
    envolver('aposSalvarDoc', () => mudar(s => {
      if (s.aberto?.form === 'doc') s.aberto.id = fdState.id
      delete s.rascunho
    }))

    envolver('abrirDenuncia', ([id]) => abriu({ modal: 'm-den-ver', ver: 'den', id }))
    envolver('novaDenuncia', () => abriu({ form: 'den', modal: 'm-den', id: null }))
    envolver('editarDenuncia', () => abriu({ form: 'den', modal: 'm-den', id: dnState.ficha?.id ?? null }))

    envolver('abrirProtocolo', ([id]) => abriu({ modal: 'm-proto', ver: 'proto', id }))
    envolver('novoProtocolo', ([tipo]) => abriu({ form: 'proto', modal: 'm-novo-proto', id: null, tipoProto: tipo || null }))

    envolver('abrirOs', ([id]) => abriu({ modal: 'm-os', ver: 'os', id }))
    envolver('novaOs', () => abriu({ form: 'os', modal: 'm-os-nova', id: null }))

    // Vistoria: a janela não é modal. A nova ganha o id quando é criada, e a
    // página da vistoria (no iframe) avisa por Retorno.vistoria(id).
    envolver('irParaVistoriaGuiada', ([p = {}]) => abriu({ ver: 'vg-nova', modal: null, p }))
    envolver('abrirVistoriaGuiada', ([id]) => abriu({ ver: 'vg', modal: null, id: Number(id) }))
    envolverAntes('fecharJanelaVistoria', () => {
      const a = ler()?.aberto
      if (a?.ver === 'vg' || a?.ver === 'vg-nova') mudar(s => { delete s.aberto })
    })

    // A vista do mapa: guardada a cada parada; devolvida no lugar do
    // enquadramento da base, que só acontece na primeira vez que o mapa aparece.
    envolver('enquadrarBase', () => {
      if (vistaPendente && mapaState.obj) { mapaState.obj.setView([vistaPendente.lat, vistaPendente.lng], vistaPendente.z); vistaPendente = null }
    })
  }

  /** O mapa só existe depois do bootstrap: a vista passa a ser guardada daí. */
  function vigiarMapa() {
    mapaState?.obj?.on('moveend', () => {
      if (!mapaState.pronto || !mapaVisivel()) return
      const c = mapaState.obj.getCenter()
      mudar(s => { s.mapa = { lat: +c.lat.toFixed(6), lng: +c.lng.toFixed(6), z: mapaState.obj.getZoom() } })
    })
  }

  // ── SEGUNDO PLANO ──

  /** Tira do mapa e da memória os lotes fora da vista (os protegidos ficam). */
  function aliviarMemoria() {
    try {
      if (typeof state === 'undefined' || !state.blocos?.size || !mapaState?.obj) return
      let manter = new Set()
      if (mapaVisivel()) {
        const b = mapaState.obj.getBounds().pad(0.1)
        manter = new Set(blocosDoRetangulo({ oeste: b.getWest(), sul: b.getSouth(), leste: b.getEast(), norte: b.getNorth() }, tamanhoDoBloco()))
      }
      const candidatos = new Set()
      for (const k of [...state.blocos.keys()]) {
        if (manter.has(k)) continue
        state.blocos.get(k).forEach(id => candidatos.add(id))
        state.blocos.delete(k)
        state.blocosTruncados?.delete(k)
      }
      const protegidos = lotesProtegidos()
      const sair = [...candidatos].filter(id => !protegidos.has(id)
        && ![...state.blocos.values()].some(ids => ids.has(id)))
      if (sair.length) removerLotesDoMapa(sair)
    } catch (e) { console.warn('retorno: memória não aliviada', e) }
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState !== 'hidden') return
    copiarAgora()
    mudar(() => {})   // renova a hora: o prazo de 30 min conta da saída
    aliviarMemoria()
  })
  window.addEventListener('pagehide', copiarAgora)

  // ── VOLTAR ──

  function aviso(texto, { descartar } = {}) {
    document.querySelector('.retorno-aviso')?.remove()
    const el = document.createElement('div')
    el.className = 'retorno-aviso'
    el.setAttribute('role', 'status')
    el.innerHTML = `<span>${esc(texto)}</span>`
      + (descartar ? '<button type="button" class="btn" data-r="descartar">Descartar</button>' : '')
      + '<button type="button" class="retorno-x" data-r="x" aria-label="Fechar aviso">&times;</button>'
    el.addEventListener('click', e => {
      const b = e.target.closest('[data-r]')
      if (!b) return
      el.remove()
      if (b.dataset.r === 'descartar') descartar()
    })
    document.body.appendChild(el)
    setTimeout(() => el.remove(), 15000)
  }

  async function retomar() {
    const s = ler()
    if (!s) return
    const valido = Date.now() - (s.t || 0) < VALIDADE_MS && s.uid === window.USUARIO_ID
      && s.modulo === window.MODULO && s.csrf === csrf()
    if (!valido) { apagar(); return }
    // Chegou por um endereço que já diz o que abrir (?vg_doc=…): ele manda.
    if (location.search) return

    restaurando = true
    let voltou = false
    try {
      if (s.mapa) vistaPendente = s.mapa
      if (s.tela && s.tela !== 'painel' && g('t-' + s.tela) && document.querySelector(`.aba[data-destino="${s.tela}"]`)) {
        irPara(s.tela)
        voltou = true
      }
      const a = s.aberto
      const r = s.rascunho
      if (a?.form && FORMS[a.form]) {
        const f = FORMS[a.form]
        await f.abrir(a, r)
        voltou = true
        if (r?.form === a.form && g(f.modal)?.classList.contains('open') && f.editavel()) {
          f.aplicar(r)
          mudar(x => { x.rascunho = r })
          aviso('Recuperamos o que você estava preenchendo.', {
            descartar: async () => {
              mudar(x => { delete x.rascunho })
              restaurando = true
              try { await f.abrir(a, null) } finally { restaurando = false }
            },
          })
          return
        }
      } else if (a?.ver === 'doc' || (a?.form === 'doc' && a.id)) {
        await abrirDocumento(a.id); voltou = true
      } else if (a?.ver === 'den') { await abrirDenuncia(a.id); voltou = true }
      else if (a?.ver === 'proto') { await abrirProtocolo(a.id); voltou = true }
      else if (a?.ver === 'os') { await abrirOs(a.id); voltou = true }
      else if (a?.ver === 'vg' && a.id) { abrirVistoriaGuiada(a.id); voltou = true }
      else if (a?.ver === 'vg-nova') { irParaVistoriaGuiada(a.p || {}); voltou = true }
      else if (s.ficha?.props) {
        abrirFichaPorLote(s.ficha.props)
        if (s.ficha.sub) subFicha(s.ficha.sub)
        voltou = true
      }
      if (voltou) aviso('Voltamos para onde você estava.')
    } catch (e) {
      console.warn('retorno: não deu para voltar', e)
    } finally {
      restaurando = false
    }
  }

  instalar()
  // Depois do resto da página montar (bootstrap, opções da Documentos).
  window.addEventListener('load', () => { vigiarMapa(); setTimeout(retomar, 400) })

  return {
    /** A página da vistoria (no iframe) avisa o id quando abre ou cria uma. */
    vistoria(id) { if (id) abriu({ ver: 'vg', modal: null, id: Number(id) }) },
  }
})()
