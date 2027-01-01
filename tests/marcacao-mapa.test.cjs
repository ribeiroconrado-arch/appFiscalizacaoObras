const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const ctx={document:{addEventListener(){}},Object,Map,Set};vm.createContext(ctx);
vm.runInContext(fs.readFileSync('public/js/marcacao-mapa.js','utf8')+'\n'+fs.readFileSync('public/js/zoneamento-lotes.js','utf8')
  +'\n;Object.assign(globalThis,{pontoNosAneis,meioDosAneis,zvState,_zvRecebem,_zvFalta,_zvFrase,_zvEm})',ctx);
const q=(x,y,l=10)=>[[x,y],[x+l,y],[x+l,y+l],[x,y+l],[x,y]];

test('ponto no lote: dentro, fora e no furo',()=>{
  assert.equal(ctx.pontoNosAneis(5,5,[q(0,0)]),true);assert.equal(ctx.pontoNosAneis(15,5,[q(0,0)]),false);
  assert.equal(ctx.pontoNosAneis(5,5,[q(0,0),q(4,4,2)]),false);assert.equal(ctx.pontoNosAneis(2,2,[q(0,0),q(4,4,2)]),true);
});

test('o meio é o do retângulo que envolve o lote',()=>{
  const m=ctx.meioDosAneis([q(0,0),q(20,10)]);assert.deepEqual([...m.caixa],[0,0,30,20]);assert.equal(m.lng,15);assert.equal(m.lat,10);
});

function painel({sem=true,zonas='',fund=''}={}){
  const campos={'zv-sem':{checked:sem},'zv-zonas':{value:zonas},'zv-fund':{value:fund}};
  ctx.document.getElementById=id=>campos[id];ctx.fmtBR=n=>String(n);ctx.esc=s=>s;
  const lotes=[{id:1,zonas:[],aneis:[q(0,0)]},{id:2,zonas:['ZR2'],aneis:[q(10,0)]},{id:3,zonas:['ZR3'],lei:['ZR1'],aneis:[q(20,0)]}]
    .map(l=>({...l,...ctx.meioDosAneis(l.aneis)}));
  ctx.zvState.porId=new Map(lotes.map(l=>[l.id,l]));ctx.zvState.mk=new Set([1,2,3]);ctx.zvState.volta=false;
  return ()=>[...ctx._zvRecebem()].map(l=>l.id);
}

test('quem recebe: só os sem zona, todos, ou (voltando à lei) os informados à mão',()=>{
  assert.deepEqual(painel()(),[1]);assert.deepEqual(painel({sem:false})(),[1,2,3]);
  const r=painel();ctx.zvState.volta=true;assert.deepEqual(r(),[3]);
});

test('o rodapé diz o que falta, na ordem do trabalho',()=>{
  painel();assert.match(ctx._zvFalta(),/Escolha a zona/);
  painel({zonas:'zr1'});assert.match(ctx._zvFalta(),/lei ou o motivo/);
  painel({zonas:'zr1, zc2',fund:'Lei'});assert.equal(ctx._zvFalta(),'');assert.equal(ctx._zvFrase(1),'<b>1 lote</b> recebe <b>ZC2 + ZR1</b>');
  ctx.zvState.mk=new Set([2]);assert.match(ctx._zvFalta(),/já têm zona/);
  ctx.zvState.volta=true;assert.match(ctx._zvFalta(),/informada à mão/);
  ctx.zvState.mk=new Set();assert.match(ctx._zvFalta(),/Marque os lotes/);
});

test('o lote tocado',()=>{painel();assert.equal(ctx._zvEm({lng:15,lat:5}).id,2);assert.equal(ctx._zvEm({lng:99,lat:5}),null)});
