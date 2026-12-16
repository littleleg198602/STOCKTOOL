'use strict';
const defaults={age:40,retire:65,pension:23500,target:40000,initial:350000,deposit:5000,years:20,growth:3,draw:1};
function factor(rate,months){
 const log=Math.log1p(rate/100)/12;
 return {growth:Math.exp(log*months),sum:rate===0?months:Math.expm1(log*months)/Math.expm1(log)};
}
function calculate(d){
 const n=(d.retire-d.age)*12,m=d.years*12, acc=factor(d.growth,n), dec=factor(d.draw,m);
 const capital=d.initial*acc.growth+d.deposit*acc.sum;
 const rent=capital*dec.growth/dec.sum;
 const needed=Math.max(0,d.target-d.pension)*dec.sum/dec.growth;
 const deposit=Math.max(0,Math.ceil((needed-d.initial*acc.growth)/acc.sum-1e-8));
 function balance(t){
  if(t>=n+m)return 0;
  if(t<=n){const f=factor(d.growth,t);return d.initial*f.growth+d.deposit*f.sum}
  const f=factor(d.draw,n+m-t);return rent*f.sum/f.growth;
 }
 return {capital,rent,total:d.pension+rent,gap:d.target-d.pension-rent,needed,deposit,n,m,balance};
}
if(typeof module!=='undefined')module.exports={calculate,defaults,factor};
