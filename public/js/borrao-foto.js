/**
 * BORRÃO DE ROSTOS E INFORMAÇÕES SENSÍVEIS NA FOTO (07/12/2026) — para a foto da
 * vistoria por modelo (vistorias-guiadas.js), com o MESMO reconhecimento e o
 * MESMO mosaico dos anexos da peça (documento-anexos.js › acharRostosNaImagem,
 * aplicarBorroes). Lá as funções dependem do estado da tela de anexos; aqui
 * ficam soltas, para a página da vistoria, que não carrega o mapa.
 *
 * Tudo roda NO APARELHO: o reconhecedor (MediaPipe) é servido pelo próprio
 * sistema (/vendor/mediapipe-0.10.14/) e a foto não sai para lugar nenhum antes
 * de borrada. Sem o reconhecedor (sem sinal na primeira vez), tenta o do
 * navegador; sem nenhum, o borrão é só pelo toque.
 */
const BorraoFoto = (() => {
  const MP = '/vendor/mediapipe-0.10.14/'
  let detector = null

  /** O reconhecedor de rostos, carregado uma vez; falhou, tenta de novo na próxima. */
  function carregar() {
    if (!detector) {
      detector = (async () => {
        const mp = await import(MP + 'vision_bundle.js')
        const arquivos = await mp.FilesetResolver.forVisionTasks(MP + 'wasm')
        return mp.FaceDetector.createFromOptions(arquivos, {
          baseOptions: { modelAssetPath: MP + 'blaze_face_short_range.tflite' },
          runningMode: 'IMAGE',
          minDetectionConfidence: 0.5,
        })
      })()
      detector.catch(() => { detector = null })
    }
    return detector
  }

  /** Adianta o download (só baixa, não liga): no Wi-Fi da prefeitura, sai pronto para o campo. */
  function adiantar() {
    if (navigator.connection?.saveData || !window.WebAssembly) return
    for (const arq of ['vision_bundle.js', 'wasm/vision_wasm_internal.js', 'wasm/vision_wasm_internal.wasm', 'blaze_face_short_range.tflite']) {
      fetch(MP + arq).then(r => r.arrayBuffer()).catch(() => {})
    }
  }

  /**
   * A foto inteira e uma grade de recortes sobrepostos: numa foto de obra as
   * pessoas estão longe e saem pequenas; no recorte o mesmo rosto ocupa mais da
   * imagem e passa a ser reconhecido.
   */
  function recortes(w, h) {
    const lista = [{ x: 0, y: 0, w, h }]
    for (const n of [2, 3]) {
      const lw = w / n * 1.3, lh = h / n * 1.3
      for (let i = 0; i < n; i++) for (let j = 0; j < n; j++) {
        lista.push({
          x: Math.round(Math.min(w - lw, Math.max(0, i * w / n - (lw - w / n) / 2))),
          y: Math.round(Math.min(h - lh, Math.max(0, j * h / n - (lh - h / n) / 2))),
          w: Math.round(lw), h: Math.round(lh),
        })
      }
    }
    return lista
  }

  /**
   * Acha os rostos e devolve os borrões que os cobrem, em pixels da imagem já
   * no tamanho w × h; null se nenhum reconhecedor funcionou.
   * @returns {Promise<{x:number,y:number,r:number}[]|null>}
   */
  async function achar(img, w, h) {
    const base = document.createElement('canvas')
    base.width = w; base.height = h
    base.getContext('2d').drawImage(img, 0, 0, w, h)
    let caixas = null
    try {
      const d = await carregar()
      caixas = []
      const pedaco = document.createElement('canvas')
      for (const r of recortes(w, h)) {
        pedaco.width = r.w; pedaco.height = r.h
        pedaco.getContext('2d').drawImage(base, r.x, r.y, r.w, r.h, 0, 0, r.w, r.h)
        for (const det of d.detect(pedaco).detections || []) {
          const b = det.boundingBox
          if (b && b.width >= 10 && b.height >= 10) caixas.push({ x: r.x + b.originX, y: r.y + b.originY, w: b.width, h: b.height })
        }
      }
    } catch (e) {
      console.warn('Reconhecimento de rostos (MediaPipe) indisponível:', e)
      caixas = null
    }
    if (caixas === null && typeof window.FaceDetector === 'function') {
      try {
        const rostos = await new window.FaceDetector({ fastMode: false, maxDetectedFaces: 12 }).detect(base)
        caixas = rostos.map(r => ({ x: r.boundingBox.x, y: r.boundingBox.y, w: r.boundingBox.width, h: r.boundingBox.height }))
      } catch { /* fica só o toque */ }
    }
    if (caixas === null) return null
    const borroes = []
    for (const c of caixas.sort((a, b) => b.w * b.h - a.w * a.h)) {
      const x = c.x + c.w / 2, y = c.y + c.h / 2, r = Math.max(c.w, c.h) * 0.65
      if (borroes.some(b => Math.hypot(b.x - x, b.y - y) < b.r)) continue
      borroes.push({ x, y, r })
    }
    return borroes
  }

  /**
   * Mosaico recortado em círculo, sobre o que já está no canvas: não se desfaz
   * ampliando a foto e funciona em qualquer navegador. Até 9 × 9 blocos, mas
   * nenhum bloco menor que 1/36 do lado curto da foto: num borrão pequeno
   * sobre uma placa, 9 blocos davam a largura do traço da letra, e ela se lia.
   */
  function aplicar(canvas, borroes) {
    const ctx = canvas.getContext('2d'), w = canvas.width, h = canvas.height
    const blocos = document.createElement('canvas'), bctx = blocos.getContext('2d')
    const minimo = Math.min(w, h) / 36
    const par = [document.createElement('canvas'), document.createElement('canvas')]
    for (const b of borroes) {
      const x = Math.max(0, b.x - b.r), y = Math.max(0, b.y - b.r)
      const lado = Math.min(b.r * 2, w - x, h - y)
      if (lado <= 2) continue
      const q = Math.max(3, Math.min(9, Math.round(lado / minimo)))
      blocos.width = blocos.height = q
      // Reduz pela METADE de cada vez até q × q: cada bloco sai com a MÉDIA
      // do pedaço. Direto de 300 px para 9 o navegador só pega alguns pixels,
      // e o bloco fica preto ou branco — letras de placa continuavam legíveis.
      let fonte = canvas, fx = x, fy = y, fl = lado, i = 0
      while (fl / 2 > q) {
        const n = Math.ceil(fl / 2), alvo = par[i++ % 2]
        alvo.width = alvo.height = n
        alvo.getContext('2d').drawImage(fonte, fx, fy, fl, fl, 0, 0, n, n)
        fonte = alvo; fx = 0; fy = 0; fl = n
      }
      bctx.drawImage(fonte, fx, fy, fl, fl, 0, 0, q, q)
      ctx.save()
      ctx.beginPath(); ctx.arc(b.x, b.y, b.r, 0, Math.PI * 2); ctx.clip()
      ctx.imageSmoothingEnabled = false
      ctx.drawImage(blocos, 0, 0, q, q, x, y, lado, lado)
      ctx.restore()
    }
  }

  // Bem depois de a página abrir, para não disputar a rede.
  window.addEventListener('load', () => setTimeout(adiantar, 15000))

  return { achar, aplicar, carregar }
})()
