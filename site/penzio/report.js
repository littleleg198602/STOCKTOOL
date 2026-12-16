'use strict';
// A single local JPEG page embedded in a PDF keeps the Czech font and the illustration offline.
function encodePage(canvas){
 const bytes=Uint8Array.from(atob(canvas.toDataURL('image/jpeg',.95).split(',')[1]),c=>c.charCodeAt(0));
 const chunks=[],offsets=[0],encoder=new TextEncoder();let count=0;
 const push=s=>{const b=typeof s==='string'?encoder.encode(s):s;chunks.push(b);count+=b.length};
 function obj(n,s){offsets[n]=count;push(n+' 0 obj\n'+s+'\nendobj\n')}
 push('%PDF-1.4\n');
 obj(1,'<< /Type /Catalog /Pages 2 0 R >>');
 obj(2,'<< /Type /Pages /Count 1 /Kids [3 0 R] >>');
 obj(3,'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /J 4 0 R >> >> /Contents 5 0 R >>');
 offsets[4]=count;
 push('4 0 obj\n<< /Type /XObject /Subtype /Image /Width '+canvas.width+' /Height '+canvas.height+' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '+bytes.length+' >>\nstream\n');
 push(bytes);push('\nendstream\nendobj\n');
 const body='q 595 0 0 842 0 0 cm /J Do Q\n';
 obj(5,'<< /Length '+body.length+' >>\nstream\n'+body+'endstream');
 const start=count;
 push('xref\n0 6\n0000000000 65535 f \n'+offsets.slice(1).map(n=>String(n).padStart(10,'0')+' 00000 n \n').join('')+'trailer\n<< /Root 1 0 R /Size 6 >>\nstartxref\n'+start+'\n%%EOF');
 return new Blob(chunks,{type:'application/pdf'});
}
function makeReport(canvas){
 canvas.width=1785;canvas.height=2526;
 const c=canvas.getContext('2d');c.scale(3,3);
 const dark='#133d37',green='#007968',mid='#4c6566';
 function bg(x,y,w,h,fill){c.fillStyle=fill;c.fillRect(x,y,w,h)}
 function write(s,x,y,size=11,bold=false,color=dark,align='left',max=515){
  c.fillStyle=color;c.font=(bold?'700 ':'400 ')+size+'px DM, sans-serif';c.textAlign=align;c.fillText(s,x,y,max)
 }
 bg(0,0,595,842,'white');write('Penzio',40,50,24,true,green);
 write((sample()?'Ukázkový plán':'Můj penzijní plán')+'   /   '+new Date().toLocaleDateString('cs-CZ'),555,48,11,false,mid,'right');
 bg(40,70,515,98,'#dcf6ec');write('Odhad měsíčního příjmu v dnešních cenách',55,94,12);
 write(money(r.total),55,134,30,true,dark,'left',244);write('Při čerpání od '+d.retire+' do '+(d.retire+d.years)+' let',55,154,10,false,mid);
 write('Cílový příjem',537,96,11,false,mid,'right');write(money(d.target),537,122,18,true,dark,'right');
 write('Rozdíl vůči cíli   '+money(Math.round(r.total)-d.target),537,146,11,true,green,'right');
 write('Vývoj úspor',40,201,15,true);
 write('Při odchodu do důchodu   '+money(r.capital),555,201,11,true,green,'right',345);
 const X=t=>42+511*t/(r.n+r.m),Y=t=>339-105*r.balance(t)/Math.max(1,r.capital,d.initial);
 [0,1,2,3].forEach(i=>bg(41,234+i*35,513,.5,'#c9ddda'));
 for(const [a,b,color] of [[0,r.n,green],[r.n,r.n+r.m,'#d68b2a']]){
  c.beginPath();c.moveTo(X(a),Y(a));for(let t=a+1;t<=b;t++)c.lineTo(X(t),Y(t));c.strokeStyle=color;c.lineWidth=2;c.stroke();c.lineTo(X(b),339);c.lineTo(X(a),339);c.fillStyle=color+'20';c.fill()
 }
 write(d.age+' let',40,356,10,false,mid);write(d.retire+' let',Math.max(115,Math.min(485,X(r.n))),356,10,true,green,'center');write((d.retire+d.years)+' let',555,356,10,false,mid,'right');
 write('Srovnání variant',40,393,15,true);
 const arr=[{name:'Aktuální plán',data:d},...variants()].map(v=>({...v,res:calculate(v.data)}));
 arr.forEach((v,i)=>write(v.name,299+i*127,421,11,true,green,'right',120));
 const rows=[
 ['Věk nyní / při odchodu',t=>t.age+' / '+t.retire],['Naspořeno dnes',t=>money(t.initial)],['Měsíční spoření',t=>money(t.deposit)],
 ['Čerpání renty',t=>ageText(t.years)],['Čistý reálný výnos¹',t=>percent(t.growth)+' / '+percent(t.draw)],
 ['Kapitál při odchodu',(t,o)=>money(o.capital)],['Státní důchod měsíčně',t=>money(t.pension)],['Renta z úspor měsíčně',(t,o)=>money(o.rent)],
 ['Celkový příjem měsíčně',(t,o)=>money(o.total)],['Cílový příjem měsíčně',t=>money(t.target)],['Potřebný měsíční vklad',(t,o)=>money(o.deposit)]
 ];
 rows.forEach(([name,fn],i)=>{
  let y=445+i*22;if(i%2===0)bg(39,y-15,517,21,i===8?'#dff6ec':'#f3f7f6');
  write(name,44,y,10.5,i===8);arr.forEach((v,j)=>write(fn(v.data,v.res),299+j*127,y,10.5,i===8,dark,'right',119))
 });
 write('¹ Roční výnos při spoření / při čerpání, po inflaci, nákladech a daních.',40,694,10,false,mid);
 write('Předpoklady a omezení',40,727,13,true);
 ['Důchod vychází ze zadaného odhadu. Pro kontrolu použijte aplikaci IDA na ePortálu ČSSZ.',
 'Vklady a výběry probíhají na konci měsíce. Model počítá s konstantními reálnými výnosy,',
 'stálou kupní silou příjmů a úplným vyčerpáním kapitálu po uplynutí zvolené doby.',
 'Jde o orientační výpočet. Skutečné výnosy i výše důchodu se mohou lišit.'].forEach((s,i)=>write(s,40,748+i*15,10.5,false,mid));
 return encodePage(canvas)
}
$('pdf').onclick=async()=>{
 try{
  await document.fonts.ready;
  if(!$('audit').hidden){auditView.pdf();return}
  const url=URL.createObjectURL(makeReport(document.createElement('canvas'))),link=document.createElement('a');
  link.href=url;link.download='Penzio-plan.pdf';document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),60000)
 }catch(e){popup('Stažení PDF se nezdařilo','Zkuste tisk z prohlížeče.<br><button class="solid" id="print">Vytisknout</button>');$('print').onclick=()=>{$('dialog').close();window.print()}}
};
