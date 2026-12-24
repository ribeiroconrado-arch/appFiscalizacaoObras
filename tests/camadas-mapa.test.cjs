const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
// O registro e o painel de camadas, sem página: o que importa é QUANDO cada camada muda.
function painel(){
  const mudou=[],guardado={};
  const ctx={console,JSON,Object,Math,window:{addEventListener(){}},esc:s=>s,mudou,guardado,
    localStorage:{getItem:()=>null,setItem:(k,v)=>{guardado[k]=JSON.parse(v)}},
    document:{getElementById:()=>null,querySelector:()=>null,querySelectorAll:()=>[],addEventListener(){}},
    fecharPaineisMapa(){mudou.push('fechou')}};
  vm.runInNewContext(fs.readFileSync('public/js/camadas-mapa.js','utf8')+`
    for (const id of ['zoneamento','etapas']) registrarCamada({id,grupo:'X',rotulo:id,padrao:false,aoMudar:l=>mudou.push(id+':'+l)});
    Object.assign(globalThis,{marcarCamada,aplicarCamadasMarcadas,desfazerCamadasMarcadas,camadaMarcada,camadaLigada,ligarCamada,restaurarPadraoCamadas})`,ctx);
  return ctx;
}
const igual=(a,b)=>assert.deepEqual([...a],b);

test('marcar não carrega nada: só o Aplicar liga a camada, guarda e fecha o painel',()=>{
  const p=painel();p.marcarCamada('zoneamento',true);
  igual(p.mudou,[]);assert.equal(p.camadaLigada('zoneamento'),false);assert.equal(p.camadaMarcada('zoneamento'),true);assert.deepEqual(p.guardado,{});
  p.aplicarCamadasMarcadas();
  igual(p.mudou,['zoneamento:true','fechou']);assert.equal(p.camadaLigada('zoneamento'),true);assert.equal(p.guardado['camadas-mapa'].zoneamento,true);
});
test('marcar e desmarcar não deixa mudança; fechar sem aplicar desfaz',()=>{
  const p=painel();p.marcarCamada('lotes',false);p.marcarCamada('lotes',true);p.aplicarCamadasMarcadas();igual(p.mudou,['fechou']);
  p.marcarCamada('lotes',false);p.desfazerCamadasMarcadas();assert.equal(p.camadaMarcada('lotes'),true);assert.equal(p.camadaLigada('lotes'),true);
});
test('zoneamento e etapas se excluem já no painel, e a que sai sai primeiro',()=>{
  const p=painel();p.ligarCamada('etapas',true);p.mudou.length=0;
  p.marcarCamada('zoneamento',true);assert.equal(p.camadaMarcada('etapas'),false);
  p.aplicarCamadasMarcadas();igual(p.mudou,['etapas:false','zoneamento:true','fechou']);
});
test('restaurar padrão também espera o Aplicar',()=>{
  const p=painel();p.ligarCamada('zoneamento',true);p.ligarCamada('lotes',false);p.mudou.length=0;
  p.restaurarPadraoCamadas();igual(p.mudou,[]);assert.equal(p.camadaLigada('zoneamento'),true);
  p.aplicarCamadasMarcadas();igual(p.mudou,['zoneamento:false','fechou']);assert.equal(p.camadaLigada('lotes'),true);
});
