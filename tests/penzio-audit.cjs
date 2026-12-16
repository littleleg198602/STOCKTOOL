'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {compute,defaults,fields}=require('../site/penzio/audit-model.js');
const read=require('../site/penzio/audit-import.js');
const run=x=>compute({...defaults,...x});
async function check(){
 const file='Penzijni_audit.xlsx';
 const inputs=await read(new File([fs.readFileSync(path.join(__dirname,'..',file))],file));
 assert.equal(fields.length,45);
 assert.deepEqual(inputs,defaults);
 assert.deepEqual(await read(new File([JSON.stringify({format:'penzio-audit-1',inputs})],'audit.json')),inputs);
 await assert.rejects(read(new File(['broken'],'broken.xlsx')));
 const o=compute(inputs);
 const eq=(actual,expected)=>assert.deepEqual(actual.map(n=>Math.round(n)||0),expected);
 eq([o.tax,o.initial,o.deposit,o.own],[0,500000,5040,3700]);
 eq([...o.disability.map(x=>x.missing),o.death],[1800000,2160000,1800000,0]);
 eq([o.horizon,o.shortRent,o.needed,o.capital,o.missing,o.extra,o.reserve,o.reserveGap,o.free,o.after],
 [15,17000,5100000,1919230,3180770,14059,180000,80000,11300,-2759]);
 assert(o.horizon>0);
 eq(o.scenarios.flatMap(x=>[x.capital,x.missing,x.extra]),[1558479,3541521,18251,1919230,3180770,14059,2374180,2725820,10293]);
 const same=run({V5:65});
 assert.equal(same.horizon,0);
 assert.equal(same.capital,o.initial);
 assert.equal(same.extra,0);
 assert(same.scenarios.every(v=>v.extra===0));
 assert.equal(run({V5:70}).months,0);
 assert.equal(run({V12:0}).capital,500000+5040*180);
 assert.equal(run({V9:10000}).extra,0);
 assert.equal(run({P10:2000000}).disability[0].missing,0);
 assert.equal(run({V16:400000,P14:10000,P15:12000,P16:30000,P17:2,P18:90000}).death,502000);
 assert.equal(run({P14:50000,V16:20000}).death,20000);
 assert.equal(run({S13:48000,S14:15}).tax,7200);
 assert.equal(run({S13:48000,S14:15,V14:345000}).capital,o.capital);
 assert.equal(run({S9:5000,S11:1800,P13:1500}).free,o.free);
 assert.equal(run({S10:2000,S11:500}).free,o.free-2000);
 assert.throws(()=>run({V11:0}));
 assert.throws(()=>run({V7:NaN}));
 for(const V12 of [-5,0,3.54,10])for(const V13 of [-2,0,2]){
  const t=run({V12,V13});let b=t.initial,goal=b;
  for(let m=0;m<t.months;m++){
   b=b*Math.pow(1+V12/100,1/12)+t.deposit;
   goal=goal*Math.pow(1+V12/100,1/12)+t.deposit+t.extra;
  }
  assert(Math.abs(t.capital-b)<.001);
  assert(Math.abs(goal-Math.max(t.capital,t.needed))<.001);
  goal=t.needed;
  for(let m=0;m<defaults.V11*12;m++)goal=goal*Math.pow(1+V13/100,1/12)-t.shortRent;
  assert(Math.abs(goal)<.001);
 }
 console.log('Penzio: XLSX, JSON, 45 vstupů, 28 výsledkových buněk a mezní případy souhlasí.');
}
check().catch(e=>{console.error(e);process.exitCode=1});
