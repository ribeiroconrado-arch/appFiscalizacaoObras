const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const fonte=fs.readFileSync('public/js/mapa.js','utf8'),ctx={};
vm.runInNewContext(fonte.slice(fonte.indexOf('const NUMERO_PASSAGEM_M'),fonte.indexOf('/**\n * Escreve o número de cada lote visível'))+'\n;Object.assign(globalThis,{lugaresDoNumero,pedacosDoNumero})',ctx);

// Metros em volta de Primavera do Leste ↔ graus.
const LA=-15.56,LO=-54.29,KX=111320*Math.cos(LA*Math.PI/180),KY=110574;
const poligono=(...aneis)=>({type:'Polygon',coordinates:aneis.map(a=>[...a,a[0]].map(([x,y])=>[LO+x/KX,LA+y/KY]))});
const centro=(x,y)=>({lat:LA+y/KY,lng:LO+x/KX});
const metros=l=>[(l.lng-LO)*KX,(l.lat-LA)*KY];
const entre=(v,a,b)=>assert.ok(v>a&&v<b,`${v} fora de ${a}–${b}`);

test('centro dentro do lote: o número fica no centro, como sempre foi',()=>{
  const c=centro(6,15),r=ctx.pedacosDoNumero(poligono([[0,0],[12,0],[12,30],[0,30]]),c);
  assert.equal(r.length,1);assert.equal(r[0],c);
});

test('lote em L: um número só, dentro dele',()=>{
  const r=ctx.pedacosDoNumero(poligono([[0,0],[40,0],[40,8],[8,8],[8,40],[0,40]]),centro(13,13));
  assert.equal(r.length,1);const [x,y]=metros(r[0]);
  assert.ok((x>0&&x<40&&y>0&&y<8)||(x>0&&x<8&&y>0&&y<40),`${x},${y} fora do L`);
});

test('dois pedaços ligados por passagem de 1 m: um número em cada, o maior primeiro',()=>{
  // 0–40 e 100–170, com dois vizinhos no meio e a passagem atrás deles (o 139B).
  const r=ctx.pedacosDoNumero(poligono([[0,0],[170,0],[170,60],[100,60],[100,1],[40,1],[40,50],[0,50]]),centro(95,28));
  assert.equal(r.length,2);
  const [a,b]=r.map(metros);entre(a[0],110,160);entre(a[1],15,45);entre(b[0],10,30);entre(b[1],15,35);
});

test('furo no meio: o número não cai no lote de dentro',()=>{
  const r=ctx.pedacosDoNumero(poligono([[0,0],[60,0],[60,60],[0,60]],[[20,20],[40,20],[40,40],[20,40]]),centro(30,30));
  assert.equal(r.length,1);const [x,y]=metros(r[0]);assert.ok(!(x>20&&x<40&&y>20&&y<40),`${x},${y} no furo`);
});

test('lote fino demais ou sem contorno fica no centro',()=>{
  const c=centro(3,3);assert.deepEqual([...ctx.pedacosDoNumero(poligono([[0,0],[9,0],[9,.9],[.9,.9],[.9,9],[0,9]]),c)],[c]);
  assert.deepEqual([...ctx.pedacosDoNumero(undefined,c)],[c]);
});

test('calculado uma vez por lote',()=>{
  let n=0;const camada={feature:{geometry:poligono([[0,0],[12,0],[12,30],[0,30]])},_map:{},getCenter(){n++;return centro(6,15)}};
  assert.equal(ctx.lugaresDoNumero(camada),ctx.lugaresDoNumero(camada));assert.equal(n,1);
});
