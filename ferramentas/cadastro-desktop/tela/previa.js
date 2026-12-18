'use strict'
// A janela da pré-visualização: pede ao processo principal uma página de 100
// linhas por vez (filtrada e procurada lá), e só desenha.
const $ = id => document.getElementById(id)
const fmt = n => Number(n).toLocaleString('pt-BR')
const esc = s => { const e = document.createElement('span'); e.textContent = s ?? ''; return e.innerHTML }
// Medida em padrão brasileiro: "1234.50" → "1.234,50".
const medida = v => v === null || v === undefined ? '<span class="nulo">—</span>'
  : Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const CAMPOS = ['area_terreno_m2', 'testada_m', 'medida_fundo', 'medida_lado_direito', 'medida_lado_esquerdo']

const estado = { pagina: 1, filtro: 'todos', busca: '', paginas: 1 }
let pedido = 0

function celulaDeMedida([antes, depois], tipo) {
  // No alterado, a medida que mudou aparece "antes → depois".
  if (tipo === 'alterado' && antes !== depois) {
    return `<td class="n muda"><span class="antes">${medida(antes)}</span><span class="seta">→</span><span class="depois">${medida(depois)}</span></td>`
  }
  return `<td class="n">${medida(depois)}</td>`
}

async function carregar() {
  const meu = ++pedido
  const r = await window.cadastro.previaPagina({ pagina: estado.pagina, filtro: estado.filtro, busca: estado.busca })
  if (meu !== pedido) return   // chegou uma resposta mais nova
  if (r.vazia) {
    $('linhas').innerHTML = ''
    $('vazio').textContent = 'O resultado mudou ou ainda não foi gerado. Clique em Gerar na janela principal.'
    $('vazio').hidden = false
    $('contagem').textContent = ''
    estado.paginas = 1
    pintarPaginacao(1)
    return
  }
  estado.pagina = r.pagina
  estado.paginas = r.paginas
  $('linhas').innerHTML = r.linhas.map(l => `<tr>
      <td class="insc">${esc(l.inscricao)}</td>
      <td><span class="etq ${l.tipo}">${l.tipo === 'novo' ? 'Novo' : 'Alterado'}</span></td>
      <td class="bai">${l.bairro ? esc(l.bairro) : '<span class="nulo">—</span>'}</td>
      <td>${esc(l.quadra ?? '')}</td>
      <td>${esc(l.lote ?? '')}</td>
      <td class="end">${l.endereco ? esc(l.endereco) : '<span class="nulo">—</span>'}</td>
      <td class="dono">${l.proprietario ? esc(l.proprietario) : '<span class="nulo">—</span>'}${l.outros ? ` <span class="mais">+${fmt(l.outros)}</span>` : ''}</td>
      ${CAMPOS.map(c => celulaDeMedida(l.medidas[c], l.tipo)).join('')}
    </tr>`).join('')
  $('vazio').hidden = r.total > 0
  $('vazio').textContent = 'Nenhum imóvel com este filtro.'
  const de = r.total ? (r.pagina - 1) * r.porPagina + 1 : 0
  const ate = Math.min(r.pagina * r.porPagina, r.total)
  $('contagem').textContent = r.total ? `Mostrando ${fmt(de)}–${fmt(ate)} de ${fmt(r.total)}` : '0 imóveis'
  pintarPaginacao(r.paginas)
  $('linhas').closest('.tabela-caixa').scrollTop = 0
}

function pintarPaginacao(paginas) {
  $('pagina').value = estado.pagina
  $('pagina').max = paginas
  $('paginas').textContent = fmt(paginas)
  $('primeira').disabled = $('anterior').disabled = estado.pagina <= 1
  $('proxima').disabled = $('ultima').disabled = estado.pagina >= paginas
}

const irPara = p => { estado.pagina = Math.min(Math.max(1, p), estado.paginas); carregar() }
$('primeira').addEventListener('click', () => irPara(1))
$('anterior').addEventListener('click', () => irPara(estado.pagina - 1))
$('proxima').addEventListener('click', () => irPara(estado.pagina + 1))
$('ultima').addEventListener('click', () => irPara(estado.paginas))
$('pagina').addEventListener('change', e => irPara(Number(e.target.value) || 1))

for (const b of document.querySelectorAll('[data-filtro]')) {
  b.addEventListener('click', () => {
    for (const o of document.querySelectorAll('[data-filtro]')) o.setAttribute('aria-pressed', String(o === b))
    estado.filtro = b.dataset.filtro
    estado.pagina = 1
    carregar()
  })
}

let espera = null
$('busca').addEventListener('input', e => {
  clearTimeout(espera)
  espera = setTimeout(() => { estado.busca = e.target.value; estado.pagina = 1; carregar() }, 250)
})

// Teclado: ← → trocam de página (fora do campo de busca).
document.addEventListener('keydown', e => {
  if (e.target.matches('input')) return
  if (e.key === 'ArrowRight' && estado.pagina < estado.paginas) irPara(estado.pagina + 1)
  if (e.key === 'ArrowLeft' && estado.pagina > 1) irPara(estado.pagina - 1)
})

// Gerou de novo na janela principal: recomeça da primeira página.
window.cadastro.aoMudarPrevia(() => { estado.pagina = 1; carregar() })
carregar()
