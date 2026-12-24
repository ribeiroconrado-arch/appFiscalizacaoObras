// O sino separado por assunto e o aviso de abertura das leis (painel.js).
const test = require('node:test'), assert = require('node:assert'), fs = require('fs'), vm = require('vm')
const codigo = fs.readFileSync('public/js/painel.js', 'utf8').split('// ── CENTRAL DE NOTIFICAÇÕES')[1].replace(/^[^\n]*\n/, '')

function sino(guardado = {}, dia = '2026-12-24') {
  const els = {}, abertos = [], el = () => ({ dataset: {}, style: {}, innerHTML: '', textContent: '', setAttribute() {} })
  const doc = {
    getElementById: i => els[i] ??= i === 'm-notif' ? { ...el(), dataset: { usuario: '7' } } : el(),
    querySelectorAll: () => [], querySelector: () => (abertos.length ? {} : null),
  }
  const ctx = vm.createContext({ document: doc, console, pState: { atencao: [], notificacoes: [
    { leitura_id: 'doc-1', tipo: 'prazo', titulo: 'Prazo vencido', texto: '', quando: '' },
    { leitura_id: 'lei-1', tipo: 'lei', titulo: 'Lei nova: 1', texto: 'a', quando: '', url: 'https://x/1' },
    { leitura_id: 'lei-2', tipo: 'lei', titulo: 'Lei nova: <2>', texto: 'b', quando: '' },
    { leitura_id: 'parado', tipo: 'lei', falha: true, titulo: 'O rastreador está parado', texto: '', quando: '' }] },
    localStorage: { getItem: k => guardado[k] ?? null, setItem: (k, v) => { guardado[k] = v } },
    esc: s => String(s ?? '').replace(/</g, '&lt;'), openModal: i => abertos.push(i), fModalBtn: () => abertos.pop(),
    Date: class extends Date { toLocaleDateString() { return dia } } })
  vm.runInContext(codigo, ctx)
  return { ctx, els, abertos, guardado, r: c => vm.runInContext(c, ctx) }
}

test('o sino separa documentos de legislação', () => {
  const s = sino()
  s.r("filtrarNotificacoes('legislacao')")
  assert.match(s.els['lista-notificacoes'].innerHTML, /Lei nova: 1/); assert.doesNotMatch(s.els['lista-notificacoes'].innerHTML, /Prazo vencido/)
  s.r("filtrarNotificacoes('documentos')")
  assert.match(s.els['lista-notificacoes'].innerHTML, /Prazo vencido/); assert.doesNotMatch(s.els['lista-notificacoes'].innerHTML, /Lei nova/)
})

test('marcar todas como lidas vale só para o assunto à vista', () => {
  const s = sino()
  s.r("filtrarNotificacoes('legislacao'); lerTodasNotificacoes()")
  assert.deepEqual(JSON.parse(s.guardado['avisos-lidos-v1-7']).sort(), ['lei-1', 'lei-2', 'parado'])
})

test('ao abrir, mostra todas as leis não lidas, sem as falhas do rastreador', () => {
  const s = sino()
  s.r('mostrarLeisNovas()')
  assert.deepEqual(s.abertos, ['m-leis']); assert.equal(s.els['leis-n'].textContent, 2)
  const h = s.els['lista-leis-novas'].innerHTML
  assert.match(h, /Lei nova: 1/); assert.match(h, /&lt;2>/); assert.doesNotMatch(h, /parado/)
})

test('no mesmo dia não repete; no outro dia volta; lei nova no mesmo dia aparece', () => {
  const g = {}
  sino(g).r('mostrarLeisNovas()')
  const mesmo = sino(g); mesmo.r('mostrarLeisNovas()'); assert.deepEqual(mesmo.abertos, [])
  const nova = sino(g); nova.r("pState.notificacoes.push({leitura_id:'lei-3',tipo:'lei',titulo:'Lei 3'}); mostrarLeisNovas()"); assert.deepEqual(nova.abertos, ['m-leis'])
  const outro = sino(g, '2026-12-25'); outro.r('mostrarLeisNovas()'); assert.deepEqual(outro.abertos, ['m-leis'])
})

test('marcadas como lidas, não voltam; e não abre por cima de outra janela', () => {
  const g = {}, s = sino(g)
  s.r('mostrarLeisNovas()'); s.els['leis-lidas'].onclick(); assert.deepEqual(s.abertos, [])
  const outro = sino(g, '2026-12-25'); outro.r('mostrarLeisNovas()'); assert.deepEqual(outro.abertos, [])
  const ocupado = sino(); ocupado.abertos.push('outra'); ocupado.r('mostrarLeisNovas()'); assert.deepEqual(ocupado.abertos, ['outra'])
})
