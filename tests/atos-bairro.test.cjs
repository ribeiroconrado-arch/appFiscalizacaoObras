// Ficha do bairro (Parâmetros › Bairros): Criação e Relacionados em blocos separados.
//   node tests/atos-bairro.test.cjs
const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), vm=require('node:vm')
const fonte=fs.readFileSync('public/js/parametros.js','utf8')
const trecho=fonte.slice(fonte.indexOf('// ── ATOS DO BAIRRO'), fonte.indexOf('async function salvarBairro'))
const TIPOS=['aprovacao','ampliacao','etapa','regularizacao','retificacao','alteracao','revogacao'].map(v=>({valor:v,rotulo:v}))
function montar(lista,extra={}){
  const campos={}
  const ctx=vm.createContext({parState:{tiposAtoBairro:TIPOS,atosBairro:{lista,ed:null,contorno:null,...extra}},
    esc:x=>String(x),fmtBR:n=>Number(n).toLocaleString('pt-BR',{minimumFractionDigits:2}),lerNumeroBR:Number,toast(){},ICO_EDITAR:'',
    parRot:(r,c)=>`${r}${c}`,parInp:(n,v,x)=>`<input name="${n}" value="${v??''}" ${x}>`,
    document:{getElementById:()=>null,querySelector:q=>({value:campos[q.match(/name="(\w+)"/)[1]]??''})}})
  vm.runInContext(trecho,ctx)
  const html=()=>{const h=vm.runInContext('htmlAtosDoBairro()',ctx),i=h.indexOf('<details');return{criacao:h.slice(0,i),rel:h.slice(i),tudo:h}}
  return {ctx,html,campos,st:ctx.parState.atosBairro,rodar:c=>vm.runInContext(c,ctx)}
}
const ato=(tipo,nome,data,area=null)=>({tipo,ato:nome,data,area_m2:area})
const poncho=()=>[ato('alteracao','Decreto 1841/2019','2019-10-09'),ato('aprovacao','Decreto 1291/2012','2012-08-16',100),
  ato('ampliacao','Decreto 1774/2018','2018-12-14',50),ato('retificacao','Decreto 9/2020','2020-01-01',100)]

test('cada ato aparece só no seu bloco',()=>{
  const h=montar(poncho()).html()
  for(const n of ['1291/2012','1774/2018']){assert.ok(h.criacao.includes(n));assert.ok(!h.rel.includes(n))}
  for(const n of ['1841/2019','9/2020']){assert.ok(h.rel.includes(n));assert.ok(!h.criacao.includes(n))}
  assert.ok(h.rel.includes('Relacionados (2)'))
})
test('os relacionados começam recolhidos e guardam se foram abertos',()=>{
  assert.doesNotMatch(montar(poncho()).html().rel,/^<details class="atos-rel" open/)
  assert.match(montar(poncho(),{relAberto:true}).html().rel,/^<details class="atos-rel" open/)
})
test('só a criação entra na soma das áreas',()=>{
  assert.ok(montar(poncho()).html().criacao.includes('150,00 m²'))
})
test('editar e tirar usam o índice da lista inteira',()=>{
  const m=montar(poncho()), i=(m.html(),m.st.lista.findIndex(a=>a.ato==='Decreto 1841/2019'))
  assert.ok(m.html().rel.includes(`editarAtoDoBairro(${i})`))
  m.rodar(`tirarAtoDoBairro(${i})`)
  assert.equal(m.st.lista.length,3); assert.ok(!m.html().tudo.includes('1841/2019'))
})
test('o formulário abre no bloco do botão, com o tipo certo',()=>{
  const m=montar(poncho())
  m.rodar('novoAtoDoBairro(true)'); let h=m.html()
  assert.ok(h.rel.includes('ato_f_ato')&&!h.criacao.includes('ato_f_ato')); assert.match(h.rel,/^<details class="atos-rel" open/)
  assert.match(h.rel,/value="alteracao" selected/)
  m.rodar('novoAtoDoBairro(false)'); h=m.html()
  assert.ok(h.criacao.includes('ato_f_ato')&&!h.rel.includes('ato_f_ato')); assert.match(h.criacao,/value="ampliacao" selected/)
})
test('bairro sem ato de criação propõe a aprovação, mesmo tendo relacionado',()=>{
  const m=montar([ato('alteracao','Decreto 1/2020','2020-01-01')]); m.rodar('novoAtoDoBairro()')
  assert.match(m.html().criacao,/value="aprovacao" selected/)
  assert.ok(m.html().criacao.includes('Nenhum ato de criação informado'))
})
test('o tipo escolhido decide o bloco ao confirmar',()=>{
  const m=montar(poncho()); m.rodar('novoAtoDoBairro(false)')
  Object.assign(m.campos,{ato_f_tipo:'revogacao',ato_f_ato:'Decreto 7/2021',ato_f_data:'2021-01-01'}); m.rodar('confirmarAtoDoBairro()')
  const h=m.html(); assert.ok(h.rel.includes('Decreto 7/2021')); assert.match(h.rel,/^<details class="atos-rel" open/)
})
test('a linha da lista separa criação de relacionados',()=>{
  const m=montar([]); m.ctx.x=poncho()
  assert.equal(m.rodar('resumoDosAtos(x)').replace(/<[^>]+>/g,''),' · +1 ato de criação · 2 relacionados')
  assert.equal(m.rodar('resumoDosAtos(x.slice(1,2))'),'')
})
