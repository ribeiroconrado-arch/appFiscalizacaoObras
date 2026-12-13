// Números ditados (#05): node --test tests/numero-falado.test.cjs
const test = require('node:test'), assert = require('node:assert')
const N = require('../public/js/numero-falado.js')
const campo = t => N.ler(t.split(' '))?.numero ?? null

test('campo de número: o mesmo 983 de todas as formas', () => {
  for (const t of ['novecentos e oitenta e três', 'nove oito três', '9 8 3', '9.83', '9-8-3', '900 e 83', '900 83', '983', 'nove oitenta e três']) assert.equal(campo(t), '983', t)
})
test('campo de número: outros valores', () => {
  const casos = { 'mil duzentos e trinta': '1230', 'dois mil e quinze': '2015', '1.230': '1230', 'cento e um': '101', 'cem': '100', 'zero': '0',
    'um zero cinco': '105', 'meia dois': '62', '45b': '45b', 'vinte três': '23', 'mil': '1000', 'doze': '12' }
  for (const [t, v] of Object.entries(casos)) assert.equal(campo(t), v, t)
  assert.equal(campo('parque eldorado'), null)
})
test('o que vem depois do número não entra nele', () => {
  assert.deepEqual(N.ler('trezentos jardim riva'.split(' ')), { numero: '300', usadas: 1 })
  assert.deepEqual(N.ler('300 12 de outubro'.split(' ')), { numero: '300', usadas: 1 })
  assert.deepEqual(N.ler('trezentos sete de setembro'.split(' ')), { numero: '300', usadas: 1 })
})
test('texto corrido: troca o que é número e respeita o resto', () => {
  const casos = {
    'casa novecentos e oitenta e três, nos fundos': 'casa 983, nos fundos',
    'uma obra com dois fiscais e um muro': 'uma obra com dois fiscais e um muro',
    'lote 9 8 3 vazio': 'lote 983 vazio',
    'protocolo nove oito três': 'protocolo 983',
    'prazo de trinta dias': 'prazo de 30 dias',
    'entre vinte e cinco e trinta metros': 'entre 25 e 30 metros',
    'vinte, trinta e quarenta': '20, 30 e 40',
    'Rua Sete de Setembro': 'Rua Sete de Setembro',
    'mediu 3,50 por 12': 'mediu 3,50 por 12',
    'uma ou duas vezes': 'uma ou duas vezes',
  }
  for (const [t, v] of Object.entries(casos)) assert.equal(N.noTexto(t), v, t)
})
