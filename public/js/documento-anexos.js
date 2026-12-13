// ═══════════════════════════════════════════════════════════════
// DOCUMENTO-ANEXOS.JS — a aba Anexos do formulário de documento
//
// O documento tem os SEUS anexos: foto (câmera ou galeria) e PDF juntados na
// própria peça, mais o que o fiscal ESCOLHE trazer da vistoria vinculada ou
// da peça de origem. Nada entra sozinho.
//
// A FOTO É PREPARADA NA TELA antes de ir para o servidor: reduzida, com a
// marca d'água do brasão, o carimbo (data, hora, latitude e longitude) e os rostos borrados — os
// que o aparelho reconhece sozinho e os que o fiscal toca. O que sobe já é a
// imagem final; a original não sai do aparelho.
//
// OS ROSTOS SÃO RECONHECIDOS NO APARELHO, pelo MediaPipe (biblioteca do Google,
// hospedada aqui mesmo em /vendor — nada vai a serviço externo). Ela pesa uns
// 10 MB e só é baixada uma vez por aparelho; por isso é adiantada em segundo
// plano depois do login, e a foto NUNCA espera por ela: abre na hora, e os
// borrões automáticos entram quando o reconhecimento termina.
//
// As regras de quem junta, altera e exclui são do servidor
// (DocumentoAnexoController); a tela só mostra o que ele diz que pode.
//
// Depende de documento-form.js (fdState), documentos.js (cabecalhoDoc) e
// ui.js (toast, confirmarAcao, comCarregando, esc).
// ═══════════════════════════════════════════════════════════════

const anxState = {
  /** @type {Object|null} a resposta de GET /api/documentos/{id}/anexos */ dados: null,
  /** @type {{img:CanvasImageSource, w:number, h:number, quando:Date, pos:{lat:number,lon:number}|null, daVistoria?:number, borroes:{x:number,y:number,r:number}[]}|null} */ foto: null,
  /** @type {HTMLCanvasElement|null} o brasão já em tons de cinza */ brasao: null,
  /** @type {Promise<Object>|null} o reconhecedor de rostos, carregado uma vez */ detector: null,
  /** @type {boolean} a procura de rostos da foto aberta ainda não terminou */ procurando: false,
}

/** Onde está a biblioteca de reconhecimento de rostos (public/vendor). */
const ANX_MEDIAPIPE = '/vendor/mediapipe-0.10.14/'

/** Lado maior da foto que sobe: nítida no papel, leve no celular. */
const ANX_LADO_MAX = 1600

// ── A LISTA ──────────────────────────────────────────────────

/** Carrega e desenha a aba. Peça ainda não gravada não tem onde guardar anexo. */
async function carregarAnexosDoc() {
  const caixa = document.getElementById('nd-anexos')
  if (!caixa) return
  // DOCUMENTO AINDA NÃO SALVO (a notificação que acabou de nascer da
  // denúncia, por exemplo): os botões já aparecem. O seletor abre na hora —
  // o iPhone só abre câmera/arquivo no próprio toque —, e o rascunho é salvo
  // no envio do anexo (enviarAnexoDoc).
  if (!fdState.id) {
    anxState.dados = null
    caixa.innerHTML = `
      <div class="anx-acoes">
        <button type="button" class="btn out-cinza" onclick="fotografarAnexo()">Câmera</button>
        <button type="button" class="btn out-cinza" onclick="document.getElementById('anx-galeria').click()">Galeria</button>
        <button type="button" class="btn out-cinza" onclick="document.getElementById('anx-pdf').click()">Arquivo PDF</button>
      </div>
      <p class="anx-nota">O documento ainda não foi salvo: ao juntar o primeiro anexo, ele é salvo como rascunho (sem número), e o anexo fica guardado nele.</p>`
    return
  }
  try {
    const r = await fetch(`/api/documentos/${fdState.id}/anexos`, { headers: { Accept: 'application/json' } })
    if (!r.ok) throw new Error('HTTP ' + r.status)
    anxState.dados = await r.json()
  } catch (e) {
    caixa.innerHTML = '<div class="lista-vazia">Não foi possível carregar os anexos.</div>'
    return
  }
  fdState.anexos = anxState.dados.anexos.length
  pintarAnexosDoc()
}

function pintarAnexosDoc() {
  const d = anxState.dados, caixa = document.getElementById('nd-anexos')
  if (!d || !caixa) return
  const cheio = d.anexos.length >= d.maximo
  const pode = d.pode_juntar && !cheio

  // A miniatura e o olho abrem o VISUALIZADOR (#m-anexo-view), que anda pelos
  // anexos da mesma lista — e não uma aba nova do navegador.
  const mini = (foto, url, lista, i) => foto
    ? `<button type="button" class="anx-mini-btn" title="Visualizar" onclick="verAnexoDoc('${lista}', ${i})"><img class="anx-mini" src="${esc(url)}" alt="" loading="lazy"></button>`
    : `<button type="button" class="anx-mini-btn anx-mini anx-pdf" title="Visualizar" onclick="verAnexoDoc('${lista}', ${i})">PDF</button>`
  const olho = (lista, i) => `<button type="button" class="anx-btn anx-ver" title="Visualizar" aria-label="Visualizar" onclick="verAnexoDoc('${lista}', ${i})">
      <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></button>`

  const proprios = d.anexos.length ? d.anexos.map((a, i) => `
    <div class="anx${a.pode_excluir ? '' : ' anx-fixo'}">
      ${mini(a.foto, a.url, 'anexos', i)}
      <div class="anx-corpo">
        <input type="text" class="anx-tit" id="anx-tit-${a.id}" value="${esc(a.titulo || '')}" maxlength="160" aria-label="Título do anexo"
               ${d.pode_alterar ? '' : 'readonly'} onchange="alterarAnexoDoc(${a.id}, { titulo: this.value })">
        <div class="anx-meta">${esc(a.quando || '')}${a.quem ? ' · juntado por ' + esc(a.quem) : ''}</div>
        <div class="anx-etqs">
          ${a.origem === 'vistoria' ? '<span class="anx-etq vist">da vistoria</span>' : ''}
          ${a.origem === 'documento' ? '<span class="anx-etq orig">da peça de origem</span>' : ''}
          ${a.juntado_depois ? '<span class="anx-etq depois">juntado depois da lavratura</span>' : ''}
        </div>
        <label class="anx-imprime"><input type="checkbox" id="anx-imp-${a.id}" ${a.imprime ? 'checked' : ''} ${d.pode_alterar ? '' : 'disabled'}
          onchange="alterarAnexoDoc(${a.id}, { imprime: this.checked })"> sai na impressão</label>
      </div>
      <div class="anx-lado">
        ${olho('anexos', i)}
        ${d.pode_alterar ? `<div class="anx-setas">
          <button type="button" class="anx-btn" title="Subir" ${i === 0 ? 'disabled' : ''} onclick="moverAnexoDoc(${i}, -1)">&uarr;</button>
          <button type="button" class="anx-btn" title="Descer" ${i === d.anexos.length - 1 ? 'disabled' : ''} onclick="moverAnexoDoc(${i}, 1)">&darr;</button>
        </div>` : ''}
        ${a.pode_excluir ? `<button type="button" class="btn out-vermelho sm" onclick="excluirAnexoDoc(${a.id})">Excluir</button>` : ''}
      </div>
    </div>`).join('')
    : '<div class="lista-vazia">Nenhum anexo neste documento.</div>'

  /** Lista de onde se TRAZ: fotos da vistoria ou anexos da peça de origem. */
  const paraTrazer = (titulo, nota, itens, de) => itens.length ? `
    <div class="sec-title">${titulo}</div>
    <p class="anx-nota">${nota}</p>
    <div class="anx-lista">${itens.map((v, i) => `
      <div class="anx">
        ${mini(v.foto !== false, v.url, de === 'vistoria' ? 'da_vistoria' : 'da_origem', i)}
        <div class="anx-corpo"><div class="anx-tit-fixo">${esc(v.titulo || '—')}</div><div class="anx-meta">${esc(v.quando || '')}</div></div>
        <div class="anx-lado">${olho(de === 'vistoria' ? 'da_vistoria' : 'da_origem', i)}<button type="button" class="btn out-verde sm" ${v.usada || !pode ? 'disabled' : ''}
          onclick="trazerAnexoDoc('${de}', ${v.id})">${v.usada ? 'Já está no documento' : 'Usar neste documento'}</button></div>
      </div>`).join('')}</div>` : ''

  caixa.innerHTML = `
    <div class="anx-acoes">
      <button type="button" class="btn out-cinza" ${pode ? '' : 'disabled'} onclick="fotografarAnexo()">Câmera</button>
      <button type="button" class="btn out-cinza" ${pode ? '' : 'disabled'} onclick="document.getElementById('anx-galeria').click()">Galeria</button>
      <button type="button" class="btn out-cinza" ${pode ? '' : 'disabled'} onclick="document.getElementById('anx-pdf').click()">Arquivo PDF</button>
    </div>
    <p class="anx-nota">${!d.pode_juntar ? 'Este documento não recebe mais anexos de você.'
      : cheio ? `O documento já tem ${d.maximo} anexos, que é o limite.`
      : d.lavrado ? 'Documento lavrado: o que for juntado agora sai marcado como “juntado depois”, com a data e o seu nome.'
      : `Toda foto ganha o carimbo (data, hora e posição) e a marca d'água antes de ser juntada. PDF até 10 MB. No máximo ${d.maximo} anexos.`}</p>
    <div class="sec-title">Anexos deste documento</div>
    <div class="anx-lista">${proprios}</div>
    ${d.vistoria ? paraTrazer('Fotos da vistoria vinculada', `Vistoria ${esc(d.vistoria)}. As fotos não entram sozinhas: escolha quais acompanham esta peça. Cada uma passa pelo preparo e ganha o carimbo.`, d.da_vistoria, 'vistoria') : ''}
    ${d.origem ? paraTrazer('Anexos da peça de origem', `${esc(d.origem)}. Traga os que este documento deve herdar.`, d.da_origem, 'documento') : ''}`
}

// ── O VISUALIZADOR (#m-anexo-view) ───────────────────────────
//
// O mesmo do AppPOSTURAS: o anexo grande, as setas andando pelos anexos da
// MESMA lista (dando a volta nas pontas, como o visualizador de fotos do
// Windows), o contador "N de M" e o Baixar. Foto vai num <img>; PDF, num
// <iframe>.

/** @type {{itens:{titulo:string,url:string,foto:boolean}[], i:number, zoom:number, vez:number, pdf:Object|null}} o que o visualizador está mostrando */
const anxVista = { itens: [], i: -1, zoom: 1, vez: 0, pdf: null }

/** Onde está o leitor de PDF (PDF.js, da Mozilla — public/vendor). */
const ANX_PDFJS = '/vendor/pdfjs-3.11.174/'
/** @type {Promise<Object>|null} o PDF.js, carregado uma vez */
let anxPdfjs = null

/**
 * Carrega o PDF.js na primeira vez que um PDF é aberto num aparelho que não
 * mostra PDF dentro da página. Cerca de 1,5 MB, guardados pelo navegador.
 * @returns {Promise<Object>} o `pdfjsLib`
 */
function carregarLeitorPdf() {
  if (!anxPdfjs) {
    anxPdfjs = new Promise((ok, falha) => {
      const s = document.createElement('script')
      s.src = ANX_PDFJS + 'pdf.min.js'
      s.onload = () => {
        if (!window.pdfjsLib) { falha(new Error('pdfjs')); return }
        window.pdfjsLib.GlobalWorkerOptions.workerSrc = ANX_PDFJS + 'pdf.worker.min.js'
        ok(window.pdfjsLib)
      }
      s.onerror = () => falha(new Error('pdfjs'))
      document.head.appendChild(s)
    })
    anxPdfjs.catch(() => { anxPdfjs = null })
  }
  return anxPdfjs
}

/**
 * Mostra um PDF no leitor do sistema: abre o arquivo e desenha as folhas.
 * Se o usuário passar para outro anexo no meio do caminho, desiste (`vez`).
 * @param {string} url
 */
async function mostrarPdfNoLeitor(url) {
  const vez = ++anxVista.vez
  const folhas = document.getElementById('anexo-view-folhas')
  folhas.innerHTML = '<div class="anexo-view-aviso">Abrindo o PDF…</div>'
  anxVista.zoom = 1
  anxVista.pdf = null
  try {
    const lib = await carregarLeitorPdf()
    const pdf = await lib.getDocument({ url, withCredentials: true }).promise
    if (vez !== anxVista.vez) return
    anxVista.pdf = pdf
    await desenharFolhasPdf()
  } catch (e) {
    if (vez !== anxVista.vez) return
    console.warn('Leitor de PDF:', e)
    // Não deu: fica o botão que abre o arquivo no leitor do aparelho.
    document.getElementById('anexo-view-pdf').style.display = 'none'
    document.getElementById('anexo-view-semleitor').style.display = 'flex'
  }
}

/** Desenha (ou redesenha, ao mudar o zoom) as folhas do PDF aberto. */
async function desenharFolhasPdf() {
  const pdf = anxVista.pdf, vez = anxVista.vez
  if (!pdf) return
  const folhas = document.getElementById('anexo-view-folhas')
  document.getElementById('anexo-view-zoom-v').textContent = Math.round(anxVista.zoom * 100) + '%'
  // Em 100% a folha ocupa a largura do palco. O desenho é feito com os pixels
  // da tela (até 2×), para o texto não sair borrado no celular.
  const larguraUtil = Math.max(200, folhas.clientWidth - 16)
  const dpr = Math.min(window.devicePixelRatio || 1, 2)
  const novas = document.createDocumentFragment()
  for (let n = 1; n <= pdf.numPages; n++) {
    const pagina = await pdf.getPage(n)
    if (vez !== anxVista.vez) return
    const larguraCss = larguraUtil * anxVista.zoom
    const escala = larguraCss / pagina.getViewport({ scale: 1 }).width
    const vista = pagina.getViewport({ scale: escala * dpr })
    const canvas = document.createElement('canvas')
    canvas.width = Math.round(vista.width); canvas.height = Math.round(vista.height)
    canvas.style.width = Math.round(larguraCss) + 'px'
    canvas.style.height = Math.round(vista.height / dpr) + 'px'
    await pagina.render({ canvasContext: canvas.getContext('2d'), viewport: vista }).promise
    if (vez !== anxVista.vez) return
    novas.appendChild(canvas)
    // A primeira folha aparece logo; as demais vão chegando.
    if (n === 1) { folhas.innerHTML = ''; folhas.scrollTop = 0 }
    folhas.appendChild(novas)
  }
}

/** @param {number} d -1 diminui, 1 aumenta — de 50% a 300%. */
async function zoomPdfAnexo(d) {
  if (!anxVista.pdf) return
  const novo = Math.min(3, Math.max(0.5, Math.round((anxVista.zoom + d * 0.25) * 100) / 100))
  if (novo === anxVista.zoom) return
  anxVista.zoom = novo
  anxVista.vez++
  await desenharFolhasPdf()
}

/**
 * Abre o visualizador num anexo de uma das listas da aba.
 * @param {'anexos'|'da_vistoria'|'da_origem'} lista @param {number} i posição na lista
 */
function verAnexoDoc(lista, i) {
  const itens = (anxState.dados?.[lista] || []).map(a => ({ titulo: a.titulo || 'Anexo', url: a.url, foto: a.foto !== false }))
  if (!itens[i]) return
  anxVista.itens = itens
  anxVista.i = i
  pintarVisualizadorAnexo()
  openModal('m-anexo-view')
}

/** @param {number} d -1 anterior, 1 próximo — dá a volta nas pontas. */
function navegarAnexoDoc(d) {
  const n = anxVista.itens.length
  if (n < 2) return
  anxVista.i = (anxVista.i + d + n) % n
  pintarVisualizadorAnexo()
}

function pintarVisualizadorAnexo() {
  const a = anxVista.itens[anxVista.i]
  if (!a) return
  const g = id => document.getElementById(id)
  g('anexo-view-titulo').textContent = a.titulo
  const img = g('anexo-view-img'), quadro = g('anexo-view-frame'), leitor = g('anexo-view-pdf')
  // O navegador diz se mostra PDF dentro da página (pdfViewerEnabled). O do
  // computador mostra, com as ferramentas dele. O do celular não: o quadro
  // ficaria em branco, e quem mostra é o leitor do sistema (PDF.js).
  const pdfNoNavegador = navigator.pdfViewerEnabled !== false
  anxVista.vez++   // o que estava sendo desenhado de outro anexo para aqui
  anxVista.pdf = null
  g('anexo-view-semleitor').style.display = 'none'
  g('anexo-view-abrir').href = a.url
  if (a.foto) {
    img.src = a.url; img.style.display = 'block'
    quadro.removeAttribute('src'); quadro.style.display = 'none'
    leitor.style.display = 'none'
  } else if (pdfNoNavegador) {
    img.removeAttribute('src'); img.style.display = 'none'
    quadro.src = a.url; quadro.style.display = 'block'
    leitor.style.display = 'none'
  } else {
    img.removeAttribute('src'); img.style.display = 'none'
    quadro.removeAttribute('src'); quadro.style.display = 'none'
    leitor.style.display = 'block'
    mostrarPdfNoLeitor(a.url)
  }
  const baixar = g('anexo-view-baixar')
  baixar.href = a.url
  baixar.download = a.titulo + (a.foto ? '.jpg' : '.pdf')

  // Setas e contador só quando há para onde ir.
  const multi = anxVista.itens.length > 1
  g('anexo-view-prev').style.display = g('anexo-view-next').style.display = multi ? '' : 'none'
  g('anexo-view-contador').textContent = multi ? `${anxVista.i + 1} de ${anxVista.itens.length}` : ''
}

function fecharVisualizadorAnexo() {
  anxVista.itens = []
  anxVista.i = -1
  anxVista.vez++
  anxVista.pdf = null
  document.getElementById('anexo-view-folhas').innerHTML = ''
  document.getElementById('anexo-view-frame').removeAttribute('src')
  fModalBtn('m-anexo-view')
}

// Setas do teclado passam os anexos, com o visualizador aberto.
document.addEventListener('keydown', ev => {
  if (anxVista.i < 0 || !document.getElementById('m-anexo-view')?.classList.contains('open')) return
  if (ev.key === 'ArrowLeft') navegarAnexoDoc(-1)
  else if (ev.key === 'ArrowRight') navegarAnexoDoc(1)
})

// ── AÇÕES SOBRE A LISTA ──────────────────────────────────────

/** Pedido JSON à API dos anexos; devolve o corpo ou lança o erro com a mensagem do servidor. */
async function pedirAnexoDoc(url, metodo, corpo) {
  const r = await fetch(url, {
    method: metodo,
    headers: { ...cabecalhoDoc(), ...(corpo instanceof FormData ? {} : { 'Content-Type': 'application/json' }) },
    body: corpo instanceof FormData ? corpo : (corpo ? JSON.stringify(corpo) : undefined),
  })
  const d = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(d.errors ? Object.values(d.errors)[0][0] : (d.message || 'HTTP ' + r.status))
  return d
}

/** @param {number} id @param {{titulo?:string, imprime?:boolean}} dados */
async function alterarAnexoDoc(id, dados) {
  try {
    await pedirAnexoDoc('/api/documentos/anexos/' + id, 'PATCH', dados)
    Object.assign(anxState.dados.anexos.find(a => a.id === id) || {}, dados)
  } catch (e) {
    toast(e.message, 'err')
    carregarAnexosDoc()   // volta ao que está gravado
  }
}

/** @param {number} i posição atual @param {number} d -1 sobe, +1 desce */
async function moverAnexoDoc(i, d) {
  const lista = anxState.dados.anexos
  if (i < 0 || i >= lista.length || i + d < 0 || i + d >= lista.length) return
  const [a] = lista.splice(i, 1)
  lista.splice(i + d, 0, a)
  pintarAnexosDoc()
  try {
    await pedirAnexoDoc(`/api/documentos/${fdState.id}/anexos/ordem`, 'POST', { ids: lista.map(x => x.id) })
  } catch (e) {
    toast(e.message, 'err')
    carregarAnexosDoc()
  }
}

/** @param {'vistoria'|'documento'} de @param {number} id */
async function trazerAnexoDoc(de, id) {
  // FOTO DA VISTORIA: não vem crua. Passa pela mesma janela de preparo das
  // outras — carimbo, marca d'água e borrão — e sobe como imagem nova.
  if (de === 'vistoria') { await prepararFotoDaVistoriaAnexo(id); return }
  await comCarregando('Trazendo o anexo…', async () => {
    try {
      const d = await pedirAnexoDoc(`/api/documentos/${fdState.id}/anexos/trazer`, 'POST', { de, id })
      toast(d.message)
      await carregarAnexosDoc()
    } catch (e) { toast(e.message, 'err') }
  })
}

/** @param {number} id */
function excluirAnexoDoc(id) {
  const a = anxState.dados.anexos.find(x => x.id === id)
  confirmarAcao({
    titulo: 'Excluir anexo',
    mensagem: `"${a?.titulo || 'Anexo'}" sai do documento.`
      + (anxState.dados.lavrado ? ' O documento já está lavrado: a exclusão fica registrada na trilha de auditoria.' : ''),
    textoBtn: 'Excluir',
    perigo: true,
    onConfirm: async () => {
      const d = await pedirAnexoDoc('/api/documentos/anexos/' + id, 'DELETE')
      toast(d.message)
      await carregarAnexosDoc()
    },
  })
}

/**
 * Abre a janela de preparo com uma foto da vistoria vinculada. A data do
 * carimbo é a da foto na vistoria; a posição, a gravada no arquivo ou, na
 * falta, a da vistoria.
 * @param {number} id a evidência
 */
async function prepararFotoDaVistoriaAnexo(id) {
  const v = anxState.dados?.da_vistoria.find(x => x.id === id)
  if (!v) return
  let arq
  try {
    arq = await comCarregando('Abrindo a foto…', async () => {
      const r = await fetch(v.url)
      if (!r.ok) throw new Error('HTTP ' + r.status)
      return r.blob()
    })
  } catch (_) {
    toast('Não foi possível abrir essa foto.', 'err')
    return
  }
  await abrirPreparoFotoAnexo(arq, {
    quando: v.data ? new Date(v.data.replace(' ', 'T')) : new Date(),
    titulo: v.titulo || '',
    daVistoria: id,
    posReserva: v.lat != null && v.lon != null ? { lat: Number(v.lat), lon: Number(v.lon) } : null,
  })
}

/** Sobe um arquivo já pronto (a foto preparada, ou o PDF). */
async function enviarAnexoDoc(arquivo, nome, titulo, quando, daVistoria = null) {
  // Documento novo: salva o rascunho antes, para o anexo ter onde ficar.
  if (!fdState.id) {
    await salvarRascunhoDoc()
    if (!fdState.id) return   // o rascunho não salvou: o aviso já saiu
  }
  const corpo = new FormData()
  corpo.append('arquivo', arquivo, nome)
  if (daVistoria) corpo.append('da_vistoria', daVistoria)
  if (titulo) corpo.append('titulo', titulo)
  // Hora LOCAL, sem fuso: o servidor guarda a hora como o fiscal a vê. O
  // toISOString mandaria em UTC, e a foto das 15h10 apareceria como das 19h10.
  if (quando) corpo.append('data_hora', horaLocalAnexo(quando))
  await comCarregando('Juntando o anexo…', async () => {
    try {
      const d = await pedirAnexoDoc(`/api/documentos/${fdState.id}/anexos`, 'POST', corpo)
      toast(d.message)
      await carregarAnexosDoc()
    } catch (e) { toast(e.message, 'err') }
  })
}

/** 'AAAA-MM-DD HH:MM:SS' na hora do aparelho. @param {Date} d */
function horaLocalAnexo(d) {
  const p = n => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
}

/** @param {HTMLInputElement} inp */
function escolherPdfAnexo(inp) {
  const arq = inp.files?.[0]
  inp.value = ''
  if (!arq) return
  if (arq.size > 10 * 1024 * 1024) { toast('O PDF passa de 10 MB.', 'err'); return }
  enviarAnexoDoc(arq, arq.name, arq.name.replace(/\.pdf$/i, ''), null)
}

// ── PREPARAR A FOTO ──────────────────────────────────────────

/**
 * A câmera dentro da página (camera.js): no Android, sair para o aplicativo da
 * câmera fazia o navegador descartar a página, e a foto se perdia.
 */
async function fotografarAnexo() {
  const c = await Camera.abrir()
  if (c) await abrirPreparoFotoAnexo(c.arquivo, { quando: c.quando, daCamera: c.daCamera })
}

/**
 * Foto escolhida (câmera ou galeria): abre a janela de preparo.
 *
 * A data do carimbo é a de AGORA quando a foto vem da câmera, e a de
 * modificação do arquivo quando vem da galeria — é o melhor que o navegador
 * informa sobre quando a foto foi feita.
 *
 * @param {HTMLInputElement} inp @param {boolean} daCamera
 */
async function escolherFotoAnexo(inp, daCamera) {
  const arq = inp.files?.[0]
  inp.value = ''
  if (!arq) return
  await abrirPreparoFotoAnexo(arq, {
    quando: daCamera ? new Date() : new Date(arq.lastModified || Date.now()),
    daCamera,
  })
}

/**
 * Abre a janela de preparo com uma imagem — a escolhida no aparelho ou a
 * trazida da vistoria. É por aqui que TODA foto passa antes de entrar na peça.
 *
 * @param {Blob} arq
 * @param {{quando:Date, daCamera?:boolean, titulo?:string, daVistoria?:number, posReserva?:{lat:number,lon:number}|null}} o
 */
async function abrirPreparoFotoAnexo(arq, { quando, daCamera = false, titulo = '', daVistoria = null, posReserva = null }) {
  let img
  try {
    img = await carregarImagemAnexo(arq)
  } catch (_) {
    toast('Não foi possível abrir essa imagem.', 'err')
    return
  }
  const lw = img.naturalWidth || img.width, lh = img.naturalHeight || img.height
  const escala = Math.min(1, ANX_LADO_MAX / Math.max(lw, lh))
  anxState.foto = {
    img, w: Math.round(lw * escala), h: Math.round(lh * escala),
    quando,
    borroes: [],
    pos: posReserva,
    daVistoria,
  }
  buscarPosicaoFotoAnexo(anxState.foto, arq, daCamera)
  document.getElementById('anxf-titulo').value = titulo
  document.getElementById('anxf-raio').value = '6'
  await prepararBrasaoAnexo()
  openModal('m-anexo-foto')
  desenharFotoAnexo()
  // Rostos que o aparelho reconhece sozinho já entram borrados; o fiscal
  // completa com o toque, e desfaz o que não devia. A foto não espera: com
  // internet ruim o reconhecedor pode demorar a chegar na primeira vez.
  const f = anxState.foto
  const status = document.getElementById('anxf-status')
  status.textContent = 'Procurando rostos na foto… Você já pode borrar pelo toque.'
  anxState.procurando = true
  const achados = await detectarRostosAnexo()
  if (anxState.foto !== f) return   // a janela já foi fechada ou trocada
  anxState.procurando = false
  if (achados === null) status.textContent = 'A procura automática de rostos não funcionou neste aparelho. Toque sobre cada rosto para borrar.'
  else status.textContent = achados
    ? `${achados} rosto(s) borrado(s) automaticamente. Confira, e toque para borrar outros.`
    : 'Nenhum rosto reconhecido. Se houver algum, toque sobre ele para borrar.'
}

/** @param {File} arq @returns {Promise<HTMLImageElement>} */
function carregarImagemAnexo(arq) {
  return new Promise((ok, falha) => {
    const url = URL.createObjectURL(arq)
    const img = new Image()
    img.onload = () => { URL.revokeObjectURL(url); ok(img) }
    img.onerror = () => { URL.revokeObjectURL(url); falha(new Error('imagem')) }
    img.src = url
  })
}

/**
 * O brasão do município em TONS DE CINZA, para a marca d'água. Feito uma vez:
 * lê os pixels do brasão (mesmo servidor) e troca a cor pela luminância.
 */
async function prepararBrasaoAnexo() {
  if (anxState.brasao !== null) return
  anxState.brasao = false   // sem brasão cadastrado, a foto sai sem marca
  const origem = document.querySelector('.subcab-brasao')?.getAttribute('src')
  if (!origem) return
  try {
    const img = await new Promise((ok, falha) => { const i = new Image(); i.onload = () => ok(i); i.onerror = falha; i.src = origem })
    const c = document.createElement('canvas')
    c.width = img.naturalWidth; c.height = img.naturalHeight
    const ctx = c.getContext('2d')
    ctx.drawImage(img, 0, 0)
    const px = ctx.getImageData(0, 0, c.width, c.height)
    for (let i = 0; i < px.data.length; i += 4) {
      const cinza = 0.299 * px.data[i] + 0.587 * px.data[i + 1] + 0.114 * px.data[i + 2]
      px.data[i] = px.data[i + 1] = px.data[i + 2] = cinza
    }
    tirarFundoBrancoAnexo(px)
    ctx.putImageData(px, 0, 0)
    anxState.brasao = c
  } catch (_) { /* fica sem marca d'água */ }
}

/**
 * Tira o FUNDO BRANCO do brasão: torna transparente o branco que está LIGADO
 * À BORDA da imagem, alastrando de fora para dentro. O branco de dentro do
 * escudo (faixas, letras) não é fundo e fica — por isso não basta apagar todo
 * pixel claro. Espera a imagem já em tons de cinza.
 * @param {ImageData} px
 */
function tirarFundoBrancoAnexo(px) {
  const { width: w, height: h, data } = px
  const LIMIAR = 236   // de cinza para cima, é fundo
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
  // A borda do desenho guarda um resto de branco misturado: fica meio
  // transparente, para o recorte não deixar um fio claro em volta.
  for (let i = 0; i < w * h; i++) {
    if (visto[i] || data[i * 4] < 200) continue
    const x = i % w
    const vizinhoFundo = (x > 0 && visto[i - 1]) || (x < w - 1 && visto[i + 1]) || (i >= w && visto[i - w]) || (i < w * (h - 1) && visto[i + w])
    if (vizinhoFundo) data[i * 4 + 3] = Math.round(data[i * 4 + 3] * (LIMIAR - data[i * 4]) / (LIMIAR - 200) * 0.8 + data[i * 4 + 3] * 0.2)
  }
}

/**
 * Carrega o reconhecedor de rostos (MediaPipe), uma vez por sessão. A promessa
 * é guardada: quem chama de novo espera a mesma carga. Se falhar (sem sinal),
 * a próxima chamada tenta de novo.
 * @returns {Promise<Object>} o detector, com `detect(canvas)`
 */
function carregarDetectorRostos() {
  if (!anxState.detector) {
    anxState.detector = (async () => {
      const mp = await import(ANX_MEDIAPIPE + 'vision_bundle.js')
      const arquivos = await mp.FilesetResolver.forVisionTasks(ANX_MEDIAPIPE + 'wasm')
      return mp.FaceDetector.createFromOptions(arquivos, {
        baseOptions: { modelAssetPath: ANX_MEDIAPIPE + 'blaze_face_short_range.tflite' },
        runningMode: 'IMAGE',
        minDetectionConfidence: 0.5,
      })
    })()
    anxState.detector.catch(() => { anxState.detector = null })
  }
  return anxState.detector
}

/**
 * Adianta o download do reconhecedor para o navegador guardar: quem entra no
 * sistema com sinal bom (o Wi-Fi da prefeitura) sai a campo com ele pronto.
 * Só baixa — não liga o reconhecedor, que ocupa memória. Não roda com a
 * economia de dados do aparelho ligada.
 */
function adiantarDetectorRostos() {
  if (navigator.connection?.saveData || !window.WebAssembly) return
  for (const arq of ['vision_bundle.js', 'wasm/vision_wasm_internal.js', 'wasm/vision_wasm_internal.wasm', 'blaze_face_short_range.tflite']) {
    fetch(ANX_MEDIAPIPE + arq).then(r => r.arrayBuffer()).catch(() => { /* fica para a hora da foto */ })
  }
}
// Bem depois de a tela abrir, para não disputar a rede com o mapa.
window.addEventListener('load', () => setTimeout(adiantarDetectorRostos, 20000))

/**
 * Os pedaços da foto em que se procura rosto: a foto inteira e, por cima, uma
 * grade de recortes que se sobrepõem. O modelo foi treinado para rosto perto
 * da câmera; numa foto de obra as pessoas estão longe e saem pequenas — no
 * recorte, o mesmo rosto ocupa mais da imagem e passa a ser reconhecido.
 * @param {number} w @param {number} h @returns {{x:number,y:number,w:number,h:number}[]}
 */
function recortesParaRostos(w, h) {
  const lista = [{ x: 0, y: 0, w, h }]
  for (const n of [2, 3]) {
    // Cada recorte tem 1/n da foto mais 30% de sobra para os lados, para o
    // rosto que cai na emenda aparecer inteiro em algum deles.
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
 * ACHA OS ROSTOS numa imagem e devolve os borrões que os cobrem, em pixels da
 * imagem já no tamanho w × h. Usa o MediaPipe; se ele não carregar, tenta o
 * reconhecimento do próprio navegador (FaceDetector, onde existe). Devolve
 * null se nenhum dos dois funcionou — aí o borrão é só pelo toque.
 *
 * Serve aos anexos do documento e às fotos da vistoria (vistoria.js): as duas
 * telas borram do mesmo jeito.
 *
 * @param {CanvasImageSource} img
 * @param {number} w @param {number} h
 * @returns {Promise<{x:number,y:number,r:number}[]|null>}
 */
async function acharRostosNaImagem(img, w, h) {
  const base = document.createElement('canvas')
  base.width = w; base.height = h
  base.getContext('2d').drawImage(img, 0, 0, w, h)

  /** @type {{x:number,y:number,w:number,h:number}[]} caixas dos rostos, em pixels da foto */
  let caixas = null
  try {
    const detector = await carregarDetectorRostos()
    caixas = []
    const pedaco = document.createElement('canvas')
    for (const r of recortesParaRostos(w, h)) {
      pedaco.width = r.w; pedaco.height = r.h
      pedaco.getContext('2d').drawImage(base, r.x, r.y, r.w, r.h, 0, 0, r.w, r.h)
      for (const d of detector.detect(pedaco).detections || []) {
        const b = d.boundingBox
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
    } catch (_) { /* fica só o toque */ }
  }
  if (caixas === null) return null

  // O mesmo rosto aparece em mais de um recorte: entra uma vez só. Os maiores
  // primeiro, para o borrão que fica cobrir o rosto todo.
  const borroes = []
  for (const c of caixas.sort((a, b) => b.w * b.h - a.w * a.h)) {
    const x = c.x + c.w / 2, y = c.y + c.h / 2, r = Math.max(c.w, c.h) * 0.65
    if (borroes.some(b => Math.hypot(b.x - x, b.y - y) < b.r)) continue
    borroes.push({ x, y, r })
  }
  return borroes
}

/**
 * BORRÃO em mosaico: cada região é reduzida a poucos blocos e ampliada de
 * volta sem suavizar. Funciona em qualquer navegador (o desfoque do canvas não
 * existe no Safari antigo) e não se desfaz ampliando a foto. Desenha sobre o
 * que já está no canvas.
 *
 * @param {HTMLCanvasElement} canvas a foto já desenhada, em w × h
 * @param {{x:number,y:number,r:number}[]} borroes
 */
function aplicarBorroes(canvas, borroes) {
  const ctx = canvas.getContext('2d'), w = canvas.width, h = canvas.height
  // Até 9 × 9 blocos, mas nenhum menor que 1/36 do lado curto da foto, e cada
  // bloco com a MÉDIA do pedaço (redução pela metade de cada vez). Direto de
  // 300 px para 9 o navegador só pegava alguns pixels e o bloco saía preto ou
  // branco — num borrão pequeno sobre uma placa, as letras continuavam
  // legíveis (corrigido em 07/12/2026, igual a borrao-foto.js).
  const blocos = document.createElement('canvas'), bctx = blocos.getContext('2d')
  const minimo = Math.min(w, h) / 36
  const par = [document.createElement('canvas'), document.createElement('canvas')]
  for (const b of borroes) {
    const x = Math.max(0, b.x - b.r), y = Math.max(0, b.y - b.r)
    const lado = Math.min(b.r * 2, w - x, h - y)
    if (lado <= 2) continue
    const q = Math.max(3, Math.min(9, Math.round(lado / minimo)))
    blocos.width = blocos.height = q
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

/**
 * Procura rostos na foto aberta e borra os que achar. Devolve quantos rostos
 * borrou, ou null se o reconhecimento não funcionou — aí o borrão é só pelo
 * toque.
 * @returns {Promise<number|null>}
 */
async function detectarRostosAnexo() {
  const f = anxState.foto
  if (!f) return null
  const achados = await acharRostosNaImagem(f.img, f.w, f.h)
  if (achados === null || anxState.foto !== f) return null   // falhou, ou a janela já foi fechada

  let novos = 0
  for (const a of achados) {
    if (f.borroes.some(b => Math.hypot(b.x - a.x, b.y - a.y) < b.r)) continue
    f.borroes.push(a)
    novos++
  }
  if (novos) desenharFotoAnexo()
  return novos
}

/** Redesenha a foto: imagem, borrões, marca d'água e carimbo de data. */
function desenharFotoAnexo() {
  const f = anxState.foto, canvas = document.getElementById('anxf-canvas')
  if (!f || !canvas) return
  canvas.width = f.w; canvas.height = f.h
  const ctx = canvas.getContext('2d')
  ctx.drawImage(f.img, 0, 0, f.w, f.h)
  aplicarBorroes(canvas, f.borroes)

  // MARCA D'ÁGUA: o brasão em cinza, no centro, quase transparente.
  if (anxState.brasao) {
    const lado = Math.min(f.w, f.h) * 0.5
    const prop = anxState.brasao.width / anxState.brasao.height
    const lw = prop >= 1 ? lado : lado * prop, lh = prop >= 1 ? lado / prop : lado
    ctx.save()
    ctx.globalAlpha = 0.16
    ctx.drawImage(anxState.brasao, (f.w - lw) / 2, (f.h - lh) / 2, lw, lh)
    ctx.restore()
  }

  carimbarFotoAnexo(ctx, f)
}

/**
 * CARIMBO da foto (07/12/2026, proposta "texto solto no canto"): sem quadro
 * e sem brasão — a marca d'água do brasão no centro já diz de quem é a foto.
 * Só o texto, branco, alinhado à direita no canto inferior, com uma sombra
 * escura suave que segura a leitura sobre céu, parede clara ou foto escura.
 *
 *   06/11/2026 14:32                  data e hora, em destaque
 *   Lot Belvedere · Qd 11 Lt 203      o local (ver localDoCarimboAnexo)
 *   -15.553412, -54.297811            a posição, quando há
 *
 * @param {CanvasRenderingContext2D} ctx
 * @param {{w:number, h:number, quando:Date, pos:{lat:number,lon:number}|null}} f
 */
function carimbarFotoAnexo(ctx, f) {
  const base = Math.min(f.w, f.h)
  const corpoG = Math.max(16, Math.round(base * 0.046))
  const corpoP = Math.max(11, Math.round(base * 0.028))
  const corpoC = Math.max(10, Math.round(base * 0.025))
  const margem = Math.round(base * 0.03), x = f.w - margem
  // Linha de local mais comprida que isto ganha reticências: o carimbo não
  // atravessa a foto.
  const maxLarg = f.w * 2 / 3

  const titulo = f.quando.toLocaleDateString('pt-BR') + ' '
    + f.quando.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
  const linhas = [{ txt: titulo, corpo: corpoG, peso: 700 }]
  const local = localDoCarimboAnexo()
  if (local) linhas.push({ txt: local, corpo: corpoP, peso: 600 })
  if (f.pos) linhas.push({ txt: f.pos.lat.toFixed(6) + ', ' + f.pos.lon.toFixed(6), corpo: corpoC, peso: 400 })

  ctx.save()
  ctx.textAlign = 'right'; ctx.textBaseline = 'alphabetic'
  let y = f.h - margem
  for (let i = linhas.length - 1; i >= 0; i--) {
    const l = linhas[i]
    ctx.font = `${l.peso} ${l.corpo}px Arial, sans-serif`
    const txt = cortarNaLarguraAnexo(ctx, l.txt, maxLarg)
    // Duas passadas de sombra: a larga desenha o halo, a curta firma a borda.
    ctx.fillStyle = '#fff'
    ctx.shadowColor = 'rgba(0,0,0,.55)'; ctx.shadowBlur = l.corpo * 0.5; ctx.shadowOffsetY = 0
    ctx.fillText(txt, x, y)
    ctx.shadowColor = 'rgba(0,0,0,.7)'; ctx.shadowBlur = Math.max(2, l.corpo * 0.12); ctx.shadowOffsetY = Math.max(1, l.corpo * 0.05)
    ctx.fillText(txt, x, y)
    y -= l.corpo * (i === 1 ? 1.32 : 1.28)
  }
  ctx.restore()
}

/**
 * A linha de LOCAL do carimbo: o que identifica onde a foto foi feita naquele
 * formulário.
 *
 *   com quadra/lote     bairro · Qd · Lt (a peça de Obras ligada a imóvel;
 *                       quadra e lote sozinhos se repetem entre bairros)
 *   sem quadra/lote     logradouro, número · bairro (o "Local da infração"
 *                       de Posturas, que nem sempre tem imóvel)
 *   nada preenchido     sem a linha: nada é inventado
 *
 * Lida na hora de desenhar: preencher o endereço com a foto ainda no
 * preparo atualiza o carimbo no próximo redesenho.
 * @returns {string}
 */
function localDoCarimboAnexo() {
  const v = id => document.getElementById(id)?.value.trim() || ''
  const bairro = v('nd-im-bairro'), quadra = v('nd-im-quadra'), lote = v('nd-im-lote')
  if (quadra || lote) {
    return [bairro, [quadra && 'Qd ' + quadra, lote && 'Lt ' + lote].filter(Boolean).join(' ')].filter(Boolean).join(' · ')
  }
  const rua = [v('nd-im-logradouro'), v('nd-im-numero')].filter(Boolean).join(', ')
  return [rua, bairro].filter(Boolean).join(' · ')
}

/** O texto cabe em `max` px? Senão, corta com reticências. */
function cortarNaLarguraAnexo(ctx, txt, max) {
  if (ctx.measureText(txt).width <= max) return txt
  let s = txt
  while (s.length > 1 && ctx.measureText(s + '…').width > max) s = s.slice(0, -1)
  return s.trimEnd() + '…'
}

// ── ONDE A FOTO FOI FEITA ────────────────────────────────────

/**
 * Procura a posição da foto e redesenha o carimbo quando ela chega.
 *
 * Da CÂMERA, é o GPS do aparelho agora (a melhor leitura, como na vistoria).
 * Da GALERIA, é a posição que a câmera gravou dentro do arquivo (EXIF) — a de
 * agora seria a de onde o fiscal está, não a de onde a foto foi feita.
 * Sem nenhuma das duas, o carimbo sai sem as linhas de latitude e longitude.
 *
 * @param {Object} f a foto em preparo (anxState.foto) @param {Blob} arq @param {boolean} daCamera
 */
async function buscarPosicaoFotoAnexo(f, arq, daCamera) {
  const chegou = pos => {
    if (anxState.foto !== f) return   // a janela já foi fechada ou trocada
    f.pos = { lat: pos.lat, lon: pos.lon }
    desenharFotoAnexo()
  }
  try {
    if (!daCamera) {
      const pos = await posicaoExifAnexo(arq)
      if (pos) chegou(pos)
      return
    }
    if (!navigator.geolocation) return
    await melhorPosicaoGps({ aCadaMelhora: chegou, esperaMs: 12000 })
  } catch (_) { /* sem posição: o carimbo sai sem ela */ }
}

/**
 * Lê a latitude e a longitude gravadas num JPEG (bloco EXIF, diretório GPS).
 * @param {File} arq @returns {Promise<{lat:number, lon:number}|null>}
 */
async function posicaoExifAnexo(arq) {
  // O EXIF fica no começo do arquivo; 256 KB cobrem com folga.
  const v = new DataView(await arq.slice(0, 262144).arrayBuffer())
  if (v.byteLength < 4 || v.getUint16(0) !== 0xFFD8) return null
  let o = 2
  while (o + 4 <= v.byteLength) {
    const marca = v.getUint16(o), tam = v.getUint16(o + 2)
    if (marca === 0xFFE1 && o + 10 <= v.byteLength && v.getUint32(o + 4) === 0x45786966) {   // "Exif"
      const t = o + 10                                   // início do TIFF
      const le = v.getUint16(t) === 0x4949               // "II" = little-endian
      const u16 = p => v.getUint16(p, le), u32 = p => v.getUint32(p, le)
      /** Posição do valor de uma etiqueta num diretório, ou 0. */
      const achar = (dir, etiqueta) => {
        for (let i = 0, n = u16(dir); i < n; i++) if (u16(dir + 2 + i * 12) === etiqueta) return dir + 2 + i * 12 + 8
        return 0
      }
      const gps = achar(t + u32(t + 4), 0x8825)
      if (!gps) return null
      const dir = t + u32(gps)
      /** Graus, minutos e segundos (três frações) em graus decimais. */
      const graus = etiqueta => {
        const onde = achar(dir, etiqueta)
        if (!onde) return null
        const p = t + u32(onde)
        const fr = i => u32(p + i * 8) / (u32(p + i * 8 + 4) || 1)
        return fr(0) + fr(1) / 60 + fr(2) / 3600
      }
      const sinal = etiqueta => { const onde = achar(dir, etiqueta); return onde ? String.fromCharCode(v.getUint8(onde)) : '' }
      const lat = graus(2), lon = graus(4)
      if (lat === null || lon === null || (!lat && !lon)) return null
      return { lat: sinal(1) === 'S' ? -lat : lat, lon: sinal(3) === 'W' ? -lon : lon }
    }
    if ((marca & 0xFF00) !== 0xFF00 || marca === 0xFFDA) return null
    o += 2 + tam
  }
  return null
}

/** Toque na foto: borra ali. O raio vem do controle de tamanho. @param {MouseEvent} ev */
function borrarNaFotoAnexo(ev) {
  const f = anxState.foto, canvas = document.getElementById('anxf-canvas')
  if (!f) return
  const r = canvas.getBoundingClientRect()
  const tamanho = Number(document.getElementById('anxf-raio').value) || 6
  f.borroes.push({
    x: (ev.clientX - r.left) * (f.w / r.width),
    y: (ev.clientY - r.top) * (f.h / r.height),
    r: Math.min(f.w, f.h) * tamanho / 100,
  })
  desenharFotoAnexo()
}

function desfazerBorraoAnexo() {
  if (!anxState.foto?.borroes.length) { toast('Não há borrão para desfazer.', 'aviso'); return }
  anxState.foto.borroes.pop()
  desenharFotoAnexo()
}

function fecharFotoAnexo() {
  anxState.foto = null
  anxState.procurando = false
  fModalBtn('m-anexo-foto')
}

/** Junta a foto como está na tela — já com carimbo, marca d'água e borrões. */
function juntarFotoAnexo(mesmoProcurando = false) {
  const f = anxState.foto
  if (!f) return
  // A procura de rostos ainda não terminou: a foto subiria sem os borrões
  // automáticos. O fiscal decide — pode já ter borrado pelo toque.
  if (anxState.procurando && !mesmoProcurando) {
    confirmarAcao({
      titulo: 'A procura de rostos não terminou',
      mensagem: 'Os rostos que você não borrou pelo toque vão aparecer na foto. Juntar assim mesmo?',
      textoBtn: 'Juntar assim mesmo',
      onConfirm: async () => juntarFotoAnexo(true),
    })
    return
  }
  const titulo = document.getElementById('anxf-titulo').value.trim()
  document.getElementById('anxf-canvas').toBlob(async blob => {
    if (!blob) { toast('Não foi possível preparar a foto.', 'err'); return }
    const carimbo = horaLocalAnexo(f.quando).slice(0, 16).replace(/[-: ]/g, '')
    fecharFotoAnexo()
    await enviarAnexoDoc(blob, `foto-${carimbo}.jpg`, titulo || 'Foto', f.quando, f.daVistoria)
  }, 'image/jpeg', 0.86)
}
