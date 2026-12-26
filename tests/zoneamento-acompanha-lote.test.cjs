const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm')
// Lote corrigido no mapa: a pintura do zoneamento se refaz sozinha (public/js/zoneamento-mapa.js).
function tela(ligada){
  const ouvintes={},esperas=new Map();let n=0
  const ctx={registrarCamada(){},camadaLigada:()=>ligada,document:{addEventListener:(e,f)=>(ouvintes[e]??=[]).push(f),getElementById:()=>null},
    window:{addEventListener(){}},navigator:{},performance,console,
    setTimeout:f=>{esperas.set(++n,f);return n},clearTimeout:i=>esperas.delete(i),setInterval:()=>0,clearInterval(){}}
  vm.createContext(ctx)
  vm.runInContext(fs.readFileSync('public/js/zoneamento-mapa.js','utf8')+';globalThis.znState=znState',ctx)
  esperas.clear()
  const conferencias=[];ctx.carregarZoneamentoDoMapa=mudou=>conferencias.push(mudou)
  return {ctx,conferencias,editar:()=>ouvintes['lotes-alterados'].forEach(f=>f()),passar:()=>{const f=[...esperas.values()];esperas.clear();f.forEach(x=>x())}}
}
test('com a camada ligada, várias correções seguidas geram uma conferência só',()=>{
  const t=tela(true);t.editar();t.editar();t.editar()
  assert.deepEqual(t.conferencias,[]);t.passar();assert.deepEqual(t.conferencias,[true])
})
test('com a camada desligada não baixa nada, mas ao religar confere de novo',()=>{
  const t=tela(false);t.ctx.znState.conferidoEm=Date.now();t.editar();t.passar()
  assert.deepEqual(t.conferencias,[]);assert.equal(t.ctx.znState.conferidoEm,0)
})
