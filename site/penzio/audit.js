'use strict';
const auditView=(()=>{
 const tabs=['Přehled','Domácnost','Spoření','Pojištění','Scénáře'];
 const fields=AuditModel.fields;
 let a={...AuditModel.defaults},tab=0,source='Ukázkové hodnoty z Excelu';
 const invalid=new Set();
 const value=x=>x.toLocaleString('cs-CZ',{maximumFractionDigits:4});
 const num=x=>money(Math.abs(x)<.5?0:x);
 const row=(k,v,cls='')=>'<div class="'+cls+'"><dt>'+k+'</dt><dd>'+v+'</dd></div>';
 const title=(i,t)=>'<h2>'+icon(i)+t+'</h2>';
 const action=(n,s)=>'<button class="plainText" data-audit="'+n+'">'+s+'</button>';
 const bar=(n,max)=>'<div class="coverage"><i style="width:'+Math.min(100,max>0?n/max*100:100)+'%"></i></div>';
 const block=(i,t,inside,link='')=>'<article class="card auditBlock"><div class="row">'+title(i,t)+link+'</div>'+inside+'</article>';
 const section=(t,keys,help='')=>'<fieldset><legend>'+t+'</legend>'+(help?'<p>'+help+'</p>':'')+'<div class="auditFields">'+keys.split(' ').map(key=>{
  const f=fields.find(x=>x.key===key);
  return '<label class="aField">'+f.label+'<span class="value"><input data-key="'+key+'" autocomplete="off" aria-label="'+f.label+'" inputmode="'+(f.min<0?'text':f.digits?'decimal':'numeric')+'" maxlength="20" value="'+value(a[key])+'"><span>'+f.unit+'</span></span></label>'
 }).join('')+'</div></fieldset>';
 const forms=[
  ()=>'',()=>section('Plán důchodu','V4 V5 V6 V9 V10 V11','Příjem i měsíční důchod zadejte v dnešních cenách. Odhad najdete v <a href="https://eportal.cssz.gov.cz/sluzba-informativni-duchodova-aplikace" target="_blank" rel="noopener noreferrer">aplikaci IDA od ČSSZ</a>.')+
   section('Rozpočet a rezerva','V7 V8 V14 V15 V16','Do výdajů zahrňte splátky a pojistné. Vlastní investice zadejte pouze ve spoření. Rezerva se do penze nezapočítá.')+
   section('Reálné roční výnosy','V12 V13','Po inflaci a poplatcích. Zadané hodnoty jsou předpoklady.')+
   section('Evidence ČSSZ a OSVČ','V17 V18 V19','Odhad důchodu se podle těchto údajů automaticky nemění.'),
  ()=>section('Zůstatky na důchod','S4 S5 S6','DPS je doplňkové penzijní spoření, DIP je dlouhodobý investiční produkt. Každou částku uveďte pouze jednou.')+
   section('Měsíční příspěvky','S7 S8 S9 S10 S11 S12','Uveďte skutečné příspěvky. Od příjmů domácnosti odečítáme jen vaše vlastní vklady.')+
   section('Roční daňová úspora','S13 S14','Vyplňte uznatelnou částku podle potvrzení a vlastní efektivní sazbu. Úspora se automaticky neinvestuje.'),
  ()=>['I.','II.','III.'].map((s,i)=>section('Invalidita '+s+' stupně','P'+(4+i)+' P'+(7+i)+' P'+(10+i),i?'':'Zadejte odhad měsíčního důchodu, zbývající výdělek a jednorázové krytí ze smlouvy.')).join('')+
   section('Pojištění a pozůstalí','P13 P14 P15 P16 P17 P18','Pojistné je už součástí výdajů. Příjem domácnosti uveďte bez pozůstalostních důchodů a výdaje bez splátek dluhů, které krytí jednorázově vyrovná.'),
  ()=>section('Výnosy při spoření','R4 R5 R6','Upravte reálné roční výnosy. Výše vkladu i výnos během čerpání zůstanou ve všech třech variantách stejné.')
 ];
 function issues(){
  const alert=$('auditIssue');
  alert.hidden=!invalid.size;
  if(invalid.size){
   const f=fields.find(x=>invalid.has(x.key));
   alert.textContent=f.label+' – zadejte číslo od '+value(f.min)+' do '+value(f.max)+' '+f.unit+(f.digits?' (nejvýše '+f.digits+' desetinná místa).':' bez desetinných míst.')+' Výsledky zatím ukazují poslední platné hodnoty.';
  }
  return !invalid.size
 }
 function ready(){
  if(issues())return true;
  $('auditForm').querySelector('[aria-invalid=true]')?.focus();return false;
 }
 function loadTab(n){
  tab=n;
  $('auditNav').innerHTML=tabs.map((s,i)=>'<button data-audit="'+i+'" aria-pressed="'+(i===n)+'">'+s+'</button>').join('');
  $('auditSummary').hidden=!!n;$('auditWork').hidden=!n;
  $('auditForm').innerHTML=forms[n]()+(n?'<div id="scenarioTable"></div><div class="row">'+action(0,'Zobrazit přehled')+(n<4?'<button class="solid" data-audit="'+(n+1)+'">Dále · '+tabs[n+1]+'</button>':'')+'</div>':'');
  $('auditForm').querySelectorAll('input').forEach(el=>{
   const f=fields.find(x=>x.key===el.dataset.key);
   el.onfocus=()=>el.select();
   el.oninput=()=>{
    const raw=el.value.replace(/\s/g,'').replace(',','.'),v=Number(raw);
    if(!/^-?(?:\d+\.?\d*|\.\d+)$/.test(raw)||!AuditModel.valid(f,v)){
     invalid.add(f.key);el.setAttribute('aria-invalid','true')
    }else{
     invalid.delete(f.key);el.removeAttribute('aria-invalid');a[f.key]=v;source='Upravené údaje'
    }
    issues();refresh()
   };
   el.onblur=()=>{if(!invalid.has(f.key))el.value=value(a[f.key])};
   el.onkeydown=e=>{if(e.key==='Escape'){el.value=value(a[f.key]);el.oninput()}if(e.key==='Enter'||e.key==='Escape')el.blur()};
  });
  refresh();
 }
 function scenarios(o){
  return '<div class="auditRows">'+o.scenarios.map((v,i)=>'<section><h3>'+['Konzervativní','Střední','Optimistický'][i]+' · '+percent(v.rate)+'</h3>'+bar(v.capital,o.needed)+'<dl>'+row('Kapitál v důchodu',num(v.capital))+row('Chybí do cíle',num(v.missing))+row('Navíc měsíčně',o.horizon?num(v.extra):'—','em')+row('Zbude měsíčně',o.horizon?num(o.free-v.extra):'—',o.free<v.extra?'loss':'')+'</dl><button class="plainText" data-rate="'+i+'">Použít výnos v auditu</button></section>').join('')+'</div>';
 }
 function refresh(){
  const o=AuditModel.compute(a);
  $('auditContext').textContent=source+' · '+a.V4+' · Částky v dnešních cenách';
  const warning=o.horizon?'':'<p class="callout warn">Prověřte věk. Do penze už nezbývá čas na další vklady. Rozhoduje dnešní kapitál.</p>';
  const cash='<dl>'+row('Volný rozpočet měsíčně',num(o.free),o.free<0?'loss':'')+row('Potřebný vklad navíc',o.horizon?num(o.extra):'—')+row('Po navýšení měsíčně',o.horizon?num(o.after):'—',o.after<0?'loss':'em')+'</dl>';
  const buffer='<dl>'+row('Cílová rezerva',num(o.reserve))+row('Likvidní rezerva',num(a.V14))+row('Chybějící rezerva',num(o.reserveGap),'em')+'</dl>';
  const savings='<dl>'+row('Naspořeno dnes',num(o.initial))+row('Vlastní vklady měsíčně',num(o.own))+row('Stát a zaměstnavatel',num(a.S8+o.employer))+row('Celkem měsíčně',num(o.deposit),'em')+row('Daňová úspora ročně',num(o.tax))+'</dl>';
  const ins='<dl>'+o.disability.map((v,i)=>row('Invalidita '+['I.','II.','III.'][i]+' stupně',num(v.missing))).join('')+row('Pro případ smrti',num(o.death))+'</dl><p>Částky pro jednotlivá rizika jsou samostatné. Nesčítají se.</p>';
  const plan=bar(o.capital,o.needed)+'<dl>'+row('Do důchodu',ageText(o.horizon))+row('Cíl nad státní důchod',num(o.shortRent)+' / měs.')+row('Potřebný kapitál',num(o.needed))+row('Očekávaný kapitál',num(o.capital))+row('Chybějící kapitál',num(o.missing),'em')+'</dl>';
  const note=a.V18>0?'<p class="callout warn">Chybějící doby pojištění ověřte u ČSSZ.</p>':'';
  if(!tab){
   const gap=Math.round(a.V9-o.income);
   $('auditSummary').innerHTML=warning+
   '<div class="auditPair"><article class="card summary"><div class="landscape"><div class="land"></div><div class="estimate"><h2>Odhad měsíčního příjmu</h2><strong id="auditIncome">'+num(o.income)+'</strong><div class="gap '+(gap<=0?'good':'')+'">'+(gap>0?'Do cíle chybí '+num(gap):'Cíl splněn')+'</div></div></div><div class="auditBreakdown"><span>Státní důchod<b>'+num(a.V10)+'</b></span><span>Renta z úspor<b>'+num(o.rent)+'</b></span><span>Cílový příjem<b>'+num(a.V9)+'</b></span></div></article>'+
   block('Wallet','Měsíční rozpočet',cash+'<p class="callout '+(o.after<0?'warn':'')+'">'+(!o.horizon?'Další spoření nelze dopočítat.':o.after<0?'Po navýšení by chybělo '+num(-o.after)+' měsíčně. Upravte cíl, dobu spoření nebo rozpočet.':'Po navýšení vkladů zbývá '+num(o.after)+' měsíčně.')+'</p>',action(1,'Upravit'))+'</div>'+
   '<div class="auditTiles">'+block('Target','Kapitál na penzi',plan,action(1,'Upravit'))+block('PiggyBank','Spoření',savings,action(2,'Upravit'))+block('Landmark','Rezerva',buffer+bar(a.V14,o.reserve),action(1,'Upravit'))+
   block('ShieldCheck','Chybějící krytí',ins,action(3,'Upravit'))+block('ChartSpline','Výnosy a kapitál','<dl>'+o.scenarios.map(v=>row(percent(v.rate)+' ročně',num(v.capital))).join('')+'</dl><p>Modelové výnosy po inflaci a poplatcích.</p>',action(4,'Porovnat'))+
   block('BookOpen','Evidence ČSSZ','<dl>'+row('Doba pojištění',value(a.V17)+' let')+row('Chybějící doby',value(a.V18)+' let')+row('Odvody OSVČ',num(a.V19)+' / měs.')+'</dl>'+note+'<p>Penzio vychází ze zadaného důchodu. <a href="https://eportal.cssz.gov.cz/sluzba-informativni-duchodova-aplikace" target="_blank" rel="noopener noreferrer">Ověřit u ČSSZ</a></p>',action(1,'Upravit'))+'</div>'+
   '<div class="auditTransfer"><p>Prohlédněte si vývoj úspor v grafu. Přenosem nahradíte vstupy rychlé kalkulačky.</p><button class="outline" id="toQuick">Přenést do kalkulačky</button></div>';
   $('toQuick').onclick=()=>{
    const q={age:a.V5,retire:a.V6,years:a.V11,pension:a.V10,target:a.V9,initial:o.initial,deposit:o.deposit,growth:a.V12,draw:a.V13};
    const bad=Object.keys(q).find(k=>q[k]<schema[k][1]||q[k]>(maximum[k]??schema[k][2])||Math.abs(q[k]*(schema[k][3]<1?10:1)-Math.round(q[k]*(schema[k][3]<1?10:1)))>1e-6);
    if(bad||!o.horizon)return popup('Přenos není možný','Rychlá kalkulačka má užší rozsah nebo přesnost pro údaj „'+schema[bad||'retire'][0]+'“. Audit zůstává beze změny.');
    d=q;$('savings').click();location.hash='kalkulacka'
   };
  }else{
   $('auditLive').innerHTML=title('Calculator','Výsledek auditu')+warning+(tab===1?cash+buffer+note:tab===2?savings+cash:tab===3?'<h3>Chybějící krytí</h3>'+ins+'<h3>Výpadek za měsíc</h3><dl>'+o.disability.map((v,i)=>row('Invalidita '+['I.','II.','III.'][i],num(v.monthly))).join('')+row('Pozůstalí',num(o.survivorGap))+'</dl>':plan+cash)+
    '<p class="callout">Odhad příjmu v důchodu <b>'+num(o.income)+' měsíčně</b></p>';
   if(tab===4)$('scenarioTable').innerHTML=scenarios(o);
  }
 }
 $('audit').addEventListener('click',e=>{
  const b=e.target.closest('button');if(!b)return;
  if('audit' in b.dataset){if(!ready())return;loadTab(+b.dataset.audit);$('auditNav').scrollIntoView({block:'nearest'})}
  if('rate' in b.dataset&&ready()){a.V12=a['R'+(4+Number(b.dataset.rate))];source='Upravené údaje';loadTab(0);toast('Výnos při spoření změněn na '+percent(a.V12))}
 });
 function replace(data,label){
  popup('Nahradit vstupy auditu?',label+' · '+data.V4+'<br>Naspořeno '+num(AuditModel.compute(data).initial)+'. Dosavadní hodnoty auditu se přepíšou.<br><button class="solid" id="acceptAudit">Nahradit údaje</button>');
  $('acceptAudit').onclick=()=>{a={...data};source=label;invalid.clear();issues();loadTab(0);$('dialog').close()};
 }
 function download(blob,suffix){
  const link=document.createElement('a'),url=URL.createObjectURL(blob);
  link.href=url;link.download='Penzio-audit-'+a.V4+'.'+suffix;document.body.append(link);link.click();link.remove();
  setTimeout(()=>URL.revokeObjectURL(url),60000)
 }
 $('readAudit').onclick=()=>$('uploadAudit').click();
 $('uploadAudit').onchange=async e=>{
  const file=e.target.files[0];if(!file)return;
  e.target.value='';$('readAudit').disabled=true;
  try{replace(await readAuditFile(file),/\.json$/i.test(file.name)?'Uložený audit':'Načteno z Excelu')}
  catch(err){popup('Soubor nelze načíst','');$('dialogText').textContent=err.message.startsWith('V buňce')||err.message.startsWith('Zkontrolujte')?err.message:'Použijte původní šablonu Penzijni_audit.xlsx s číselnými vstupy nebo JSON z Penzia do 5 MB. Původní data zůstala zachována.'}
  finally{$('readAudit').disabled=false}
 };
 $('saveAudit').onclick=()=>{if(ready())download(new Blob([JSON.stringify({format:'penzio-audit-1',inputs:a},null,2)],{type:'application/json'}),'json')};
 $('auditReset').onclick=()=>replace(AuditModel.defaults,'Ukázkové hodnoty z Excelu');
 return {open:()=>{if(!invalid.size)loadTab(tab)},pdf:()=>{if(ready())download(auditReport(a,AuditModel.compute(a),source),'pdf')}};
})();
