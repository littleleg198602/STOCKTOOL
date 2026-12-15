'use strict';
const assert = require('node:assert/strict');
const {calculate, defaults} = require('../site/penzio/model.js');
const zero = calculate({...defaults, growth:0, draw:0});
assert.equal(zero.needed, 3960000);
assert.equal(zero.deposit, 12034);
assert.equal(calculate({...defaults,initial:0,deposit:0}).rent,0);
assert.equal(calculate({...defaults,target:10000}).deposit,0);
let cases=0;
for(const growth of [-3,0,0.1,3,10]){
 for(const draw of [-3,0,1,10]){
  for(const years of [1,20,45]){
   for(const age of [18,40,64]){
    const d={...defaults,growth,draw,years,age},r=calculate(d);
    let b=d.initial;
    for(let t=1;t<=r.n+r.m;t++){
     b*=Math.pow(1+(t<=r.n?growth:draw)/100,1/12);
     b+=t<=r.n?d.deposit:-r.rent;
     assert(Math.abs(b-r.balance(t))<.02);
    }
    assert(calculate({...d,deposit:r.deposit}).total>=d.target-.001);
    if(r.deposit>0) assert(calculate({...d,deposit:r.deposit-1}).total<d.target);
    cases++;
   }
  }
 }
}
console.log(cases+' scénářů ověřeno.');
