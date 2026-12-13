/**
 * O PDF NA PRÓPRIA TELA (13/12/2026), com Fechar sempre à vista.
 *
 * Os PDFs do sistema abriam em outra aba. Com o sistema instalado na tela
 * inicial do celular não existe aba: o PDF tomava a tela, sem voltar. Aqui ele
 * abre por cima, as folhas uma embaixo da outra, com zoom e enviar.
 *
 * Nasceu no relatório da vistoria e passou a servir a tudo: notificações,
 * autos, consulta de imóveis, conferências, defesa. No computador, o que abria
 * em outra aba continua abrindo (o navegador de lá imprime e baixa melhor);
 * `abrirOuAba` e `link` decidem. Estilo em visor-pdf.css.
 */
const VisorPdf = (() => {
  const PDFJS = '/vendor/pdfjs-3.11.174/'
  const svg = d => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${d}</svg>`
  const toque = () => matchMedia('(pointer:coarse)').matches || matchMedia('(display-mode:standalone)').matches || navigator.standalone === true
  let libP = null, A = null   // A: o aberto { d, doc, arq, zoom, obs, url, foco, montado }

  function leitor() {
    if (window.pdfjsLib) return Promise.resolve(window.pdfjsLib)
    if (!libP) {
      libP = new Promise((ok, falha) => {
        const s = document.createElement('script'); s.src = PDFJS + 'pdf.min.js'
        s.onload = () => { if (!window.pdfjsLib) return falha(new Error('pdfjs')); pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS + 'pdf.worker.min.js'; ok(window.pdfjsLib) }
        s.onerror = () => falha(new Error('pdfjs'))
        document.head.appendChild(s)
      })
      libP.catch(() => { libP = null })
    }
    return libP
  }
  /** Canvas descartado é zerado na hora: o Safari soma a memória de todos e passa a recusar os novos. */
  const soltar = cv => { cv.remove(); cv.width = cv.height = 0 }
  const erro = (texto, r) => Object.assign(new Error(texto), { paraTela: true, status: r?.status })

  /** @param {{url:string, titulo:string, nome?:string}} op nome: o do arquivo ao enviar ou baixar, sem extensão */
  async function abrir({ url, titulo, nome }) {
    fechar()
    const d = document.createElement('div'); d.className = 'vpdf'
    d.setAttribute('role', 'dialog'); d.setAttribute('aria-modal', 'true'); d.setAttribute('aria-label', titulo)
    d.innerHTML = `<div class="vpdf-barra"><b></b>
        <span class="vpdf-zoom" hidden><button type="button" data-v="menos" aria-label="Afastar" title="Afastar">${svg('<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5M8 11h6"/>')}</button><button type="button" data-v="mais" aria-label="Aproximar" title="Aproximar">${svg('<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5M11 8v6M8 11h6"/>')}</button></span>
        <button type="button" class="vpdf-bt" data-v="enviar" hidden>Enviar</button>
        <a class="vpdf-bt" data-v="aba" hidden>Baixar</a>
        <button type="button" class="vpdf-bt vpdf-fechar" data-v="fechar">${svg('<path d="M6 6l12 12M18 6 6 18"/>')}Fechar</button></div>
      <div class="vpdf-corpo"><div class="vpdf-aviso">Abrindo…</div></div>`
    d.querySelector('b').textContent = titulo
    const meu = A = { d, zoom: 1, foco: document.activeElement }
    document.body.appendChild(d)
    d.addEventListener('click', e => {
      const a = e.target.closest('[data-v]')?.dataset.v
      if (a === 'fechar') fechar()
      else if (a === 'mais') zoom(1)
      else if (a === 'menos') zoom(-1)
      else if (a === 'enviar') enviar()
    })
    d.querySelector('[data-v=fechar]').focus()
    try {
      const r = await fetch(url)
      if (r.status === 429) throw erro('Muitos arquivos em pouco tempo. Espere um minuto e tente de novo.', r)
      if (r.status === 403) throw erro('Você não tem permissão para abrir este arquivo.', r)
      if (!r.ok) throw erro('Não foi possível gerar este arquivo.', r)
      const blob = await r.blob(), img = blob.type.startsWith('image/')
      // A sessão vencida responde com a tela de entrada, não com o arquivo.
      if (!img && !blob.type.includes('pdf')) throw erro(/\/entrar$/.test(new URL(r.url).pathname) ? 'Sua sessão terminou. Feche e entre de novo no sistema.' : 'Não foi possível gerar este arquivo.', r)
      if (A !== meu) return
      const ext = img ? '.' + (blob.type.split('/')[1] || 'jpg').replace('jpeg', 'jpg') : '.pdf'
      meu.arq = new File([blob], (nome || titulo).replace(/\.(pdf|jpe?g|png|webp)$/i, '').replace(/[\\/:*?"<>| ]+/g, '-') + ext, { type: blob.type })
      meu.url = URL.createObjectURL(blob)
      // No celular e no tablet, o menu do aparelho (enviar, salvar, imprimir);
      // no computador, a aba do navegador, que imprime e baixa.
      const aba = d.querySelector('[data-v=aba]')
      if (toque() && navigator.canShare?.({ files: [meu.arq] })) d.querySelector('[data-v=enviar]').hidden = false
      else if (toque()) { aba.href = meu.url; aba.download = meu.arq.name; aba.hidden = false }
      else { aba.href = url; aba.target = '_blank'; aba.rel = 'noopener'; aba.textContent = 'Imprimir'; aba.title = 'Abrir em outra aba, para imprimir ou baixar'; aba.hidden = false }
      if (img) {
        const el = new Image(); el.className = 'vpdf-img'; el.alt = titulo; el.src = meu.url
        d.querySelector('.vpdf-corpo').replaceChildren(el)
        return
      }
      const lib = await leitor()
      const doc = await lib.getDocument({ data: await blob.arrayBuffer() }).promise
      if (A !== meu) { doc.destroy(); return }
      meu.doc = doc
      d.querySelector('.vpdf-zoom').hidden = false
      await folhas()
    } catch (e) {
      console.warn('visor', e)
      if (A !== meu) return
      const av = document.createElement('div'); av.className = 'vpdf-aviso'
      av.textContent = e.paraTela ? e.message : 'Não foi possível abrir o arquivo. Confira a internet e tente de novo.'
      d.querySelector('.vpdf-corpo').replaceChildren(av)
    }
  }

  /** Uma moldura por folha; a folha só é desenhada perto de aparecer, e solta a memória ao se afastar. */
  async function folhas() {
    const meu = A, corpo = meu.d.querySelector('.vpdf-corpo')
    const meio = corpo.scrollHeight ? (corpo.scrollTop + corpo.clientHeight / 2) / corpo.scrollHeight : 0
    const vez = meu.vez = (meu.vez || 0) + 1
    const pags = await Promise.all(Array.from({ length: meu.doc.numPages }, (_, i) => meu.doc.getPage(i + 1)))
    if (A !== meu || meu.vez !== vez) return
    meu.obs?.disconnect()
    corpo.querySelectorAll('canvas').forEach(soltar)
    const larg = Math.min(corpo.clientWidth - 16, 900) * meu.zoom
    corpo.innerHTML = pags.map((p, i) => { const b = p.getViewport({ scale: 1 })
      return `<div class="vpdf-folha" data-i="${i}" style="width:${larg}px;height:${larg * b.height / b.width}px" role="img" aria-label="Folha ${i + 1} de ${pags.length}"></div>` }).join('')
    if (meu.montado) { corpo.scrollTop = meio * corpo.scrollHeight - corpo.clientHeight / 2; corpo.scrollLeft = (corpo.scrollWidth - corpo.clientWidth) / 2 }
    meu.montado = true
    meu.obs = new IntersectionObserver(vs => vs.forEach(({ target: f, isIntersecting }) => {
      if (!isIntersecting) { f._t?.cancel(); f.querySelectorAll('canvas').forEach(soltar); f._t = null; return }
      if (f._t) return
      const p = pags[+f.dataset.i], px = Math.min(larg * Math.min(window.devicePixelRatio || 1, 3), 2400)
      const vp = p.getViewport({ scale: px / p.getViewport({ scale: 1 }).width }), cv = document.createElement('canvas')
      cv.width = Math.round(vp.width); cv.height = Math.round(vp.height)
      f.appendChild(cv)
      f._t = p.render({ canvasContext: cv.getContext('2d'), viewport: vp })
      f._t.promise.catch(() => {})
    }), { root: corpo, rootMargin: '60% 0px' })
    corpo.querySelectorAll('.vpdf-folha').forEach(f => meu.obs.observe(f))
  }
  function zoom(k) {
    if (!A?.doc) return
    const passos = [1, 1.5, 2, 3], i = Math.min(passos.length - 1, Math.max(0, passos.indexOf(A.zoom) + k))
    if (passos[i] !== A.zoom) { A.zoom = passos[i]; folhas() }
  }
  async function enviar() {
    const { arq, url, d } = A
    try { await navigator.share({ files: [arq], title: arq.name }) }
    catch (e) {
      if (e.name === 'AbortError') return
      // O aparelho não enviou: sobra baixar.
      const aba = d.querySelector('[data-v=aba]'); aba.href = url; aba.download = arq.name; aba.hidden = false
      d.querySelector('[data-v=enviar]').hidden = true
    }
  }
  function fechar() {
    if (!A) return
    const { d, obs, doc, url, foco } = A
    A = null
    obs?.disconnect(); d.querySelectorAll('canvas').forEach(soltar); d.remove()
    doc?.destroy(); if (url) setTimeout(() => URL.revokeObjectURL(url), 30000)
    if (foco?.isConnected) foco.focus?.()
  }

  // Na captura e parando ali: o Esc fecha o PDF, não a janela que está atrás.
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && A) { e.stopImmediatePropagation(); fechar() } }, true)
  let t = null
  window.addEventListener('resize', () => { clearTimeout(t); t = setTimeout(() => { if (A?.montado) folhas() }, 250) })

  return {
    abrir, fechar,
    /** No celular e no tablet, aqui; no computador, em outra aba, como sempre. @returns {boolean} false se a aba foi bloqueada */
    abrirOuAba(op) { if (toque()) { abrir(op); return true } return !!window.open(op.url, '_blank') },
    /** Para <a target="_blank" onclick="return VisorPdf.link(this, 'Título')">. */
    link(a, titulo) { if (!toque()) return true; abrir({ url: a.href, titulo: titulo || a.textContent.trim() || 'Arquivo' }); return false },
  }
})()
