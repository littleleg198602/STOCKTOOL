'use strict';
function draw(){
 const box=$('chart'),w=box.clientWidth,h=box.clientHeight;
 if(!w)return;
 const small=w<470,L=small?45:62,R=w-13,B=h-30,T=39,peak=L+(R-L)*r.n/(r.n+r.m);
 const paths=['#008c76','#d78b2b'],sage='#607477';
 function line(x1,y1,x2,y2,stroke,dash=''){return '<line x1="'+x1+'" y1="'+y1+'" x2="'+x2+'" y2="'+y2+'" stroke="'+stroke+'" stroke-dasharray="'+dash+'"/>'}
 function label(x,y,s,anchor='middle',fill=sage,bold=400,size=small?12:13){return '<text x="'+x+'" y="'+y+'" font-size="'+size+'" text-anchor="'+anchor+'" fill="'+fill+'" font-weight="'+bold+'">'+s+'</text>'}
 function rect(x,y,width,height,fill,rx=0){return '<rect x="'+x+'" y="'+y+'" width="'+width+'" height="'+height+'" fill="'+fill+'" rx="'+rx+'"/>'}
 const legend=(a,b)=>$('legend').innerHTML=[a,b].map((s,i)=>'<span style="--dot:'+paths[i]+'">'+s+'</span>').join('');
 let svg='<svg aria-hidden="true" viewBox="0 0 '+w+' '+h+'">';
 if(mode==='payment'){
  const high=Math.max(1,r.total,d.target),x=10;
  [['Odhad příjmu',r.total],['Cílový příjem',d.target]].forEach(([title,v],i)=>{
   const y=30+i*90;
   svg+=label(x,y,title,'start','#294442',700,14)+label(w-x,y,money(v),'end','#12322c',700,15);
   svg+=rect(x,y+13,w-20,28,'#edf3f2',6);
   const ratio=(w-20)/high;
   if(i===1)svg+=rect(x,y+13,v*ratio,28,'#576d76',6);
   else svg+=rect(x,y+13,d.pension*ratio,28,paths[0],4)+rect(x+d.pension*ratio,y+13,r.rent*ratio,28,paths[1],4)
  });
  box.setAttribute('aria-label','Měsíční příjem '+money(r.total)+', cíl '+money(d.target));
  box.innerHTML=svg+'</svg>';box.onpointermove=null;box.onpointerleave=null;legend('Státní důchod','Renta z úspor');return
 }
 const max=Math.max(1,d.initial,r.capital),base=Math.pow(10,Math.floor(Math.log10(max/4)));
 const step=[1,1.25,1.5,2,2.5,3,4,5,6,7.5,8,9,10].find(f=>4*f*base>=max)*base;
 const y=v=>B-v/(4*step)*(B-T),x=t=>L+(R-L)*t/(r.n+r.m);
 const compact=v=>v===0?'0':(v>=1e9?[v/1e9,' mld.']:v>=1e6?[v/1e6,' mil.']:v>=1000?[v/1000,' tis.']:[v,'']).map((a,i)=>i?a:a.toLocaleString('cs-CZ',{maximumFractionDigits:2})).join('');
 for(let i=0;i<=4;i++){
  const yy=y(i*step);
  svg+=line(L,yy,R,yy,'#dfe8e6',i?'4 4':'')+label(L-9,yy+4,compact(step*i),'end');
 }
 const tick=(small?6:9),delta=[1,2,5,10,15,20,25].find(q=>q>=(d.years+d.retire-d.age)/tick);
 const ages=[d.age];
 for(let a=Math.ceil((d.age+1)/delta)*delta;a<d.retire+d.years;a+=delta){
  if(x((a-d.age)*12)-x((ages.at(-1)-d.age)*12)>31&&R-x((a-d.age)*12)>39)ages.push(a)
 }
 ages.push(d.retire+d.years);
 for(const a of ages)svg+=label(x((a-d.age)*12),B+22,a+(a===ages.at(-1)?' let':''),a===ages.at(-1)?'end':'middle');
 for(const [j,color] of paths.entries()){
  const start=j?r.n:0,end=j?r.n+r.m:r.n;
  let p='M'+x(start)+' '+y(r.balance(start));
  for(let i=start+3;i<=end;i+=3)p+=' L'+x(i).toFixed(2)+' '+y(r.balance(i)).toFixed(2);
  svg+='<defs><linearGradient id="grad'+j+'" x2="0" y2="1"><stop stop-color="'+color+'" stop-opacity=".24"/><stop offset="100%" stop-color="'+color+'" stop-opacity=".025"/></linearGradient></defs><path d="'+p+' V'+B+' H'+x(start)+'Z" fill="url(#grad'+j+')"/><path d="'+p+'" stroke="'+color+'" fill="none" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>'
 }
 const py=y(r.capital),txt=d.retire+' let · '+money(r.capital),ww=txt.length*7+23,xx=Math.min(w-ww,Math.max(0,peak-ww/2));
 svg+=line(peak,py,peak,B,'#719791','4 4')+'<circle cx="'+peak+'" cy="'+py+'" r="6" fill="#007866" stroke="white" stroke-width="2.5"/>'+rect(xx,py-39,ww,27,'#0e4840',7)+label(xx+ww/2,py-21,txt,'middle','white',700,13);
 svg+='<g id="hover" visibility="hidden"><line y1="30" y2="'+B+'" stroke="#73928c" stroke-dasharray="3 3"/><circle fill="#184e48" r="5" stroke="white" stroke-width="2"/></g></svg>';
 box.setAttribute('aria-label','Vývoj úspor, počáteční stav '+money(d.initial)+', při odchodu do důchodu v '+d.retire+' letech '+money(r.capital)+', po '+d.years+' letech čerpání nula.');
 box.innerHTML=svg+'<div id="tip" hidden></div>';
 box.onpointermove=e=>{
  const px=e.clientX-box.getBoundingClientRect().left;
  const a=Math.round(Math.min(1,Math.max(0,(px-L)/(R-L)))*(r.n+r.m)/12),v=r.balance(a*12);
  $('hover').setAttribute('transform','translate('+x(a*12)+' 0)');$('hover').setAttribute('visibility','visible');$('hover').lastElementChild.setAttribute('cy',y(v));
  $('tip').textContent=(d.age+a)+' let · '+money(v);$('tip').hidden=false;
  $('tip').style.left=Math.min(w-$('tip').offsetWidth,Math.max(0,x(a*12)-$('tip').offsetWidth/2))+'px'
 };
 box.onpointerleave=()=>{$('hover').setAttribute('visibility','hidden');$('tip').hidden=true};
 legend('Spoření','Čerpání renty')
}
for(const k of ['savings','payment'])$(k).onclick=()=>{mode=k;for(const m of ['savings','payment'])$(m).setAttribute('aria-pressed',mode===m);$('chartTitle').textContent=mode==='savings'?'Vývoj úspor':'Měsíční příjem';draw()};
createFields();route();new ResizeObserver(draw).observe($('chart'));

