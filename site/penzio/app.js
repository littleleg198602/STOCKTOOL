'use strict';
const $=id=>document.getElementById(id);
const fmt=x=>Math.round(x).toLocaleString('cs-CZ');
const money=x=>fmt(x)+' Kč';
const ageText=a=>a+' '+(a>=2&&a<=4?'roky':a===1?'rok':'let');
const percent=x=>x.toLocaleString('cs-CZ')+' %';
const icon=n=>'<svg aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round"><use href="icons.svg#i'+n+'"/></svg>';
document.querySelectorAll('[data-i]').forEach(i=>i.outerHTML=icon(i.dataset.i));
let d={...defaults}, r=calculate(d), saved=[], serial=0,mode='savings',timeout;
const schema={
 age:['Váš věk',18,79,1,'let'],
 retire:['Odchod do důchodu',19,80,1,'let'],
 pension:['Státní důchod',0,50000,500,'Kč','Odhad měsíčního důchodu v dnešních cenách najdete zdarma v <a href="https://eportal.cssz.gov.cz/sluzba-informativni-duchodova-aplikace" target="_blank" rel="noopener noreferrer">aplikaci IDA od ČSSZ</a>. Zadejte částku pro zvolený věk odchodu do důchodu. Penzio ji samo nemění.'],
 target:['Cílový měsíční příjem',0,100000,500,'Kč','Kolik peněz budete chtít mít každý měsíc k dispozici včetně státního důchodu? Počítejte v dnešních cenách.'],
 initial:['Naspořeno dnes',0,2000000,10000,'Kč','Součet úspor a investic, které plánujete využít v důchodu. Nezapočítávejte pohotovostní rezervu.'],
 deposit:['Měsíční spoření',0,20000,100,'Kč','Celková částka připisovaná každý měsíc včetně případných příspěvků zaměstnavatele a státu. Příspěvky se automaticky nepřičítají.'],
 years:['Doba čerpání renty',1,45,1,'let','Po této době se kapitál zcela vyčerpá. Delší doba znamená nižší měsíční rentu.'],
 growth:['Výnos při spoření',-3,10,0.1,'%','Očekávaný čistý roční výnos nad inflaci po poplatcích a daních. Skutečné výnosy mohou kolísat.'],
 draw:['Výnos při čerpání',-3,10,0.1,'%','Čistý roční výnos nad inflaci po poplatcích a daních ze zbývajícího kapitálu během čerpání.']
};
const maximum={pension:500000,target:1000000,initial:999999999,deposit:99999999};
const format=x=>x.toLocaleString('cs-CZ',{maximumFractionDigits:1});
function popup(title,body){$('dialogHeading').textContent=title;$('dialogText').innerHTML=body;$('dialog').showModal()}
$('close').onclick=()=>$('dialog').close();
$('dialog').onclick=e=>{if(e.target===$('dialog')&&e.target.getBoundingClientRect().top>e.clientY)$('dialog').close()};
function toast(text){clearTimeout(timeout);$('notice').hidden=false;$('notice').textContent=text;timeout=setTimeout(()=>$('notice').hidden=true,3400)}
function createFields(){
 for(const [k,[name,min,max,step,unit,help]] of Object.entries(schema)){
  const isAge=k==='age'||k==='retire';
  const label='<label for="'+k+'">'+name+(help?' <button class="help" type="button" aria-label="Nápověda pro '+name+'" id="'+k+'Help">'+icon('Info')+'</button>':'')+'</label>';
  const inp='<div class="value"><input id="'+k+'" autocomplete="off" inputmode="'+(step<1?'decimal':'numeric')+'" maxlength="14" aria-label="'+name+' ('+unit+')"><span class="unit">'+unit+'</span></div>';
  if(isAge)$('ages').insertAdjacentHTML('beforeend','<div>'+label+inp+'</div>');
  else{
   $(k in maximum?'fields':'extra').insertAdjacentHTML('beforeend','<div class="field"><div class="fieldLine">'+label+inp+'</div><input id="'+k+'Range" type="range" min="'+min+'" max="'+max+'" step="'+step+'" aria-label="'+name+' – posuvník"><div class="minmax"><span>'+format(min)+' '+unit+'</span><span id="'+k+'Max"></span></div></div>');
   $(k+'Help').onclick=e=>{e.preventDefault();popup(name,help)};
   $(k+'Range').onkeydown=e=>{if(step>1&&['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(e.key)){e.preventDefault();d[k]=Math.max(min,Math.min(+e.target.max,d[k]+(e.key==='ArrowRight'||e.key==='ArrowUp'?step:-step)));render()}};
   $(k+'Range').oninput=e=>{const val=Number(e.target.value);d[k]=step<1?val:Math.min(Number(e.target.max),Math.round(val/step)*step);render()};
  }
  const input=$(k);
  input.parentElement.onclick=e=>{if(e.target!==input)input.focus()};
  input.onfocus=()=>input.select();
  input.onkeydown=e=>{if(e.key==='Enter'||e.key==='Escape'){if(e.key==='Escape')input.value=format(d[k]);input.blur()}};
  function change(commit){
   const raw=input.value.replace(/\s/g,'').replace(',','.');
   const x=Number(raw);
   const low=k==='retire'?d.age+1:min,high=k==='age'?d.retire-1:maximum[k]||max;
   const scaled=step<1?x*10:x;
   const valid=/^-?\d+(\.\d+)?$/.test(raw)&&x>=low&&x<=high&&Math.abs(Math.round(scaled)-scaled)<1e-6;
   if(valid){d[k]=x;input.removeAttribute('aria-invalid');$('error').hidden=true;render(commit?null:k)}
   else{
    const msg=name+' – zadejte '+(step===1||k in maximum?'celé číslo':'číslo s nejvýše jedním desetinným místem')+' od '+format(low)+' do '+format(high)+'.';
    if(!commit){input.setAttribute('aria-invalid','true');$('error').textContent=msg;$('error').hidden=false}
    else{toast(msg+' Zůstává poslední platná hodnota.');input.removeAttribute('aria-invalid');$('error').hidden=true;sync(k)}
   }
  }
  input.oninput=()=>change(false);input.onblur=()=>change(true);
 }
}
function sync(k,skip){
 const [,min,base,step,unit]=schema[k],v=d[k];
 if(skip!==k)$(k).value=format(v);
 $(k).style.setProperty('--w',Math.max(33,Math.max(k in maximum?7:2,format(v).length)*9+8)+'px');
 const s=$(k+'Range');
 if(!s)return;
 const max=v>base?Math.min(maximum[k],Math.ceil(v/base)*base):base;
 s.max=max;s.step=step<1?step:1;s.value=v;
 s.setAttribute('aria-valuetext',format(v)+' '+unit);
 s.style.setProperty('--pos',(v-min)/(max-min)*100+'%');
 $(k+'Max').textContent=format(max)+' '+unit;
 if(k==='years')$(k).nextElementSibling.textContent=ageText(v).split(' ')[1];
}
function sample(){return Object.keys(defaults).every(k=>defaults[k]===d[k])}
function render(skip){
 r=calculate(d);Object.keys(d).forEach(k=>sync(k,skip));
 $('subtitle').textContent=sample()?'Upravte ukázkové údaje a zjistěte, jaký příjem můžete mít v důchodu.':'Váš odhad v dnešních cenách při čerpání renty od '+d.retire+' do '+(d.retire+d.years)+' let.';
 $('income').innerHTML=fmt(r.total)+' <small>Kč</small>';
 $('income').style.fontSize=r.total>=1000000?'clamp(1.65rem,3.2vw,2.6rem)':'';
 const gap=d.target-Math.round(r.total);
 $('gap').className='gap'+(gap<=0?' good':'');
 $('gap').innerHTML=(gap>0?icon('CircleAlert')+' Do cíle chybí <b>'+money(gap)+'</b>':icon('Check')+(gap===0?'Cíl splněn':'Nad cílem o <b>'+money(-gap)+'</b>'));
 $('state').textContent=money(d.pension);$('annuity').textContent=money(r.rent);$('goal').textContent=money(d.target);
 $('adviceTitle').textContent=gap>0?'Jak dosáhnout cílového příjmu?':'Váš plán pokrývá cílový příjem';
 $('adviceText').textContent=gap>0?'Při zvoleném výnosu je potřeba spořit '+money(r.deposit)+' měsíčně. Oproti dnešku je to o '+money(r.deposit-d.deposit)+' více.':'Podle modelu potřebujete pro svůj cíl spořit '+money(r.deposit)+' měsíčně. Zkuste si také delší dobu čerpání nebo nižší výnos.';
 $('apply').textContent=gap>0?'Nastavit '+money(r.deposit):'Porovnat scénáře';
 $('apply').hidden=gap>0&&r.deposit>maximum.deposit;
 if(!$('kalkulacka').hidden)draw();
 if(!$('scenare').hidden)compare();
}
$('apply').onclick=()=>{if(d.target>Math.round(r.total)){d.deposit=r.deposit;render();$('income').scrollIntoView({block:'center',behavior:'smooth'})}else location.hash='scenare'};
$('reset').onclick=()=>{popup('Obnovit ukázkové údaje?','Aktuální hodnoty se přepíšou. Uložené varianty zůstanou v porovnání.<br><button class="solid" id="confirmReset">Obnovit údaje</button>');$('confirmReset').onclick=()=>{d={...defaults};render();$('dialog').close();toast('Ukázkové hodnoty obnoveny.')}};
function variants(){
 if(saved.length)return saved;
 return [1000,3000].map((delta,i)=>({name:'O '+fmt(delta)+' Kč více',data:{...d,deposit:d.deposit+delta}})).filter(o=>o.data.deposit<=maximum.deposit);
}
function compare(){
 const items=[{name:'Aktuální plán',data:d},...variants()];
 $('saveInfo').textContent=saved.length?'Varianty zůstanou uložené do obnovení stránky. Můžete uložit až dvě varianty.':'Pro ukázku počítáme i s navýšením vkladu o 1 000 a 3 000 Kč, pokud to rozsah dovolí. Uložením plánu ukázky nahradíte.';
 $('savePlan').hidden=saved.length>=2;
 $('alternatives').innerHTML=items.map(({name,data:t},idx)=>{
  const o=calculate(t);
  const rows=[['Věk nyní / v důchodu',t.age+' / '+t.retire],['Státní důchod',money(t.pension)],['Cílový příjem',money(t.target)],['Naspořeno dnes',money(t.initial)],['Vklad měsíčně',money(t.deposit)],['Výnos při spoření',percent(t.growth)],['Výnos při čerpání',percent(t.draw)],['Doba čerpání',ageText(t.years)],['Kapitál při odchodu',money(o.capital)],['Renta z úspor',money(o.rent)],['Rozdíl vůči cíli',money(Math.round(o.total)-t.target)]];
  return '<div class="option"><div class="row"><h3>'+name+'</h3>'+(idx&&saved.length?'<button class="plain" data-del="'+(idx-1)+'" aria-label="Smazat variantu '+idx+'">'+icon('Trash2')+'</button>':'')+'</div><strong>'+money(o.total)+'</strong><small>měsíční příjem v důchodu</small><dl>'+rows.map(([k,v])=>'<div><dt>'+k+'</dt><dd>'+v+'</dd></div>').join('')+'</dl>'+(idx?'<button class="outline" style="margin-top:16px" data-set="'+idx+'">Použít variantu</button>':'')+'</div>'
 }).join('');
 document.querySelectorAll('[data-del]').forEach(b=>b.onclick=()=>{saved.splice(+b.dataset.del,1);compare()});
 document.querySelectorAll('[data-set]').forEach(b=>b.onclick=()=>{d={...items[b.dataset.set].data};render();location.hash='kalkulacka'});
}
$('savePlan').onclick=()=>{if(saved.some(o=>Object.keys(d).every(k=>o.data[k]===d[k])))return toast('Tento plán už máte uložený. Upravte hodnoty v kalkulačce.');if(saved.length<2)saved.push({name:'Varianta '+(++serial),data:{...d}});compare();toast('Plán uložen pro toto porovnání.')};
function route(){
 const page=['audit','scenare','metodika'].includes(location.hash.slice(1))?location.hash.slice(1):'kalkulacka';
 for(const key of ['kalkulacka','audit','scenare','metodika'])$(key).hidden=key!==page;
 document.querySelectorAll('nav a').forEach(a=>{let on=a.hash==='#'+page;a.classList.toggle('active',on);if(on)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current')});
 $('nav').classList.remove('show');$('menu').setAttribute('aria-expanded','false');
 if(page==='audit')auditView.open();
 $('pdf').querySelector('span').textContent=page==='audit'?'PDF auditu':'Stáhnout PDF';
 render();window.scrollTo(0,0)
}
$('menu').onclick=()=>{$('menu').setAttribute('aria-expanded',$('nav').classList.toggle('show'))};
document.addEventListener('click',e=>{if(!e.target.closest('#menu')){$('nav').classList.remove('show');$('menu').setAttribute('aria-expanded','false')}});
window.onhashchange=route;

