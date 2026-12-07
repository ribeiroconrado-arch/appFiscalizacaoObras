/**
 * CARIMBO DA FOTO da vistoria — o mesmo desenho dos anexos da peça
 * (documento-anexos.js: marca d'água em desenharFotoAnexo, carimbo em
 * carimbarFotoAnexo). Desde 07/12/2026 é o CLEAN: o brasão como marca d'água
 * no centro e só o texto no canto inferior direito, sem quadro.
 *
 * Antes a vistoria gravava uma faixa fina no pé da foto, que a miniatura
 * quadrada cortava nas fotos em pé — o fiscal via a foto "sem data".
 */
const CarimboFoto = (() => {
  let brasaoP = null

  /** Tira o fundo branco ligado à borda do brasão (já em cinza). */
  function _semFundo(px) {
    const { width: w, height: h, data } = px
    const LIMIAR = 236
    const fundo = i => data[i * 4 + 3] < 16 || data[i * 4] >= LIMIAR
    const visto = new Uint8Array(w * h), fila = []
    const entra = i => { if (!visto[i] && fundo(i)) { visto[i] = 1; fila.push(i) } }
    for (let x = 0; x < w; x++) { entra(x); entra((h - 1) * w + x) }
    for (let y = 0; y < h; y++) { entra(y * w); entra(y * w + w - 1) }
    while (fila.length) {
      const i = fila.pop(), x = i % w
      data[i * 4 + 3] = 0
      if (x > 0) entra(i - 1)
      if (x < w - 1) entra(i + 1)
      if (i >= w) entra(i - w)
      if (i < w * (h - 1)) entra(i + w)
    }
  }

  /**
   * O brasão do município em tons de cinza, sem fundo, uma vez por página.
   * @param {string|null} url @returns {Promise<HTMLCanvasElement|null>}
   */
  function brasao(url) {
    if (!url) return Promise.resolve(null)
    if (!brasaoP) {
      brasaoP = new Promise(ok => {
        const img = new Image()
        img.onload = () => {
          try {
            const c = document.createElement('canvas'); c.width = img.naturalWidth; c.height = img.naturalHeight
            const x = c.getContext('2d'); x.drawImage(img, 0, 0)
            const px = x.getImageData(0, 0, c.width, c.height)
            for (let i = 0; i < px.data.length; i += 4) {
              const g = 0.299 * px.data[i] + 0.587 * px.data[i + 1] + 0.114 * px.data[i + 2]
              px.data[i] = px.data[i + 1] = px.data[i + 2] = g
            }
            _semFundo(px); x.putImageData(px, 0, 0); ok(c)
          } catch { ok(null) }
        }
        img.onerror = () => ok(null)
        img.src = url
      })
    }
    return brasaoP
  }

  /** O texto cabe em `max` px? Senão, corta com reticências. */
  function _cortar(ctx, txt, max) {
    if (ctx.measureText(txt).width <= max) return txt
    let s = txt
    while (s.length > 1 && ctx.measureText(s + '…').width > max) s = s.slice(0, -1)
    return s.trimEnd() + '…'
  }

  /**
   * Desenha o carimbo CLEAN (07/12/2026, o mesmo de documento-anexos.js ›
   * carimbarFotoAnexo). Com `brasao`, ele entra como MARCA D'ÁGUA no centro
   * (cinza, 16%, metade do menor lado), e é ela que diz de quem é a foto: o
   * carimbo não repete o brasão. Texto branco à direita, no canto inferior,
   * com sombra:
   *
   *   06/11/2026 14:32              data e hora, em destaque
   *   Lot Belvedere · Qd 11 Lt 203  o local (bairro · quadra/lote, ou rua, nº · bairro)
   *   -15.553412, -54.297811        a posição, quando há
   *
   * @param {CanvasRenderingContext2D} ctx
   * @param {number} w @param {number} h tamanho da foto
   * @param {{quando: Date, local?: string|null, pos?: {lat:number, lon:number}|null, brasao?: HTMLCanvasElement|null}} op
   */
  function desenhar(ctx, w, h, op) {
    const base = Math.min(w, h)
    if (op.brasao) {
      const lado = base * 0.5, prop = op.brasao.width / op.brasao.height
      const lw = prop >= 1 ? lado : lado * prop, lh = prop >= 1 ? lado / prop : lado
      ctx.save(); ctx.globalAlpha = 0.16
      ctx.drawImage(op.brasao, (w - lw) / 2, (h - lh) / 2, lw, lh)
      ctx.restore()
    }
    const corpoG = Math.max(16, Math.round(base * 0.046))
    const corpoP = Math.max(11, Math.round(base * 0.028))
    const corpoC = Math.max(10, Math.round(base * 0.025))
    const margem = Math.round(base * 0.03), x = w - margem, maxLarg = w * 2 / 3
    const titulo = op.quando.toLocaleDateString('pt-BR') + ' '
      + op.quando.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
    const linhas = [{ txt: titulo, corpo: corpoG, peso: 700 }]
    if (op.local) linhas.push({ txt: op.local, corpo: corpoP, peso: 600 })
    if (op.pos) linhas.push({ txt: op.pos.lat.toFixed(6) + ', ' + op.pos.lon.toFixed(6), corpo: corpoC, peso: 400 })

    ctx.save()
    ctx.textAlign = 'right'; ctx.textBaseline = 'alphabetic'
    let y = h - margem
    for (let i = linhas.length - 1; i >= 0; i--) {
      const l = linhas[i]
      ctx.font = `${l.peso} ${l.corpo}px Arial, sans-serif`
      const txt = _cortar(ctx, l.txt, maxLarg)
      ctx.fillStyle = '#fff'
      ctx.shadowColor = 'rgba(0,0,0,.55)'; ctx.shadowBlur = l.corpo * 0.5; ctx.shadowOffsetY = 0
      ctx.fillText(txt, x, y)
      ctx.shadowColor = 'rgba(0,0,0,.7)'; ctx.shadowBlur = Math.max(2, l.corpo * 0.12); ctx.shadowOffsetY = Math.max(1, l.corpo * 0.05)
      ctx.fillText(txt, x, y)
      y -= l.corpo * (i === 1 ? 1.32 : 1.28)
    }
    ctx.restore()
  }

  return { brasao, desenhar }
})()
