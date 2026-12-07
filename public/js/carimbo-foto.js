/**
 * CARIMBO DA FOTO (06/12/2026) — o mesmo desenho do carimbo dos anexos da peça
 * (documento-anexos.js › carimbarFotoAnexo), para a foto da vistoria: uma
 * etiqueta no canto inferior direito, com o brasão em cinza à esquerda e, à
 * direita, a data e a hora em destaque e as linhas que quem chama passar
 * (latitude e longitude, quadra e lote, número da vistoria, órgão).
 *
 * Antes a vistoria gravava uma faixa fina no pé da foto, que a miniatura
 * quadrada cortava nas fotos em pé — o fiscal via a foto "sem data".
 *
 * O quadro é meio transparente; cada letra leva um contorno claro fino, que
 * segura a leitura sobre foto escura.
 */
const CarimboFoto = (() => {
  const FUNDO = 0.45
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

  /**
   * Desenha o carimbo.
   * @param {CanvasRenderingContext2D} ctx
   * @param {number} w @param {number} h tamanho da foto
   * @param {{quando: Date, linhas: string[], brasao?: HTMLCanvasElement|null}} op
   */
  function desenhar(ctx, w, h, op) {
    const base = Math.min(w, h)
    const corpoG = Math.max(15, Math.round(base * 0.04)), corpoP = Math.max(11, Math.round(base * 0.024))
    const passo = corpoP * 1.38, p = Math.round(base * 0.022), margem = Math.round(base * 0.025)
    const titulo = op.quando.toLocaleDateString('pt-BR') + '  '
      + op.quando.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
    const linhas = op.linhas.filter(Boolean)

    ctx.font = `700 ${corpoG}px Arial, sans-serif`
    let larguraTexto = ctx.measureText(titulo).width
    ctx.font = `600 ${corpoP}px Arial, sans-serif`
    for (const l of linhas) larguraTexto = Math.max(larguraTexto, ctx.measureText(l).width)

    const alt = corpoG * 1.5 + linhas.length * passo + p * 1.4
    const b = op.brasao || null
    const bh = b ? Math.min(alt - p * 1.6, base * 0.15) : 0
    const bw = b ? bh * b.width / b.height : 0
    const larg = Math.min(w - margem * 2, p * (b ? 3 : 2) + bw + larguraTexto)
    const x = w - larg - margem, y = h - alt - margem, raio = Math.round(base * 0.015)
    const quadro = () => {
      ctx.beginPath(); ctx.moveTo(x + raio, y)
      ctx.arcTo(x + larg, y, x + larg, y + alt, raio); ctx.arcTo(x + larg, y + alt, x, y + alt, raio)
      ctx.arcTo(x, y + alt, x, y, raio); ctx.arcTo(x, y, x + larg, y, raio); ctx.closePath()
    }
    ctx.save()
    ctx.fillStyle = `rgba(255,255,255,${FUNDO})`; quadro(); ctx.fill()
    ctx.strokeStyle = 'rgba(30,40,36,.2)'; ctx.lineWidth = Math.max(1, base * 0.002); quadro(); ctx.stroke()
    if (b) ctx.drawImage(b, x + p, y + (alt - bh) / 2, bw, bh)
    const tx = x + p * (b ? 2 : 1) + bw
    ctx.textBaseline = 'alphabetic'; ctx.lineJoin = 'round'
    const escreve = (txt, ty, corpo, peso, cor) => {
      ctx.font = `${peso} ${corpo}px Arial, sans-serif`
      ctx.strokeStyle = 'rgba(255,255,255,.62)'; ctx.lineWidth = Math.max(2, corpo * 0.14); ctx.strokeText(txt, tx, ty)
      ctx.fillStyle = cor; ctx.fillText(txt, tx, ty)
    }
    let ty = y + p * 0.7 + corpoG
    escreve(titulo, ty, corpoG, '700', '#14201D')
    ty += corpoG * 0.5
    for (const l of linhas) { ty += passo; escreve(l, ty, corpoP, '600', '#24322F') }
    ctx.restore()
  }

  return { brasao, desenhar }
})()
