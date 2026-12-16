'use strict';
// Accept only numeric cells in the supplied XLSX layout. No macros, formulas or external links are executed.
async function readAuditFile(file){
 const model=typeof module==='object'?require('./audit-model.js'):AuditModel;
 function invalid(){throw Error('Vyberte Penzijni_audit.xlsx se zachovanou strukturou nebo JSON uložený v Penzio.')}
 if(file.size>5242880)throw Error('Maximální velikost je 5 MB.');
 const result={};
 if(/\.json$/i.test(file.name)){
  const obj=JSON.parse(await file.text());
  if(obj?.format!=='penzio-audit-1'||!obj.inputs)invalid();
  for(const f of model.fields)result[f.key]=obj.inputs[f.key];
 }else{
  const data=new Uint8Array(await file.arrayBuffer());
  const view=new DataView(data.buffer),u16=n=>view.getUint16(n,true),u32=n=>view.getUint32(n,true);
  let ptr=data.length-22;
  while(ptr>=0&&ptr>data.length-65558&&u32(ptr)!==0x06054b50)ptr--;
  if(ptr<0||u32(ptr)!==0x06054b50)invalid();
  const count=u16(ptr+10),entries=new Map(),decode=b=>new TextDecoder().decode(b);
  if(count>400)invalid();
  ptr=u32(ptr+16);
  for(let i=0;i<count;i++){
   if(u32(ptr)!==0x02014b50)invalid();
   const length=u16(ptr+28),name=decode(data.subarray(ptr+46,ptr+46+length));
   if(entries.has(name))invalid();
   entries.set(name,{method:u16(ptr+10),size:u32(ptr+20),raw:u32(ptr+24),start:u32(ptr+42)});
   ptr+=46+length+u16(ptr+30)+u16(ptr+32);
  }
  async function xml(name){
   const ent=entries.get(name);
   if(!ent||ent.raw>2000000||![0,8].includes(ent.method)||u32(ent.start)!==0x04034b50)invalid();
   const start=ent.start+30+u16(ent.start+26)+u16(ent.start+28);
   let buf=data.slice(start,start+ent.size);
   if(ent.method===8){
    const reader=new Blob([buf]).stream().pipeThrough(new DecompressionStream('deflate-raw')).getReader();
    buf=new Uint8Array(ent.raw);let offset=0;
    for(;;){
     const {value,done}=await reader.read();if(done)break;
     if(offset+value.length>buf.length){await reader.cancel();invalid()}
     buf.set(value,offset);offset+=value.length;
    }
    if(offset!==ent.raw)invalid();
   }
   const text=decode(buf);
   if(/<!DOCTYPE|<!ENTITY/i.test(text))invalid();
   return text.replace(/<!--[\s\S]*?-->/g,'').replace(/<(\/?)\w+:/g,'<$1');
  }
  const attrs=tag=>Object.fromEntries(Array.from(tag.matchAll(/\s([\w:]+)=["']([^"']*)["']/g),m=>[m[1],m[2]]));
  const links=new Map((await xml('xl/_rels/workbook.xml.rels')).match(/<Relationship\s[^>]+>/g)?.map(attrs).map(o=>[o.Id,o.Target]));
  const sheets=new Map((await xml('xl/workbook.xml')).match(/<sheet\s[^>]+>/g)?.map(attrs).map(o=>[o.name,links.get(o['r:id'])]));
  for(const sheet of new Set(model.fields.map(f=>f.sheet))){
   const target=sheets.get(sheet);
   if(!/^(?:\/xl\/)?worksheets\/sheet\d+\.xml$/.test(target))invalid();
   const path=target.startsWith('/')?target.slice(1):'xl/'+target;
   const content=await xml(path),cells=new Map();
   for(const hit of content.matchAll(/<c(\s[^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/g)){
    const attr=attrs(hit[1]);if(!attr.r||!attr.r.startsWith('B'))continue;
    if(cells.has(attr.r))invalid();
    const raw=hit[2]?.match(/<v>\s*([-+.\deE]+)\s*<\/v>/)?.[1];
    cells.set(attr.r,(!attr.t||attr.t==='n')&&!/<f[\s>\/]/.test(hit[2])?Number(raw):NaN);
   }
   for(const f of model.fields.filter(f=>f.sheet===sheet)){
    const n=cells.get(f.cell)*(f.unit==='%'?100:1);
    if(!Number.isFinite(n))throw Error('V buňce '+sheet+'!'+f.cell+' ('+f.label+') vyplňte číslo. Pro nevyužitou položku zadejte 0.');
    result[f.key]=Number(n.toFixed(8));
   }
  }
 }
 model.compute(result);
 return result;
}
if(typeof module==='object')module.exports=readAuditFile;
