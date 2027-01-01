// Os nomes dos bairros no mapa (escolherRotulosDeBairro, bairros-contorno.js):
// nenhum por cima do outro, e o bairro maior tem a vez.
const { test } = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm')
const ctx = { console }
ctx.window = ctx
vm.createContext(ctx)
vm.runInContext(fs.readFileSync('public/js/bairros-contorno.js', 'utf8') + '\n;globalThis.escolher = escolherRotulosDeBairro;globalThis.textos = textosDoBairro', ctx)
const item = (x, y, area, ...largs) => ({ x, y, area, textos: largs.map(larg => ({ larg, alt: 16 })) })

test('com espaço, fica o primeiro texto, no centro', () => {
  assert.deepEqual(JSON.parse(JSON.stringify(ctx.escolher([item(0, 0, 1, 80, 40), item(200, 0, 1, 80, 40)]))),
    [{ texto: 0, dy: 0 }, { texto: 0, dy: 0 }])
})

test('o nome que não cabe vira a abreviação; o maior escolhe primeiro', () => {
  const [menor, maior] = ctx.escolher([item(0, 0, 1, 100, 30), item(70, 0, 9, 100, 30)])
  assert.equal(maior.texto, 0)
  assert.equal(menor.texto, 1)
})

test('sem lugar nenhum, o bairro menor fica sem nome', () => {
  const [a, b, c, d] = ctx.escolher([item(0, 0, 9, 80), item(0, 1, 8, 80), item(0, 2, 7, 80), item(0, 3, 6, 80)])
  assert.ok(a && !d, 'o maior aparece e o menor não')
  assert.ok([b, c].some(x => x === null))
})

test('nenhum par se sobrepõe, com cem bairros amontoados', () => {
  const its = Array.from({ length: 100 }, (_, i) => item((i * 37) % 300, (i * 53) % 200, i, 90, 45))
  const postos = ctx.escolher(its).map((e, i) => e && { x: its[i].x, y: its[i].y + e.dy, l: its[i].textos[e.texto].larg }).filter(Boolean)
  assert.ok(postos.length > 10)
  postos.forEach((p, i) => postos.slice(i + 1).forEach(q =>
    assert.ok(Math.abs(p.x - q.x) >= (p.l + q.l) / 2 || Math.abs(p.y - q.y) >= 16)))
})

test('de longe, a abreviação; do zoom 16 em diante, o nome oficial que couber no bairro', () => {
  const p = { nome: 'JD VITORIA II', apelido: 'Vitória II', nome_oficial: 'LOTEAMENTO JARDIM VITÓRIA II', abreviacao: 'Jd. Vitória II' }
  const le = (zoom, larg, q = p) => ctx.textos(q, zoom, larg, s => s.length * 10).map(t => t.linhas.join('/'))
  assert.deepEqual([...le(15, 999)], ['Jd. Vitória II'])
  assert.equal(le(16, 300)[0], 'LOTEAMENTO JARDIM VITÓRIA II')
  assert.deepEqual([...le(16, 150)], ['LOTEAMENTO/JARDIM VITÓRIA II', 'Jd. Vitória II'])
  assert.deepEqual([...le(16, 50)], ['Jd. Vitória II'])
  assert.deepEqual([...le(17, 50)], ['LOTEAMENTO JARDIM VITÓRIA II', 'Jd. Vitória II'])
  assert.deepEqual([...le(16, 10, { nome: 'CENTRO' })], ['CENTRO'], 'sem abreviação, nunca fica sem opção')
})
