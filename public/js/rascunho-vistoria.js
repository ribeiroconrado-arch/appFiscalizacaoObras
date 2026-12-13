/**
 * O RASCUNHO DA VISTORIA NO APARELHO (13/12/2026).
 *
 * As respostas vão ao servidor a cada mudança, mas há um intervalo em que só
 * existem na memória — e a página pode ser descartada nele: o aparelho abriu a
 * câmera, o sinal caiu, a aba recarregou. Aqui fica a cópia do que o servidor
 * ainda NÃO confirmou:
 *   telas  a etapa, as respostas pendentes, a conclusão, o parecer, o lembrete
 *          e o item livre aberto — e o formulário da vistoria nova;
 *   fotos  a foto já tirada e ainda não recebida pelo servidor.
 *
 * IndexedDB, e não localStorage: foto é binário e não cabe na cota dele. Cada
 * registro é do usuário que o fez; o que ficou para trás vence em 7 dias. A
 * foto sai daqui só quando o servidor a confirma (ou o fiscal a descarta).
 *
 * Sem IndexedDB (navegação privada antiga), tudo segue como antes: as funções
 * não fazem nada e nenhuma delas lança erro.
 */
const RascunhoVistoria = (() => {
  const VALIDADE_MS = 7 * 24 * 60 * 60 * 1000
  let banco = null

  function abrir() {
    banco ||= new Promise((res, rej) => {
      const p = indexedDB.open('geurb-vistoria', 1)
      p.onupgradeneeded = () => {
        p.result.createObjectStore('telas', { keyPath: 'chave' })
        p.result.createObjectStore('fotos', { keyPath: 'id', autoIncrement: true }).createIndex('chave', 'chave')
      }
      p.onsuccess = () => res(p.result)
      p.onerror = () => rej(p.error)
    })
    return banco
  }
  /** Uma operação num depósito. Falha vira `reserva`: o rascunho nunca derruba a tela. */
  async function op(deposito, modo, fn, reserva = null) {
    try {
      const db = await abrir()
      return await new Promise((res, rej) => {
        const t = db.transaction(deposito, modo), r = fn(t.objectStore(deposito))
        t.oncomplete = () => res(r?.result ?? reserva)
        t.onerror = t.onabort = () => rej(t.error)
      })
    } catch (e) { console.warn('rascunho:', e); return reserva }
  }

  const chave = (uid, v) => `${uid}:${v}`
  const vivo = r => r && Date.now() - r.t < VALIDADE_MS

  return {
    /** @param {number} uid @param {number|string} v a vistoria, ou "nova:obras" */
    guardar: (uid, v, dados) => op('telas', 'readwrite', s => s.put({ chave: chave(uid, v), t: Date.now(), dados })),
    async ler(uid, v) { const r = await op('telas', 'readonly', s => s.get(chave(uid, v))); return vivo(r) ? r.dados : null },
    apagar: (uid, v) => op('telas', 'readwrite', s => s.delete(chave(uid, v))),

    /** Guarda a foto tirada. Devolve o id dela no aparelho, ou null se não coube. */
    guardarFoto: (uid, v, foto) => op('fotos', 'readwrite', s => s.add({ chave: chave(uid, v), t: Date.now(), ...foto })),
    trocarFoto: (uid, v, id, foto) => id == null ? null : op('fotos', 'readwrite', s => s.put({ id, chave: chave(uid, v), t: Date.now(), ...foto })),
    apagarFoto: id => id == null ? null : op('fotos', 'readwrite', s => s.delete(id)),
    fotos: (uid, v) => op('fotos', 'readonly', s => s.index('chave').getAll(chave(uid, v)), []),

    /** Tira do aparelho o que venceu. */
    async limparVencidos() {
      for (const dep of ['telas', 'fotos']) {
        await op(dep, 'readwrite', s => {
          const c = s.openCursor()
          c.onsuccess = () => { const k = c.result; if (!k) return; if (!vivo(k.value)) k.delete(); k.continue() }
        })
      }
    },
  }
})()
