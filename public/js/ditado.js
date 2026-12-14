/**
 * DITADO POR VOZ (24/11/2026) — o reconhecimento de fala do próprio navegador
 * (Web Speech API), sem custo e sem chave, ACERTADO PARA O ANDROID.
 *
 * ── Por que duplicava ──
 * No Chrome do Android, com `continuous = true`, cada resultado novo vem com o
 * texto dos anteriores repetido (o mesmo trecho final chega duas, três vezes),
 * e somar os resultados escrevia "rua rua cuiabá rua cuiabá 500". Por isso:
 *  - NUNCA modo contínuo: cada SESSÃO ouve uma frase (`continuous = false`) e
 *    termina sozinha na pausa; enquanto o ditado estiver ligado, a sessão
 *    seguinte começa na hora (_reabrir);
 *  - de cada sessão entra só UM texto final — o último resultado final dela,
 *    uma vez (`entregue`);
 *  - entre sessões, o texto que repete o anterior (igual, ou começando por
 *    ele) é cortado (_semRepeticao);
 *  - o parcial (`interimResults`) só aparece na tela, por cima do texto, e
 *    só vai ao campo se a pessoa tocar em outra coisa no meio da frase (o
 *    Salvar, por exemplo): entra provisório, e o final o substitui.
 *
 * ── Nada do que foi dito se perde (14/12/2026) ──
 *  - sessão que termina sem marcar o final (Safari do iPad e do iPhone, e o
 *    Android às vezes) entrega o último parcial;
 *  - o texto entra no campo COMO ELE ESTÁ: o que se digitou durante o ditado
 *    não é mais apagado pela frase seguinte;
 *  - cada ditado tem o seu estado: a última frase de um campo não cai no outro;
 *  - se a tela redesenhou o campo, o texto vai para o novo, do mesmo id;
 *  - campo que sumiu (janela fechada, outra aba) desliga o microfone;
 *  - quem grava no `change`, e não no `input`, também é avisado.
 *
 * ── Onde aparece ──
 * Em TODO campo de texto longo (<textarea>): ao focar o campo surge o botão do
 * microfone no canto dele. O campo com `data-sem-ditado` fica de fora (o que
 * não é texto corrido); `data-ditado-maiusculas` escreve em maiúsculas (a
 * observação da denúncia, como no app antigo). O texto entra onde está o
 * cursor. Comandos falados: "vírgula", "ponto final", "ponto de
 * interrogação", "dois pontos", "nova linha", "parágrafo". Número por extenso
 * entra em algarismos (numero-falado.js).
 *
 * Firefox não tem o reconhecimento: o botão não aparece. No iPhone o Safari
 * tem, mas pior; o microfone do próprio teclado continua valendo.
 */
const Ditado = (() => {
  const Reconhecedor = window.SpeechRecognition || window.webkitSpeechRecognition
  /** A escuta ligada agora, de qualquer campo. @type {{parar:()=>void}|null} */
  let emCurso = null
  const APPLE = /iPad|iPhone|iPod|Macintosh/.test(navigator.userAgent) && !/Chrome|CriOS|Firefox|FxiOS|Edg/.test(navigator.userAgent)
  const SILENCIOS_MAX = 3   // sessões seguidas sem fala: o ditado desliga sozinho e solta o microfone

  /** As palavras comparáveis: sem acento, caixa nem pontuação. */
  const _palavras = t => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().split(/\s+/).map(w => w.replace(/[.,;:!?]+$/, '')).filter(Boolean)

  /**
   * Tira a repetição do Android: o que o texto novo repete do anterior. Por
   * palavra inteira: por letra, "som" seguido de "sombra" virava "bra".
   */
  function _semRepeticao(anterior, novo) {
    const n = novo.trim(), pa = _palavras(anterior), pn = _palavras(n)
    if (!pa.length || !pn.length) return n
    const resto = k => n.split(/\s+/).slice(k).join(' ')
    const fimDe = k => pa.slice(-k).join(' ') === pn.slice(0, k).join(' ')
    // Tudo já dito. Uma palavra só, no fim de uma frase maior, é fala mesmo.
    if (pn.length <= pa.length && fimDe(pn.length) && (pn.length > 1 || pa.length === 1)) return ''
    if (pn.length > pa.length && fimDe(pa.length)) return resto(pa.length)
    // O fim do anterior repetido no começo do novo ("… rua cuiabá" + "cuiabá 500").
    for (let k = Math.min(pa.length, pn.length - 1); k >= 2; k--) if (fimDe(k)) return resto(k)
    return n
  }

  /** Os trechos de uma sessão num texto só, estejam eles em sequência ou repetidos. */
  const _juntar = trechos => trechos.reduce((a, t) => (a + ' ' + _semRepeticao(a, t)).trim(), '')

  /** Os comandos falados viram pontuação. */
  function _pontuar(t) {
    return t
      .replace(/\s*\bponto de interroga[cç][aã]o\b/gi, '?')
      .replace(/\s*\bponto de exclama[cç][aã]o\b/gi, '!')
      .replace(/\s*\bponto final\b/gi, '.')
      .replace(/\s*\bdois pontos\b/gi, ':')
      .replace(/\s*\bv[ií]rgula\b/gi, ',')
      .replace(/\s*\b(nova linha|par[aá]grafo)\b\s*/gi, '\n')
  }

  /**
   * Ouve. Cada frase terminada vai a `aoFinal` uma vez; o que está sendo dito,
   * a `aoParcial`. Com `umaFrase`, para depois da primeira.
   * @param {{aoFinal:(t:string)=>void, aoParcial?:(t:string)=>void, aoFim?:(motivo:string)=>void,
   *   aoRepetido?:()=>void, umaFrase?:boolean}} op — `aoRepetido`: a frase terminou sem nada de novo
   * @returns {{parar:()=>void}|null} null se o navegador não ouve
   */
  function ouvir(op) {
    if (!Reconhecedor) return null
    emCurso?.parar()   // um microfone por vez: o endereço falado e a observação brigavam
    // Fora do HTTPS o navegador nega o microfone sem perguntar.
    if (!window.isSecureContext) { toast('O ditado só funciona no endereço seguro (https) do sistema.', 'err'); return null }
    let ligado = true, silencios = 0, rapidas = 0, ultimo = '', rec = null, encerrado = false
    /** Avisa o fim UMA vez — seja pela pausa, pelo erro ou pelo toque em parar. */
    const encerrar = motivo => { if (encerrado) return; encerrado = true; ligado = false; if (emCurso === controle) emCurso = null; op.aoFim?.(motivo) }

    const abrir = () => {
      const r = new Reconhecedor()
      r.lang = 'pt-BR'
      r.continuous = false
      r.interimResults = true
      r.maxAlternatives = 1
      const nasceu = Date.now()
      let dito = '', pendente = '', falou = false
      /** O que esta sessão ouviu até aqui; só o que ainda não foi entregue sai. */
      const entregar = texto => {
        const limpo = _semRepeticao(dito || ultimo, texto)
        dito = ultimo = texto
        pendente = ''
        op.aoParcial?.('')
        if (limpo) op.aoFinal(limpo)
        else op.aoRepetido?.()
        if (op.umaFrase) { ligado = false; try { r.stop() } catch {} }
      }
      r.onresult = e => {
        const finais = [], todos = []
        for (let i = 0; i < e.results.length; i++) {
          const t = e.results[i][0].transcript.trim()
          if (!t) continue
          todos.push(t)
          if (e.results[i].isFinal) finais.push(t)
        }
        if (todos.length) falou = true
        const final = _juntar(finais)
        // Depois do primeiro final, só o que o CONTINUA: o Android repete o mesmo.
        const continua = t => !dito || (!op.umaFrase && _palavras(t).join(' ').startsWith(_palavras(dito).join(' ') + ' '))
        if (final && continua(final)) entregar(final)
        const tudo = _juntar(todos)
        pendente = finais.length < todos.length && continua(tudo) ? tudo : ''
        if (!encerrado) op.aoParcial?.(pendente ? _semRepeticao(dito, pendente) : '')
      }
      r.onerror = e => {
        if (e.error === 'not-allowed') {
          ligado = false
          toast('O microfone está bloqueado para este site. Libere no cadeado da barra de endereço › Permissões › Microfone.', 'err')
        } else if (e.error === 'service-not-allowed' || e.error === 'language-not-supported') {
          ligado = false
          toast(APPLE ? 'O ditado está desligado neste aparelho. Ligue em Ajustes › Geral › Teclado › Ativar Ditado.'
            : 'Este navegador não oferece o ditado em português. Use o Chrome atualizado ou o microfone do teclado.', 'err')
        } else if (e.error === 'audio-capture') {
          ligado = false
          toast('O microfone não respondeu. Outro aplicativo pode estar usando-o.', 'err')
        } else if (e.error === 'network') {
          ligado = false
          toast('Sem internet: o ditado do navegador precisa de conexão.', 'err')
        } else if (e.error !== 'no-speech' && e.error !== 'aborted') {
          ligado = false
          toast('O ditado parou (' + e.error + '). Toque no microfone para tentar de novo.', 'err')
        }
        // no-speech e aborted: a sessão termina e o onend decide.
      }
      r.onend = () => {
        // Acabou sem marcar o final: vale o que se ouviu.
        if (pendente) entregar(pendente)
        op.aoParcial?.('')
        if (ligado && !falou && Date.now() - nasceu < 700) {
          // Nem chegou a ouvir (o microfone ainda preso à sessão anterior):
          // não é silêncio da pessoa. Espera um pouco mais a cada vez.
          if (++rapidas <= 5) { setTimeout(() => { if (ligado) abrir() }, 250 * rapidas); return }
          toast('O microfone não ficou aberto. Toque nele para tentar de novo, ou use o do teclado.', 'err')
          rec = null
          encerrar('erro')
          return
        }
        rapidas = 0
        silencios = falou ? 0 : silencios + 1
        if (ligado && silencios < SILENCIOS_MAX) { setTimeout(() => { if (ligado) abrir() }, 60); return }
        rec = null
        encerrar(silencios >= SILENCIOS_MAX ? 'silencio' : 'fim')
      }
      rec = r
      // Há Android em que o reconhecimento existe mas nunca começa, e não
      // avisa: em 8 s sem abrir o microfone, desliga e diz.
      let vigia = null, aberto = false
      const naoAbriu = () => {
        if (encerrado || rec !== r) return
        toast('O microfone não abriu. Verifique se o aplicativo do Google está ativo, ou use o microfone do teclado.', 'err')
        try { r.abort() } catch {}
        encerrar('erro')
      }
      // Com a permissão ainda por dar, o tempo é o do usuário lendo o pedido.
      const vigiar = ms => { if (!encerrado && rec === r && !aberto) vigia = setTimeout(naoAbriu, ms) }
      if (navigator.permissions?.query) navigator.permissions.query({ name: 'microphone' }).then(p => vigiar(p.state === 'granted' ? 8000 : 40000), () => vigiar(40000))
      else vigiar(40000)
      for (const ev of ['start', 'audiostart', 'error', 'end']) r.addEventListener(ev, () => { aberto = true; clearTimeout(vigia) })
      try { r.start() } catch {
        clearTimeout(vigia)
        // A sessão de antes ainda não soltou o microfone: tenta de novo já.
        if (ligado && ++rapidas <= 4) { setTimeout(() => { if (ligado) abrir() }, 200 * rapidas); return }
        rec = null; toast('Não foi possível abrir o microfone. Tente de novo.', 'err'); encerrar('erro')
      }
    }
    /** @type {{parar:()=>void}} */
    let controle
    // PARAR fecha o microfone NA HORA (07/12/2026). Antes o botão esperava o
    // navegador terminar a sessão — no Android, segundos — e, se o toque caía
    // no intervalo entre uma frase e a seguinte, não desligava nunca. Agora a
    // tela desliga já; o stop() ainda deixa chegar a última frase dita, e o
    // abort() 1,5 s depois garante que o microfone foi solto.
    controle = {
      parar: () => {
        if (encerrado) return
        const r = rec
        ligado = false
        try { r?.stop() } catch {}
        op.aoParcial?.('')
        encerrar('parou')
        setTimeout(() => { try { r?.abort() } catch {} }, 1500)
      },
    }
    emCurso = controle
    abrir()
    return encerrado ? null : controle
  }

  // ── O BOTÃO NOS CAMPOS DE TEXTO LONGO ──

  let botao = null, alvo = null, sessao = null, dica = null

  const elegivel = el => el instanceof HTMLTextAreaElement && !el.readOnly && !el.disabled && !el.hasAttribute('data-sem-ditado')

  function _criarBotao() {
    botao = document.createElement('button')
    botao.type = 'button'
    botao.className = 'ditado-btn'
    botao.title = 'Ditar por voz'
    botao.setAttribute('aria-label', 'Ditar por voz')
    botao.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2M12 19v3"/></svg>'
    // pointerdown sem default: o campo não perde o foco (nem o teclado do celular some).
    // O mousedown também: no Safari é ele que tira o foco.
    for (const ev of ['pointerdown', 'mousedown']) botao.addEventListener(ev, e => e.preventDefault())
    botao.addEventListener('click', () => { if (alvo) alternar(alvo) })
    botao.style.display = 'none'
    document.body.appendChild(botao)
    dica = document.createElement('div')
    dica.className = 'ditado-parcial'
    dica.hidden = true
    document.body.appendChild(dica)
  }

  /** Põe o botão no canto de baixo, à direita, do campo. */
  function _posicionar() {
    if (!botao || !alvo) return
    const r = alvo.getBoundingClientRect()
    const visivel = r.width > 0 && r.height > 0
    botao.hidden = !visivel
    if (!visivel) return
    botao.style.left = (r.right - botao.offsetWidth - 6) + 'px'
    botao.style.top = (r.bottom - botao.offsetHeight - 6) + 'px'
    if (!dica.hidden) {
      dica.style.left = r.left + 'px'
      dica.style.top = (r.bottom + 4) + 'px'
      dica.style.maxWidth = Math.max(160, r.width) + 'px'
    }
  }

  const naTela = c => c.isConnected && c.getClientRects().length > 0

  /** O campo do ditado; se a tela o redesenhou, o que ficou no lugar dele. */
  function _campoDe(s) {
    if (!s.campo.isConnected && s.campo.id) {
      const novo = document.getElementById(s.campo.id)
      if (novo) {
        if (alvo === s.campo) alvo = novo
        s.campo = novo
        if (sessao === s) novo.classList.add('ditando')
      }
    }
    return naTela(s.campo) ? s.campo : null
  }

  /**
   * Escreve no campo, no lugar do cursor, e avisa quem escuta o campo.
   * @param {object} s o ditado @param {string} texto
   * @param {boolean} provisorio o parcial: o final da mesma frase o substitui
   */
  function _escrever(s, texto, provisorio) {
    const campo = _campoDe(s)
    if (!campo || campo.readOnly || campo.disabled) return
    let antes, depois
    if (s.prov) {
      // Mexeram no texto depois do provisório: ele fica como a pessoa deixou.
      const intacto = campo.value === s.prov.valor
      if (intacto) ({ antes, depois } = s.prov)
      if (!provisorio) s.prov = null
      if (!intacto) return
    } else {
      const ini = document.activeElement === campo ? campo.selectionStart : campo.value === s.valor ? s.de : campo.value.length
      const fim = document.activeElement === campo ? campo.selectionEnd : campo.value === s.valor ? s.ate : campo.value.length
      antes = campo.value.slice(0, ini); depois = campo.value.slice(fim)
    }
    const maiusc = campo.hasAttribute('data-ditado-maiusculas')
    let t = _pontuar(NumeroFalado.noTexto(texto.trim()))
    if (maiusc) t = t.toUpperCase()
    // Maiúscula no começo da frase (campo vazio, ou depois de . ? ! ou linha nova).
    if (!maiusc && (!antes.trim() || /[.?!\n]\s*$/.test(antes))) t = t.charAt(0).toUpperCase() + t.slice(1)
    const sep = !antes || /[\s\n]$/.test(antes) || /^[,.?!:\n]/.test(t) ? '' : ' '
    const sepDepois = /^[\p{L}\p{N}]/u.test(depois) && !/\s$/.test(t) ? ' ' : ''
    let novo = antes + sep + t + sepDepois
    const max = campo.maxLength > 0 ? campo.maxLength : Infinity
    if (novo.length + depois.length > max) novo = novo.slice(0, Math.max(0, max - depois.length))
    campo.value = novo + depois
    campo.setSelectionRange(novo.length, novo.length)
    campo.dispatchEvent(new Event('input', { bubbles: true }))
    s.valor = campo.value; s.de = s.ate = novo.length; s.mudou = true
    s.prov = provisorio ? { antes, depois, valor: campo.value } : null
  }

  /** Há quem grave no `change`, que o navegador não dispara para texto posto por código. */
  function _avisarMudanca(s) {
    if (!s.mudou) return
    s.mudou = false
    s.campo.dispatchEvent(new Event('change', { bubbles: true }))
  }

  /** O que está sendo dito entra já, provisório. */
  function _assentar() { if (sessao?.parcial) _escrever(sessao, sessao.parcial, true) }

  /** Liga ou desliga o ditado no campo. @param {HTMLTextAreaElement} campo */
  function alternar(campo) {
    if (sessao) { const mesmo = sessao.campo === campo; _assentar(); sessao.ctl.parar(); if (mesmo) return }
    if (!Reconhecedor) { toast('Este navegador não dita por voz. Use o microfone do teclado do celular.', 'aviso'); return }
    if (!botao) _criarBotao()
    alvo = campo
    const s = { campo, valor: campo.value, de: campo.selectionStart ?? campo.value.length, ate: campo.selectionEnd ?? campo.value.length,
      prov: null, parcial: '', mudou: false, ctl: null }
    let vigia = null, acabou = false
    s.ctl = ouvir({
      // A última frase pode chegar já com o ditado desligado.
      aoFinal: t => { _escrever(s, t, false); if (acabou) _avisarMudanca(s) },
      aoRepetido: () => { s.prov = null },
      aoParcial: t => {
        s.parcial = t
        if (sessao && sessao !== s) return
        dica.textContent = t; dica.hidden = !t || !_campoDe(s); _posicionar()
      },
      aoFim: motivo => {
        acabou = true
        clearInterval(vigia)
        s.campo.classList.remove('ditando')
        if (sessao === s) {
          sessao = null
          botao?.classList.remove('ouvindo')
          dica.hidden = true
          if (document.activeElement !== s.campo) botao.style.display = 'none'
        }
        _avisarMudanca(s)
        if (motivo === 'silencio') toast('Ditado desligado: nenhuma fala por alguns segundos.', 'aviso')
      },
    })
    if (!s.ctl || acabou) return
    sessao = s
    // A janela fechou ou trocou de aba: ninguém mais vê o campo, solta o microfone.
    vigia = setInterval(() => { if (!_campoDe(s)) s.ctl.parar() }, 600)
    campo.classList.add('ditando')
    botao?.classList.add('ouvindo')
    if (elegivel(campo)) { botao.style.display = ''; _posicionar() }
  }

  if (Reconhecedor) {
    document.addEventListener('focusin', e => {
      if (!elegivel(e.target)) return
      if (!botao) _criarBotao()
      if (sessao && _campoDe(sessao) !== e.target) parar()
      alvo = e.target
      botao.classList.toggle('ouvindo', !!sessao)
      botao.style.display = ''   // antes de posicionar: escondido, ele mede zero
      _posicionar()
    })
    document.addEventListener('focusout', e => {
      if (e.target !== alvo || !botao) return
      // O botão some com o foco; ditando, fica (o celular pode fechar o teclado).
      setTimeout(() => { if (!sessao && document.activeElement !== alvo) botao.style.display = 'none' }, 150)
    })
    // Tocou em outra coisa no meio da frase (o Salvar): o que já se ouviu entra.
    document.addEventListener('pointerdown', e => { if (sessao && e.target !== sessao.campo) _assentar() }, true)
    document.addEventListener('visibilitychange', () => { if (document.hidden) parar() })
    window.addEventListener('scroll', _posicionar, true)
    window.addEventListener('resize', _posicionar)
  }

  /** Para o ditado em curso, se houver (a tela que fecha solta o microfone). */
  function parar() { if (sessao) { _assentar(); sessao.ctl.parar() } }

  return { ouvir, alternar, parar, disponivel: !!Reconhecedor, _semRepeticao, _pontuar }
})()
