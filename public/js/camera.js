/**
 * CÂMERA DENTRO DA PÁGINA (13/12/2026).
 *
 * O <input capture> abre o aplicativo de câmera do aparelho, e a página vai
 * para segundo plano. No Android, com pouca memória, o navegador a descarta ali
 * mesmo: ao voltar, ela recarrega do zero e a foto recém-tirada não tem mais
 * para onde ir. Aqui a câmera é um <video> (getUserMedia) na própria tela, com
 * o disparador: a página nunca sai da frente, e a foto não se perde.
 *
 * O disparador já leva a foto para a tela do borrão, sem confirmação no meio.
 * Por isso a "Câmera do aparelho", que pede "Usar foto" antes de devolver, só
 * aparece quando o navegador não dá a câmera (permissão negada, aparelho
 * antigo): a tela diz o motivo em vez de falhar calada. A "Galeria" fica.
 *
 * Usada pelas fotos da vistoria (vistorias-guiadas.js) e pelas dos anexos das
 * peças (documento-anexos.js). Estilo em camera.css.
 */
const Camera = (() => {
  // Acima dos 1600 px em que a foto é gravada: sobra para o recorte do sensor.
  const IDEAL = { width: { ideal: 1920 }, height: { ideal: 1440 } }
  const MOTIVOS = {
    NotAllowedError: 'A câmera está bloqueada para este site. Libere no cadeado da barra de endereço, ou use uma das opções abaixo.',
    NotFoundError: 'Nenhuma câmera foi encontrada neste aparelho.',
    NotReadableError: 'A câmera está em uso por outro aplicativo. Feche-o e tente de novo.',
    SemSuporte: 'Este navegador não abre a câmera dentro da página.',
  }
  const svg = d => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${d}</svg>`
  const IC = {
    x: svg('<path d="M6 6l12 12M18 6 6 18"/>'),
    vira: svg('<path d="M4 12a8 8 0 0 1 14-5l2 2M20 12a8 8 0 0 1-14 5l-2-2M20 4v5h-5M4 20v-5h5"/>'),
    galeria: svg('<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m4 18 5.5-5 3.5 3 3-2.5 4 4"/>'),
    cam: svg('<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>'),
  }
  let aberta = false

  /**
   * Abre a câmera e devolve a foto, ou null se o fiscal desistir.
   * @param {{antesDeSair?:()=>(void|Promise<void>)}} [op] antesDeSair: chamada
   *   antes de abrir a câmera do aparelho ou a galeria (a página pode ser
   *   descartada dali em diante: é a hora de guardar o rascunho).
   * @returns {Promise<{arquivo:Blob, quando:Date, daCamera:boolean}|null>}
   */
  function abrir(op = {}) {
    if (aberta) return Promise.resolve(null)
    aberta = true
    return new Promise(resolver => {
      const d = document.createElement('div')
      d.className = 'cam'
      d.setAttribute('role', 'dialog')
      d.setAttribute('aria-label', 'Tirar foto')
      d.innerHTML = `
        <div class="cam-palco"><video playsinline muted autoplay></video><div class="cam-aviso">Abrindo a câmera…</div></div>
        <button type="button" class="cam-x" data-c="fechar" aria-label="Fechar a câmera">${IC.x}</button>
        <div class="cam-pe">
          <button type="button" class="cam-op" data-c="galeria">${IC.galeria}<span>Galeria</span></button>
          <button type="button" class="cam-disparo" data-c="disparar" aria-label="Tirar foto" disabled></button>
          <button type="button" class="cam-op" data-c="virar" hidden>${IC.vira}<span>Virar</span></button>
          <button type="button" class="cam-op" data-c="nativa">${IC.cam}<span>Câmera do aparelho</span></button>
        </div>
        <input type="file" accept="image/*" capture="environment" hidden data-i="nativa">
        <input type="file" accept="image/*" hidden data-i="galeria">`
      document.body.appendChild(d)
      const q = s => d.querySelector(s)
      const video = q('video'), aviso = q('.cam-aviso'), disparo = q('[data-c=disparar]'), virar = q('[data-c=virar]')
      let fluxo = null, lado = 'environment', fim = false, vez = 0

      const soltar = () => { fluxo?.getTracks().forEach(t => t.stop()); fluxo = null; video.srcObject = null }
      const terminar = r => {
        if (fim) return
        fim = true; aberta = false; vez++
        soltar()
        document.removeEventListener('keydown', tecla)
        document.removeEventListener('visibilitychange', aoVoltar)
        d.remove(); resolver(r)
      }
      const falhou = nome => {
        soltar(); disparo.disabled = true
        d.classList.add('sem-video')
        aviso.hidden = false
        aviso.textContent = MOTIVOS[nome] || 'Não foi possível abrir a câmera. Use uma das opções abaixo.'
      }

      const ligar = async () => {
        const minha = ++vez
        soltar(); disparo.disabled = true; aviso.hidden = false; aviso.textContent = 'Abrindo a câmera…'
        d.classList.remove('sem-video')
        if (!navigator.mediaDevices?.getUserMedia) { falhou('SemSuporte'); return }
        try {
          const s = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: lado }, ...IDEAL } })
          // Fechou ou virou enquanto o navegador pedia a permissão: solta esta.
          if (fim || minha !== vez) { s.getTracks().forEach(t => t.stop()); return }
          fluxo = s
          video.srcObject = s
          d.classList.toggle('frontal', lado === 'user')
          await video.play().catch(() => {})
          if (fim || minha !== vez) return
          aviso.hidden = true; disparo.disabled = false
          const cams = (await navigator.mediaDevices.enumerateDevices()).filter(x => x.kind === 'videoinput')
          virar.hidden = cams.length < 2
        } catch (e) { if (!fim && minha === vez) falhou(e.name) }
      }

      const disparar = () => {
        const w = video.videoWidth, h = video.videoHeight
        if (!w || !h) return
        disparo.disabled = true
        const cv = document.createElement('canvas'); cv.width = w; cv.height = h
        cv.getContext('2d').drawImage(video, 0, 0, w, h)
        const quando = new Date()
        cv.toBlob(b => b ? terminar({ arquivo: b, quando, daCamera: true }) : (disparo.disabled = false), 'image/jpeg', .92)
      }

      // O toque tem de abrir o seletor NA HORA (o navegador exige o gesto); o
      // rascunho já vinha sendo guardado, e `antesDeSair` só garante o último.
      const deFora = qual => { op.antesDeSair?.(); soltar(); const i = q(`[data-i=${qual}]`); i.value = ''; i.click() }
      for (const i of d.querySelectorAll('input')) {
        i.addEventListener('change', () => {
          const f = i.files?.[0]; if (!f) return
          const daCamera = i.dataset.i === 'nativa'
          terminar({ arquivo: f, quando: f.lastModified ? new Date(f.lastModified) : new Date(), daCamera })
        })
        i.addEventListener('cancel', ligar)
      }

      // Uma ligação, a tela apagada ou a desistência na galeria derrubam o
      // vídeo: ao voltar, religa (com folga, para a foto escolhida chegar antes).
      const aoVoltar = () => setTimeout(() => {
        if (document.visibilityState === 'visible' && !fim && !fluxo?.active && !d.classList.contains('sem-video')) ligar()
      }, 800)
      const tecla = e => { if (e.key === 'Escape') { e.stopPropagation(); terminar(null) } }
      document.addEventListener('visibilitychange', aoVoltar)
      document.addEventListener('keydown', tecla)
      d.addEventListener('click', e => {
        const a = e.target.closest('[data-c]')?.dataset.c
        if (a === 'fechar') terminar(null)
        else if (a === 'disparar') disparar()
        else if (a === 'virar') { lado = lado === 'user' ? 'environment' : 'user'; ligar() }
        else if (a) deFora(a)
      })
      ligar()
    })
  }

  return { abrir }
})()
