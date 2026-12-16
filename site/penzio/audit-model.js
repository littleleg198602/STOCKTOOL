'use strict';
const AuditModel=(()=>{
 const node=typeof module==='object';
 const spec=node?require('./audit-inputs.js'):auditInputs;
 const factors=node?require('./model.js').factor:factor;
 const fields=Object.entries(spec).map(([key,[sheet,label,value,unit]])=>{
  const pct=unit==='%',cash=unit.startsWith('Kč');
  const [min,max]=({V4:[1900,2200],V11:[1,100],S14:[0,100]})[key]||
    (pct?[-50,50]:cash?[0,9999999999]:[0,120]);
  return {key,sheet,label,value,unit,min,max,cell:'B'+key.slice(1),digits:pct?4:cash||['V17','V18'].includes(key)?2:0};
 });
 const defaults=Object.fromEntries(fields.map(f=>[f.key,f.value]));
 function valid(f,n){
  return Number.isFinite(n)&&n>=f.min&&n<=f.max&&Math.abs(Number(n.toFixed(f.digits))-n)<1e-8;
 }
 function compute(a){
  for(const f of fields)if(!valid(f,a?.[f.key]))throw Error('Zkontrolujte '+f.sheet+'!'+f.cell+' ('+f.label+').');
  const horizon=Math.max(0,a.V6-a.V5),months=horizon*12;
  const initial=a.S4+a.S5+a.S6,own=a.S7+a.S10+a.S12,employer=a.S9+a.S11,deposit=own+a.S8+employer;
  const shortRent=Math.max(0,a.V9-a.V10),draw=factors(a.V13,a.V11*12);
  const needed=shortRent*draw.sum/draw.growth;
  function projection(rate){
   const f=factors(rate,months);
   const capital=initial*f.growth+deposit*f.sum;
   const missing=Math.max(0,needed-capital);
   return {rate,capital,missing,extra:months?missing/f.sum:0};
  }
  const main=projection(a.V12);
  const rent=main.capital*draw.growth/draw.sum;
  const reserve=a.V8*a.V15,free=a.V7-a.V8-own;
  const disability=[0,1,2].map(i=>{
   const monthly=Math.max(0,a.V8-a['P'+(4+i)]-a['P'+(7+i)]);
   return {monthly,missing:Math.max(0,monthly*months-a['P'+(10+i)])};
  });
  const survivorGap=Math.max(0,a.P16-a.P14-a.P15);
  return {...main,horizon,months,shortRent,needed,initial,own,employer,deposit,rent,income:a.V10+rent,
   tax:a.S13*a.S14/100,reserve,reserveGap:Math.max(0,reserve-a.V14),free,after:free-main.extra,
   disability,survivorGap,death:Math.max(0,survivorGap*a.P17*12+a.V16-a.P18),
   scenarios:[a.R4,a.R5,a.R6].map(projection)};
 }
 return {fields,defaults,compute,valid};
})();
if(typeof module==='object')module.exports=AuditModel;
