// Erros do cadastro: cliques seguidos nos cartões não viram uma fila de pedidos (carregarErrosDoCadastro).
const { test } = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm')
const volta = () => new Promise(r => setImmediate(r))

function tela() {
  const pedidos = [], pintadas = []
  const ctx = { console, URLSearchParams, Date, setTimeout, clearTimeout, confState: { aba: 'cadastro' },
    document: { querySelector: () => null, getElementById: () => null },
    _confPedir: url => new Promise((ok, falha) => pedidos.push({ url, ok, falha })) }
  ctx.window = ctx
  vm.createContext(ctx)
  vm.runInContext(fs.readFileSync('public/js/erros-cadastro.js', 'utf8')
    + '\n;pintarErrosDoCadastro = () => pintou(errosCad.dados);globalThis.E = errosCad;globalThis.carregar = carregarErrosDoCadastro;globalThis.cartao = _ecCartao', Object.assign(ctx, { pintou: d => pintadas.push(d) }))
  ctx.E.bairro = ''
  return { ctx, pedidos, pintadas }
}

test('cinco cliques seguidos: só dois pedidos, e vale o último', async () => {
  const { ctx, pedidos, pintadas } = tela()
  for (const c of ['1', '2', '3', '2', '3']) ctx.cartao(c)
  assert.equal(pedidos.length, 1)
  pedidos[0].ok({ nome: 'velha' }); await volta()
  assert.equal(pedidos.length, 2)
  assert.match(pedidos[1].url, /cartao=3/)
  assert.equal(pintadas.length, 0, 'a resposta da escolha antiga não aparece')
  pedidos[1].ok({ nome: 'nova' }); await volta()
  assert.equal(pintadas.at(-1).nome, 'nova')
})

test('voltar a um cartão já carregado não pede de novo; uma mudança pede', async () => {
  const { ctx, pedidos, pintadas } = tela()
  ctx.cartao('1'); pedidos[0].ok({ nome: 'um' }); await volta()
  ctx.cartao('2'); pedidos[1].ok({ nome: 'dois' }); await volta()
  ctx.cartao('1')
  assert.equal(pedidos.length, 2)
  assert.equal(pintadas.at(-1).nome, 'um')
  ctx.carregar()
  assert.equal(pedidos.length, 3)
})

test('mudança durante um pedido: a resposta anterior a ela é descartada', async () => {
  const { ctx, pedidos, pintadas } = tela()
  ctx.cartao('1'); ctx.carregar()
  pedidos[0].ok({ nome: 'antes' }); await volta()
  assert.equal(pintadas.length, 0)
  pedidos[1].ok({ nome: 'depois' }); await volta()
  assert.equal(pintadas.at(-1).nome, 'depois')
})

test('falha aparece, não fica guardada e não trava a tela', async () => {
  const { ctx, pedidos, pintadas } = tela()
  ctx.cartao('1'); pedidos[0].falha(new Error('sem rede')); await volta()
  assert.equal(pintadas.at(-1).erro, 'sem rede')
  ctx.carregar(); assert.equal(pedidos.length, 2)
  pedidos[1].ok({ nome: 'voltou' }); await volta()
  assert.equal(pintadas.at(-1).nome, 'voltou')
})
