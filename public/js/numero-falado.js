/**
 * NÚMERO FALADO (13/12/2026) — o que o reconhecimento de voz devolve quando se
 * dita um número, em algarismos. O mesmo "983" chega como "novecentos e
 * oitenta e três", "nove oito três", "9 8 3", "9.83" ou "900 e 83".
 *
 *   NumeroFalado.ler(palavras)  num CAMPO de número: lê o número do começo;
 *   NumeroFalado.noTexto(t)     num TEXTO corrido: troca só o que é número com
 *                               certeza ("uma obra", "dois fiscais" ficam).
 *
 * Usado pelo ditado (ditado.js) e pelo endereço falado (denuncias.js).
 */
const NumeroFalado = (() => {
  const UNID = { zero: 0, um: 1, uma: 1, dois: 2, duas: 2, tres: 3, quatro: 4, cinco: 5, seis: 6, sete: 7, oito: 8, nove: 9 }
  const DEZ = { dez: 10, onze: 11, doze: 12, treze: 13, quatorze: 14, catorze: 14, quinze: 15, dezesseis: 16, dezessete: 17, dezoito: 18, dezenove: 19 }
  const DEZENAS = { vinte: 20, trinta: 30, quarenta: 40, cinquenta: 50, sessenta: 60, setenta: 70, oitenta: 80, noventa: 90 }
  const CENT = { cem: 100, cento: 100, duzentos: 200, duzentas: 200, trezentos: 300, trezentas: 300, quatrocentos: 400, quatrocentas: 400, quinhentos: 500,
    quinhentas: 500, seiscentos: 600, seiscentas: 600, setecentos: 700, setecentas: 700, oitocentos: 800, oitocentas: 800, novecentos: 900, novecentas: 900 }
  // Casa de cada palavra: depois de uma, só cabe no mesmo número outra menor.
  const CASA = new Map()
  for (const [mapa, casa] of [[UNID, 1], [DEZ, 1.5], [DEZENAS, 2], [CENT, 3]]) for (const [w, v] of Object.entries(mapa)) CASA.set(w, { v, casa })
  CASA.set('mil', { v: 1000, casa: 4 })

  const limpa = w => String(w).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

  /**
   * Agrupa palavras-número vizinhas em números. "cento e vinte e três" é um
   * grupo; "nove oito três" são três (dito algarismo por algarismo).
   * @param {string[]} ws sem acento, minúsculas (o "e" entre eles é aceito)
   * @returns {{v:number, de:number, ate:number, n:number}[]} posições em `ws`
   */
  function grupos(ws) {
    const saida = []
    let g = null
    for (let i = 0; i < ws.length; i++) {
      if (ws[i] === 'e') continue
      const p = CASA.get(ws[i])
      if (!p) break
      const cabe = g && (p.casa === 4 ? !g.mil && g.parcial > 0
        : p.v > 0 && p.casa < g.casa && !(p.casa === 1.5 && g.casa === 2) && g.casa > 1.5 && ws[g.ate] !== 'cem')
      if (!cabe) { if (g) saida.push(g); g = { total: 0, parcial: 0, mil: false, casa: 5, de: i, ate: i, n: 0 } }
      if (p.casa === 4) { g.total = (g.parcial || 1) * 1000; g.parcial = 0; g.mil = true } else g.parcial += p.v
      g.casa = p.casa; g.ate = i; g.n++
    }
    if (g) saida.push(g)
    return saida.map(x => ({ v: x.total + x.parcial, de: x.de, ate: x.ate, n: x.n }))
  }

  /**
   * O número no começo da fala, para um campo de número.
   * @param {string[]} palavras @returns {{numero:string, usadas:number}|null}
   */
  function ler(palavras) {
    const ws = palavras.map(limpa)
    // "meia" é 6 quando se dita algarismo por algarismo.
    if (ws[0] in UNID || ws[0] === 'meia') for (let i = 0; i < ws.length && (ws[i] in UNID || ws[i] === 'meia'); i++) if (ws[i] === 'meia') ws[i] = 'seis'

    const letra = /^(\d+)([a-z])$/.exec(ws[0] || '')
    if (letra) return { numero: letra[1] + letra[2], usadas: 1 }
    if (/^\d[\d.,-]*$/.test(ws[0] || '')) {
      let num = ws[0].replace(/\D/g, ''), i = 1
      for (;;) {
        const k = ws[i] === 'e' ? i + 1 : i, prox = ws[k]
        // "12 de outubro" depois do número é nome de bairro, não algarismo.
        if (!/^\d+$/.test(prox || '') || ws[k + 1] === 'de') break
        const a = Number(num), b = Number(prox)
        if (a >= 1000 && a % 1000 === 0 && b < 1000) num = String(a + b)       // "1000 230"
        else if (a >= 100 && a % 100 === 0 && b < 100) num = String(a + b)     // "900 e 83"
        else if (k === i && prox.length <= 2) num += prox                       // "9 8 3"
        else break
        i = k + 1
      }
      return { numero: num, usadas: i }
    }
    let gs = grupos(ws)
    // "trezentos Sete de Setembro": a palavra antes do "de" é do nome seguinte
    // ("trezentos e sete", com o "e", continua um número só).
    const ult = gs.at(-1)?.ate
    if (ult > 0 && ws[ult + 1] === 'de' && ws[ult - 1] !== 'e') gs = grupos(ws.slice(0, ult))
    return gs.length ? { numero: gs.map(g => g.v).join(''), usadas: gs[gs.length - 1].ate + 1 } : null
  }

  /** Num texto corrido. @param {string} texto */
  function noTexto(texto) {
    // Algarismos soltos e vizinhos, três ou mais: "9 8 3" → "983".
    let t = texto.replace(/(?<![\d.,])\d(?: \d){2,}(?![\d.,]| ?\d)/g, m => m.replace(/ /g, ''))
    const partes = t.split(/(\s+)/)   // palavra, espaço, palavra…
    const pal = []
    partes.forEach((p, i) => { if (i % 2 === 0) pal.push({ i, w: limpa(p).replace(/[.,;:!?]+$/, ''), fim: /[.,;:!?]+$/.exec(p)?.[0] || '' }) })
    for (let k = 0; k < pal.length; k++) {
      if (!CASA.has(pal[k].w)) continue
      // A sequência para na pontuação: "vinte, trinta" são dois números.
      const seq = []
      for (let j = k; j < pal.length && (CASA.has(pal[j].w) || pal[j].w === 'e'); j++) { seq.push(pal[j].w); if (pal[j].fim) break }
      const gs = grupos(seq)
      const trocar = (de, ate, valor) => {
        partes[pal[k + de].i] = valor + pal[k + ate].fim
        for (let x = pal[k + de].i + 1; x <= pal[k + ate].i; x++) partes[x] = ''
      }
      const algarismos = gs.length >= 3 && !seq.slice(0, gs[gs.length - 1].ate).includes('e') && gs.every(g => g.n === 1 && g.v < 10)
      if (algarismos) trocar(0, gs[gs.length - 1].ate, gs.map(g => g.v).join(''))
      else for (const g of gs) if (g.n > 1 || (g.v > 10 && g.v !== 1000)) trocar(g.de, g.ate, String(g.v))
      k += seq.length - 1
    }
    return partes.join('')
  }

  return { ler, noTexto, ehNumero: w => CASA.has(limpa(w)) }
})()
if (typeof module !== 'undefined') module.exports = NumeroFalado
