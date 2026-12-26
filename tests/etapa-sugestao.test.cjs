const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm')
// A leitura do arquivo escolhe sozinha entre bairro novo, etapa e revisão (public/js/importacoes.js).
async function ler(contagem,somaEm){
  const fonte=fs.readFileSync('public/js/importacoes.js','utf8').replace(/\r\n/g,'\n'),pedidos=[],nos={}
  const no=id=>nos[id]??={disabled:false,hidden:false,innerHTML:'',textContent:''}
  const trecho=n=>{const i=fonte.search(new RegExp('(async )?function '+n+'\\('));assert.ok(i>=0,n);return fonte.slice(i,fonte.indexOf('\n}',i)+2)}
  const ctx={impState:{arquivo:{},etapa:{modo:'novo',de:'',ato:'',soNovos:true}},document:{getElementById:no},esc:String,
    FormData:class{constructor(){this.v={}}append(k,v){this.v[k]=v}},
    _bairrosQueRecebemEtapa:async()=>[],_htmlEscolhaDaEtapa:()=>'',_htmlConferenciaArquivo:()=>'',
    _impPedir:async(_,{body:{v}})=>{const modo=v.etapa_modo||(v.etapa_de?'etapa':'novo');pedidos.push(modo)
      // Como o servidor: com importação aberta, só a etapa é aceita.
      return {bairro:'CASTELANDIA VI',lidos:1,etapa_sugerida:modo==='novo'?'CASTELANDIA VI':null,
        etapa:modo==='novo'?null:{modo,contagem},soma_em:modo==='etapa'?somaEm:null,pode_gravar:modo==='etapa'||(modo==='revisao'&&!somaEm)}}}
  vm.runInNewContext(['_etapaSugerida','_impCamposDaEtapa','_lerArquivoDaImportacao'].map(trecho).join('\n'),ctx)
  await ctx._lerArquivoDaImportacao()
  return {pedidos,modo:ctx.impState.etapa.modo,botao:no('imp-gravar'),erro:no('imp-conferencia').innerHTML}
}
const sobreposto={existe:0,novo:0,numero:0,sobre:1}
test('lote sobreposto em bairro com rascunho aberto fica como etapa e soma no rascunho',async()=>{
  const r=await ler(sobreposto,{id:129,status:'rascunho'})
  assert.equal(r.erro,'');assert.deepEqual(r.pedidos,['novo','etapa']);assert.equal(r.modo,'etapa')
  assert.equal(r.botao.disabled,false);assert.equal(r.botao.textContent,'Somar 1 lote ao rascunho')
})
test('sem importação aberta, o mesmo arquivo continua sugerido como revisão',async()=>{
  const r=await ler(sobreposto,null)
  assert.equal(r.erro,'');assert.deepEqual(r.pedidos,['novo','etapa','revisao']);assert.equal(r.modo,'revisao');assert.equal(r.botao.disabled,false)
})
