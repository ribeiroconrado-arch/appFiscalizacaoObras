// ══════════════════════════════════════════════
// RUA E BAIRRO — o combobox padrão (.ac-wrap/.ac-list, ver DESIGN-SYSTEM.md)
// sobre os dois campos de texto de um endereço, com a relação rua↔bairro de
// Parâmetros › Ruas e bairros (13/12/2026).
//
// Antes cada campo tinha um <datalist>, a lista do navegador: no iPhone ela
// mal aparece, no Android vira três palavras em cima do teclado, e com o
// bairro já preenchido ela só mostrava ele mesmo. A conta da rua também
// rodava a cada letra: quem digitava "RUA AMAZONAS" passava por "RUA A", que
// existe, e ficava com o bairro DELA.
//
// Regras:
//  · o bairro só é sugerido com a rua DEFINIDA (escolhida na lista, Enter ou
//    saída do campo), nunca no meio da digitação;
//  · rua de um bairro só: preenche. De vários: os dela vêm primeiro na lista;
//  · trocar a rua desfaz o bairro que o SISTEMA tinha posto; o que a pessoa
//    escolheu fica (quem chama avisa, se não for da rua);
//  · o campo continua sendo um <input> comum: quem lê ou grava `.value` não
//    percebe diferença, e sem rede ele aceita o que se digitar;
//  · tocou no campo, a lista APARECE: com o que já se sabe, com "Carregando"
//    ou com o aviso de que a rede falhou — nunca nada.
// ══════════════════════════════════════════════

const ComboEndereco = (() => {
  /** A aba Bairros inteira, uma vez por página. @type {Promise<string[]>|null} */
  let todos = null
  /** A mesma lista depois de chegar, para abrir sem esperar. @type {string[]|null} */
  let jaVieram = null

  /** Desiste em 8 s e tenta mais uma vez: no celular, a rede some por instantes. */
  const pedir = async (url, tentativas = 2) => {
    const corte = new AbortController()
    const relogio = setTimeout(() => corte.abort(), 8000)
    try {
      const r = await fetch(url, { headers: { Accept: 'application/json' }, signal: corte.signal })
      if (!r.ok) throw new Error('sem lista')
      return await r.json()
    } catch (e) {
      if (tentativas < 2) throw e
      return pedir(url, tentativas - 1)
    } finally { clearTimeout(relogio) }
  }
  const todosOsBairros = () => (todos ??= pedir('/api/enderecos/bairros').then(d => (jaVieram = d.bairros.map(b => b.nome)))
    .catch(e => { todos = null; throw e }))

  /** Sem acento, caixa, pontuação nem espaço: "Jd. Luciana" = "JD LUCIANA". */
  const chave = t => _semAcento(t).replace(/[^a-z0-9]+/g, ' ').trim()
  const casa = (texto, q) => { const t = ' ' + chave(texto); return chave(q).split(' ').every(p => t.includes(p)) }

  /**
   * Veste um <input> com a lista flutuante.
   * @param {HTMLInputElement} inp
   * @param {{buscar: (termo:string, digitando:boolean) => Promise<{grupo?:string, valor:string, sub?:string, dado?:any}[]|null>,
   *          agora?: (termo:string, digitando:boolean) => {grupo?:string, valor:string}[]|null,
   *          escolher: (o:{valor:string, dado?:any}) => void, sair: () => void, vazio: string, minimo?: number, espera?: number}} op
   *   `buscar` devolve null quando não há o que mostrar (a lista fecha); `agora`
   *   é a resposta que não depende da rede, ou null se ainda depende.
   */
  function vestir(inp, op) {
    const caixa = document.createElement('div')
    caixa.className = 'ac-wrap combo-end'
    inp.before(caixa)
    inp.setAttribute('role', 'combobox')
    inp.setAttribute('aria-expanded', 'false')
    const lista = document.createElement('div')
    lista.className = 'ac-list'
    const limpar = Object.assign(document.createElement('button'),
      { type: 'button', className: 'clr-btn', tabIndex: -1, title: 'Limpar', innerHTML: '&times;' })
    caixa.append(inp, limpar, lista)

    let ops = [], ativo = -1, vez = 0, timer = null, aberto = false, digitou = false, falhou = false
    const travado = () => inp.readOnly || inp.disabled

    /**
     * Do lado em que cabe. O teclado do iPad e do celular cobre a metade de
     * baixo da tela sem mudar o tamanho da página: a lista abria atrás dele.
     */
    const posicionar = () => {
      lista.classList.remove('para-cima')
      lista.style.maxHeight = ''
      const vv = window.visualViewport
      let topo = vv ? vv.offsetTop : 0, base = vv ? vv.offsetTop + vv.height : innerHeight
      for (let el = caixa.parentElement; el; el = el.parentElement) {
        if (!/auto|scroll|hidden/.test(getComputedStyle(el).overflowY)) continue
        const r = el.getBoundingClientRect()
        topo = Math.max(topo, r.top); base = Math.min(base, r.bottom)
        break
      }
      const r = caixa.getBoundingClientRect(), quer = lista.offsetHeight
      const abaixo = base - r.bottom - 12, acima = r.top - topo - 12
      if (abaixo >= quer) return
      const cima = acima > abaixo
      lista.classList.toggle('para-cima', cima)
      lista.style.maxHeight = Math.max(96, Math.min(230, cima ? acima : abaixo)) + 'px'
    }
    window.visualViewport?.addEventListener('resize', () => { if (lista.classList.contains('open')) posicionar() })

    /** Abre a lista com um recado no lugar das opções. @param {string} texto */
    const recado = texto => {
      ops = []; ativo = -1
      lista.innerHTML = `<div class="ac-empty">${esc(texto)}</div>`
      lista.classList.add('open')
      inp.setAttribute('aria-expanded', 'true')
      posicionar()
    }
    const pintar = () => {
      let grupo = null
      lista.innerHTML = ops.length ? ops.map((o, i) => {
        const cab = o.grupo && o.grupo !== grupo ? `<div class="ac-grupo">${esc(o.grupo)}</div>` : ''
        grupo = o.grupo
        return `${cab}<div class="ac-item${i === ativo ? ' ativo' : ''}${o.valor === inp.value.trim() ? ' escolhido' : ''}" data-i="${i}" role="option">${esc(o.valor)}${o.sub ? `<span class="ac-sub">${esc(o.sub)}</span>` : ''}</div>`
      }).join('') : `<div class="ac-empty">${esc(op.vazio)}</div>`
      lista.classList.add('open')
      inp.setAttribute('aria-expanded', 'true')
      posicionar()
      lista.querySelector('.ac-item.ativo')?.scrollIntoView({ block: 'nearest' })
    }
    const esconder = () => {
      lista.classList.remove('open')
      inp.setAttribute('aria-expanded', 'false')
      ativo = -1
    }
    const fechar = () => { aberto = false; vez++; clearTimeout(timer); esconder() }
    /** A resposta que chega atrasada é jogada fora: a de "CUI" não cobre a de "CUIABA". */
    const atualizar = async () => {
      falhou = false
      const minha = ++vez, termo = inp.value.trim()
      const pronto = op.agora?.(termo, digitou)
      if (pronto) { ops = pronto; ativo = -1; pintar(); return }
      if (termo.length < (op.minimo || 0)) { esconder(); return }
      // Digitando, a lista de antes fica até a nova chegar, sem piscar.
      if (!lista.classList.contains('open')) recado('Carregando…')
      let r
      try { r = await op.buscar(termo, digitou) } catch {
        if (minha === vez && aberto) { falhou = true; recado('A lista não carregou. Confira a internet e toque de novo no campo.') }
        return
      }
      if (minha !== vez || !aberto) return
      ops = r || []; ativo = -1
      if (r) pintar(); else esconder()
    }
    const abrir = () => {
      if (travado()) return
      aberto = true; digitou = false
      atualizar()
    }
    const escolher = o => {
      inp.value = o.valor
      limparCampoInvalido(inp.id)
      digitou = false
      fechar()
      op.escolher(o)
    }

    inp.addEventListener('focus', abrir)
    // Tocar num campo que JÁ tem o foco não dispara `focus`: depois do Esc, da
    // rede que falhou ou do teclado recolhido, a lista não voltava mais.
    inp.addEventListener('click', () => { if (!travado() && (falhou || !lista.classList.contains('open'))) { aberto = true; atualizar() } })
    inp.addEventListener('input', () => {
      aberto = true; digitou = true
      clearTimeout(timer)
      vez++   // o que estava a caminho já não serve
      timer = setTimeout(atualizar, op.espera || 0)
    })
    inp.addEventListener('keydown', ev => {
      const visivel = lista.classList.contains('open')
      if ((ev.key === 'ArrowDown' || ev.key === 'ArrowUp') && !travado()) {
        ev.preventDefault()
        if (!visivel) { aberto = true; atualizar(); return }
        ativo = Math.max(0, Math.min(ops.length - 1, ativo + (ev.key === 'ArrowDown' ? 1 : -1)))
        pintar()
      } else if (ev.key === 'Enter' && visivel) {
        ev.preventDefault()
        // Sem seta, o Enter só escolhe quando não há dúvida; senão vale o digitado.
        const o = ops[ativo] || (ops.length === 1 ? ops[0] : null)
        if (o) escolher(o)
        inp.blur()
      } else if (ev.key === 'Escape' && visivel) {
        ev.stopPropagation()
        fechar()
      }
    })
    inp.addEventListener('blur', () => { fechar(); if (digitou) { digitou = false; op.sair() } })
    // mousedown, e não click: acontece ANTES do blur que fecharia a lista.
    lista.addEventListener('mousedown', ev => {
      ev.preventDefault()   // rolar a lista pela barra não tira o foco do campo
      const item = ev.target.closest('.ac-item')
      if (item) { escolher(ops[Number(item.dataset.i)]); inp.blur() }
    })
    limpar.addEventListener('mousedown', ev => ev.preventDefault())
    limpar.addEventListener('click', () => {
      if (travado()) return
      inp.value = ''
      inp.dispatchEvent(new Event('input', { bubbles: true }))
      inp.focus()
    })
  }

  /**
   * Liga os dois campos de um endereço.
   * @param {{rua:string, bairro:string, sugestao:string, aoMudar?:() => void}} c ids dos campos e
   *   da caixa de sugestão; `aoMudar` roda quando o SISTEMA muda a rua ou o bairro.
   */
  function ligar(c) {
    const rua = document.getElementById(c.rua), bairro = document.getElementById(c.bairro), caixa = document.getElementById(c.sugestao)
    if (!rua || !bairro) return null
    /** @type {{rua:string, bairros:string[]}} a última rua conferida e os bairros dela */
    let atual = { rua: '', bairros: [] }
    let automatico = null   // o bairro que o sistema pôs (e pode tirar)
    const avisar = () => c.aoMudar?.()

    const sugerir = () => {
      const n = atual.bairros.length
      if (!n || bairro.value.trim() || bairro.readOnly || bairro.disabled) { caixa.hidden = true; return }
      caixa.hidden = false
      caixa.innerHTML = n > 4 ? `<span>Esta rua passa por ${n} bairros. Toque no campo para escolher.</span>`
        : '<span>Bairros desta rua:</span> ' + atual.bairros.map(b => `<button type="button">${esc(b)}</button>`).join('')
    }
    caixa.addEventListener('click', ev => {
      const b = ev.target.closest('button')
      if (b) { bairro.value = b.textContent; limparCampoInvalido(c.bairro); automatico = null; caixa.hidden = true; avisar() }
    })

    /** @param {string} nome @param {string[]} bairros */
    const aplicar = (nome, bairros) => {
      atual = { rua: nome, bairros }
      if (!bairro.readOnly && !bairro.disabled) {
        const valor = bairro.value.trim()
        if (valor && valor === automatico && !bairros.includes(valor)) bairro.value = ''
        if (!bairro.value.trim()) automatico = null
        if (bairros.length === 1 && !bairro.value.trim()) {
          bairro.value = automatico = bairros[0]
          limparCampoInvalido(c.bairro)
        }
      }
      sugerir()
      avisar()
    }

    /**
     * Os bairros de uma rua. Quem pergunta pela mesma ao mesmo tempo (a saída
     * da rua e a entrada no bairro) espera a MESMA resposta: eram duas, uma
     * descartava a outra e a rua ficava com os bairros da anterior.
     */
    const aCaminho = new Map()
    const consultar = nome => {
      if (!aCaminho.has(nome)) {
        aCaminho.set(nome, pedir('/api/enderecos/bairros?rua=' + encodeURIComponent(nome))
          .then(d => ({ certa: d.rua, bairros: d.da_rua ? d.bairros.map(b => b.nome) : [] }))
          .finally(() => aCaminho.delete(nome)))
      }
      return aCaminho.get(nome)
    }

    /** Os bairros da rua que está no campo, se ainda não são os conhecidos. */
    const conhecer = async () => {
      const nome = rua.value.trim()
      if (nome === atual.rua) return
      atual = { rua: '', bairros: [] }
      if (!nome) return
      const d = await consultar(nome)
      if (rua.value.trim() === nome) atual = { rua: nome, bairros: d.bairros }
    }

    /**
     * A rua do campo vale: acerta a grafia pela lista ("avenida amazonas" →
     * "AV AMAZONAS") e sugere o bairro. Sem rede, fica como foi digitada.
     */
    const definir = async () => {
      const nome = rua.value.trim()
      if (!nome) { aplicar('', []); return }
      let d
      try { d = await consultar(nome) } catch {
        if (rua.value.trim() === nome) { atual = { rua: '', bairros: [] }; sugerir(); avisar() }
        return
      }
      if (rua.value.trim() !== nome) return   // mudou enquanto se perguntava
      if (d.certa && !rua.readOnly && !rua.disabled) rua.value = d.certa
      aplicar(rua.value.trim(), d.bairros)
    }

    /** As opções de bairro com o que já se sabe. @param {string} q @param {string[]} lista */
    const opcoesDeBairro = (q, lista) => {
      const daRua = atual.bairros
      const primeiros = daRua.filter(b => !q || casa(b, q)).map(valor => ({ grupo: 'Desta rua', valor }))
      // Rua com bairros: só os dela, até a pessoa digitar outro nome.
      if (daRua.length && !q) return primeiros
      return [...primeiros, ...lista.filter(b => !daRua.includes(b) && (!q || casa(b, q)))
        .map(valor => ({ grupo: daRua.length ? 'Outros bairros' : undefined, valor }))]
    }

    // A lista dos bairros vem já na entrada do endereço, para o campo do bairro
    // abrir na hora.
    for (const campo of [rua, bairro]) campo.addEventListener('focus', () => { todosOsBairros().catch(() => {}) })

    vestir(rua, {
      espera: 200,
      minimo: 2,
      vazio: 'Rua fora da lista: pode gravar como foi digitada',
      buscar: async termo => {
        if (termo.length < 2) return null
        const d = await pedir('/api/enderecos/logradouros?q=' + encodeURIComponent(termo))
        return d.logradouros.map(l => ({ valor: l.nome, dado: l.bairros,
          sub: l.bairros.length > 3 ? l.bairros.slice(0, 2).join(', ') + ` e mais ${l.bairros.length - 2} bairros` : l.bairros.join(', ') }))
      },
      escolher: o => aplicar(o.valor, o.dado),
      sair: definir,
    })

    vestir(bairro, {
      vazio: 'Nenhum bairro encontrado',
      agora: (termo, digitando) => {
        if (rua.value.trim() !== atual.rua) return null
        const q = digitando ? termo : ''
        return jaVieram || (atual.bairros.length && !q) ? opcoesDeBairro(q, jaVieram || []) : null
      },
      buscar: async (termo, digitando) => {
        try { await conhecer() } catch { /* sem rede: a lista inteira, se houver */ }
        const q = digitando ? termo : ''
        return opcoesDeBairro(q, atual.bairros.length && !q ? [] : await todosOsBairros())
      },
      escolher: () => { automatico = null; sugerir(); avisar() },
      sair: async () => {
        automatico = null
        // O digitado por extenso, com outra caixa ou acento, vira o da lista.
        const v = bairro.value.trim()
        try {
          const certo = v && (await todosOsBairros()).find(b => chave(b) === chave(v))
          if (certo && bairro.value.trim() === v) bairro.value = certo
        } catch { /* fica como está */ }
        sugerir()
        avisar()
      },
    })

    return {
      definir,
      /** Os bairros ligados à rua do campo. */
      bairrosDaRua: () => (atual.rua === rua.value.trim() ? atual.bairros : []),
      /** Formulário novo: esquece a rua e o bairro de antes. */
      zerar() { atual = { rua: '', bairros: [] }; automatico = null; caixa.hidden = true },
    }
  }

  return { ligar, todosOsBairros, chave }
})()
