'use strict'
// A tela: só mostra e pede. Arquivos e caminhos ficam com o processo principal.
const $ = id => document.getElementById(id)
const fmt = n => Number(n).toLocaleString('pt-BR')
const mb = b => b < 1048576 ? Math.max(1, Math.round(b / 1024)).toLocaleString('pt-BR') + ' KB'
  : (b / 1048576).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' MB'
const data = iso => { const d = new Date(iso); return isNaN(d) ? '—' : d.toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) }
const temos = { ref: false, planilha: false }

function texto(el, html) { el.innerHTML = html }
function esc(s) { const e = document.createElement('span'); e.textContent = s ?? ''; return e.innerHTML }

function pronto() {
  $('b-gerar').disabled = !(temos.ref && temos.planilha)
  $('resultado').hidden = true
  $('erro').hidden = true
  $('p4').hidden = true
  $('andamento').textContent = ''
}

$('b-ref').addEventListener('click', async () => {
  const r = await window.cadastro.escolherReferencia()
  if (!r) return
  if (r.erro) {
    temos.ref = false
    texto($('ref-info'), `<span class="ruim">${esc(r.erro)}</span>`)
  } else {
    temos.ref = true
    texto($('ref-info'), `<b>${esc(r.nome)}</b><span>gerada em ${data(r.geradaEm)} · ${fmt(r.total)} imóveis no sistema</span>`)
    $('p1').classList.add('feito')
  }
  pronto()
})

$('b-planilha').addEventListener('click', async () => {
  const r = await window.cadastro.escolherPlanilha()
  if (!r) return
  temos.planilha = true
  texto($('planilha-info'), `<b>${esc(r.nome)}</b><span>${mb(r.bytes)}</span>`)
  $('p2').classList.add('feito')
  pronto()
})

$('b-medidas').addEventListener('click', async () => {
  const r = await window.cadastro.escolherMedidas()
  if (!r) return
  texto($('medidas-info'), `<b>${esc(r.nome)}</b><span>${mb(r.bytes)} · cruza pela inscrição</span>`)
  $('b-tirar-medidas').hidden = false
  $('p-medidas').classList.add('feito')
  pronto()
})

$('b-tirar-medidas').addEventListener('click', async () => {
  await window.cadastro.tirarMedidas()
  $('medidas-info').textContent = 'Nenhuma — o arquivo sai sem cruzar medidas'
  $('b-tirar-medidas').hidden = true
  $('p-medidas').classList.remove('feito')
  pronto()
})

window.cadastro.aoProgredir(linhas => { $('andamento').textContent = `Lendo… ${fmt(linhas)} linhas` })

$('b-gerar').addEventListener('click', async () => {
  pronto()
  $('b-gerar').disabled = true
  $('andamento').textContent = 'Lendo a planilha…'
  const r = await window.cadastro.gerar()
  $('b-gerar').disabled = false
  $('andamento').textContent = ''
  if (r.erro) { $('erro').textContent = r.erro; $('erro').hidden = false; return }

  const s = r.resumo
  const cartao = (n, rot, classe = '') => `<div class="num-cartao ${classe}"><b>${fmt(n)}</b><span>${rot}</span></div>`
  texto($('numeros'), [
    cartao(s.linhas, 'linhas lidas'),
    cartao(s.imoveis, 'imóveis na planilha'),
    cartao(s.novos, 'novos', s.novos ? 'destaque' : ''),
    cartao(s.alterados + s.sem_codigo, 'alterados', s.alterados + s.sem_codigo ? 'destaque' : ''),
    cartao(s.iguais, 'iguais'),
    cartao(s.ausentes, 'sumiram da planilha', s.ausentes ? 'alerta' : ''),
    s.reaparecidos ? cartao(s.reaparecidos, 'voltaram') : '',
  ].join(''))

  const x = s.cruzamento
  $('cruzamento').hidden = !x
  if (x) {
    texto($('numeros-medidas'), [
      cartao(x.inscricoes, 'inscrições na planilha de medidas'),
      cartao(x.casaram, 'casaram com o cadastro', x.casaram ? 'destaque' : ''),
      cartao(x.mudaram, 'com medida nova ou diferente', x.mudaram ? 'destaque' : ''),
      cartao(x.cadastro_sem_medida, 'do cadastro sem medida', x.cadastro_sem_medida ? 'alerta' : ''),
      cartao(x.so_nas_medidas, 'só na planilha de medidas', x.so_nas_medidas ? 'alerta' : ''),
    ].join(''))
  }

  const avisos = []
  if (x) {
    const faltaCol = ['area_terreno_m2', 'testada_m', 'medida_fundo', 'medida_lado_direito', 'medida_lado_esquerdo']
      .filter(c => !x.colunas.includes(c))
    const nomes = { area_terreno_m2: 'área do terreno', testada_m: 'testada', medida_fundo: 'fundo',
      medida_lado_direito: 'lado direito', medida_lado_esquerdo: 'lado esquerdo' }
    if (faltaCol.length) avisos.push(`<div class="aviso alerta">A planilha de medidas não tem: ${faltaCol.map(c => nomes[c]).join(', ')}.
      Nesses campos fica o que o sistema já tem.</div>`)
    if (x.so_nas_medidas) {
      avisos.push(`<div class="aviso">${fmt(x.so_nas_medidas)} inscrição(ões) da planilha de medidas não estão na planilha do cadastro
        e não entram no arquivo${x.so_nas_medidas_no_sistema ? ` — ${fmt(x.so_nas_medidas_no_sistema)} delas o sistema já tem;
        para levar a medida delas, gere com uma planilha do cadastro que as inclua` : ''}.</div>`)
    }
    if (x.invalidas) {
      avisos.push(`<div class="aviso">${fmt(x.invalidas)} linha(s) da planilha de medidas com inscrição que não tem 15 algarismos
        foram ignoradas (ex.: ${x.exemplos_invalidas.map(esc).join(', ')}).</div>`)
    }
    if (x.repetidas) {
      avisos.push(`<div class="aviso">${fmt(x.repetidas)} inscrição(ões) aparecem mais de uma vez na planilha de medidas: vale a última linha.</div>`)
    }
    if (x.sem_nenhuma_medida) {
      avisos.push(`<div class="aviso">${fmt(x.sem_nenhuma_medida)} inscrição(ões) vieram com todas as medidas vazias ou zero:
        o sistema mantém o que já tem.</div>`)
    }
  }
  if (s.medidasMantidas) {
    avisos.push(`<div class="aviso">${fmt(s.medidasMantidas)} imóvel(is) com medida vazia ou zero ficaram com a medida que o sistema já tem.</div>`)
  }
  if (s.pedeConfirmacao) {
    const pct = Math.round(100 * s.ausentes / s.universo)
    avisos.push(`<div class="aviso alerta"><b>${pct}% dos imóveis destes bairros não vieram na planilha.</b>
      Se ela estiver cortada, gere de novo com a planilha completa. Se estiver certa, o sistema vai pedir
      que você confirme as ausências depois de anexar.</div>`)
  }
  if (s.sem_codigo) {
    avisos.push(`<div class="aviso">${fmt(s.sem_codigo)} imóvel(is) de carga antiga ainda sem código de conferência
      vão inteiros desta vez — é normal na primeira vez com o app.</div>`)
  }
  // A coluna de medida que a planilha de medidas traz não está faltando.
  const daPlanilhaDeMedidas = { 'Área Terreno': 'area_terreno_m2', 'Testada Principal': 'testada_m', 'FUNDO': 'medida_fundo',
    'LADO DIR.': 'medida_lado_direito', 'LADO ESQ.': 'medida_lado_esquerdo' }
  const faltando = s.faltando.filter(c => !(x && x.colunas.includes(daPlanilhaDeMedidas[c])))
  if (faltando.length) {
    avisos.push(`<div class="aviso">Colunas que a planilha não tem (o sistema mantém o que já tem nesses campos):
      ${faltando.map(esc).join(', ')}.</div>`)
  }
  if (!s.novos && !s.alterados && !s.sem_codigo && !s.ausentes && !s.reaparecidos) {
    avisos.push('<div class="aviso">Nada mudou desde a referência. O arquivo só confirma que tudo continua igual.</div>')
  }
  texto($('avisos'), avisos.join(''))
  $('salvo-info').textContent = ''
  $('b-previa').hidden = !s.previaLinhas
  $('b-previa').textContent = `Pré-visualizar ${fmt(s.previaLinhas)} imóveis…`
  $('resultado').hidden = false
})

$('b-salvar').addEventListener('click', async () => {
  const r = await window.cadastro.salvar()
  if (!r) return
  if (r.erro) { $('erro').textContent = r.erro; $('erro').hidden = false; return }
  texto($('salvo-info'), `<b>${esc(r.nome)}</b><span>${mb(r.bytes)} · salvo</span>`)
  $('p3').classList.add('feito')
  $('p4').hidden = false
  $('p4').scrollIntoView({ behavior: 'smooth' })
})

$('b-previa').addEventListener('click', async () => {
  const r = await window.cadastro.abrirPrevia()
  if (r?.erro) { $('erro').textContent = r.erro; $('erro').hidden = false }
})

$('b-pasta').addEventListener('click', () => window.cadastro.mostrarNaPasta())

window.cadastro.versao().then(v => { $('rodape').textContent = `FiscObras Cadastro ${v}` })
