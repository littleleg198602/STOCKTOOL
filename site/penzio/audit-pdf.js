'use strict';
function auditReport(a,o,source){
 const page=document.createElement('canvas');
 page.width=1785;page.height=2526;
 const c=page.getContext('2d');c.scale(3,3);
 const ink='#143e37',muted='#465f61',teal='#007967',light='#e5f7ef';
 function box(x,y,w,h,color){c.fillStyle=color;c.fillRect(x,y,w,h)}
 function line(txt,x,y,size=10,bold=false,max=510,align='left',color=ink){
  c.font=(bold?'700 ':'400 ')+size+'px DM, sans-serif';c.textAlign=align;c.fillStyle=color;c.fillText(txt,x,y,max);
 }
 function group(x,y,title,rows){
  line(title,x,y,13,true,240,'left',teal);
  rows.forEach(([key,v],i)=>{
   const top=y+21+i*20;
   if(i%2===0)box(x,top-13,254,19,'#f1f7f5');
   line(key,x+4,top,9.7,false,143,'left',muted);line(v,x+250,top,10,true,101,'right');
  })
 }
 const amount=x=>money(Math.abs(x)<.5?0:x),extra=v=>o.horizon?amount(v.extra):'—';
 box(0,0,595,842,'white');
 line('Penzio',32,46,21,true,110,'left',teal);line('Penzijní audit '+a.V4,561,44,16,true,280,'right');
 line(source+'   /   '+new Date().toLocaleDateString('cs-CZ'),32,68,10,false,510,'left',muted);
 box(32,82,531,78,light);
 [['Příjem v důchodu',amount(o.income)],['Cílový příjem',amount(a.V9)],['Po navýšení spoření',o.horizon?amount(o.after):'Prověřte věk']].forEach(([k,v],i)=>{
  line(k,45+175*i,104,10,false,155);line(v,45+175*i,128,16,true,155,'left',i===2&&o.after<0?'#944309':ink);
  line(i===2?'měsíční zůstatek rozpočtu':'měsíčně',45+175*i,146,9,false,155,'left',muted);
 });
 group(32,189,'Důchod a renta',[
  ['Věk nyní / v důchodu',a.V5+' / '+a.V6],['Do důchodu / čerpání',o.horizon+' / '+a.V11+' let'],
  ['Výnos spoření / čerpání',percent(a.V12)+' / '+percent(a.V13)],['Státní důchod měsíčně',amount(a.V10)],
  ['Renta potřebná měsíčně',amount(o.shortRent)],['Renta z úspor měsíčně',amount(o.rent)],['Potřebný kapitál',amount(o.needed)],
  ['Očekávaný kapitál',amount(o.capital)],['Chybějící kapitál',amount(o.missing)],['Vklad navíc měsíčně',extra(o)]]);
 group(308,189,'Domácnost a rezerva',[
  ['Čistý příjem měsíčně',amount(a.V7)],['Výdaje měsíčně',amount(a.V8)],['Vlastní vklady měsíčně',amount(o.own)],
  ['Volný rozpočet měsíčně',amount(o.free)],['Cíl rezervy v měsících',String(a.V15)],['Cílová rezerva',amount(o.reserve)],
  ['Likvidní rezerva',amount(a.V14)],['Chybějící rezerva',amount(o.reserveGap)],['Nesplacené dluhy',amount(a.V16)],['Pojistné měsíčně',amount(a.P13)]]);
 group(32,429,'Spoření a investice',[
  ['Naspořeno dnes',amount(o.initial)],['Vklady celkem měsíčně',amount(o.deposit)],['Zaměstnavatel měsíčně',amount(o.employer)],
  ['Stát měsíčně',amount(a.S8)],['Roční daňový odpočet',amount(a.S13)],['Roční daňová úspora',amount(o.tax)]]);
 group(308,429,'Chybějící pojistné krytí',[
  ...o.disability.map((v,i)=>['Invalidita '+['I.','II.','III.'][i]+' stupně',amount(v.missing)]),
  ['Pro případ smrti',amount(o.death)],['Ochrana pozůstalých',ageText(a.P17)],['Schodek pozůstalých / měs.',amount(o.survivorGap)]]);
 line('Scénáře reálného výnosu při spoření',32,588,13,true,510,'left',teal);
 ['Scénář','Kapitál v penzi','Chybějící kapitál','Navíc za měsíc'].forEach((v,i)=>line(v,[36,310,436,559][i],610,9.5,true,124,i?'right':'left',muted));
 o.scenarios.forEach((v,i)=>{
  const y=631+21*i;
  if(i!==1)box(32,y-14,531,20,'#f1f7f5');
  line(['Konzervativní','Střední','Optimistický'][i]+' · '+percent(v.rate),36,y,10,true,140);
  [amount(v.capital),amount(v.missing),extra(v)].forEach((s,j)=>line(s,[310,436,559][j],y,10,true,119,'right'));
 });
 line('ČSSZ a OSVČ',32,708,12,true,510,'left',teal);
 line('Roky pojištění '+a.V17+'     Chybějící doby v letech '+a.V18+'     Odvody OSVČ měsíčně '+amount(a.V19),32,727,10,false,520);
 line(o.horizon?'Výsledky jsou orientační, v dnešních cenách. Výnosy nejsou zaručené.':'Prověřte věk odchodu do penze. Při nulovém horizontu nelze dopočítat měsíční vklad.',32,757,10,true,525);
 ['Vklady a výběry na konci měsíce. Rezerva a daňová úspora nejsou součástí kapitálu.',
 'Krytí jednotlivých rizik se nesčítá. Pojistné zahrňte do výdajů. Hodnoty vycházejí ze zadaných údajů.',
 'Státní důchod a nároky ověřte u ČSSZ. Výstup není úředním výpočtem ani investičním doporučením.'].forEach((s,i)=>line(s,32,775+i*14,9.4,false,525,'left',muted));
 return encodePage(page);
}
