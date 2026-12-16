"use strict";
const assert=require("node:assert/strict");
const test=require("node:test");
require("../site/backtesting/research.js");
const R=globalThis.StockResearch;
const time=i=>1577836800+i*86400;
const zero={spread:0,commission:0,slippage:0};
const defaults={regime:"all",regimeIndex:"sp",from:0,to:Infinity,slots:1,capital:1000,weight:100,costs:zero};
const arr=(n,fn)=>Array.from({length:n},(_,i)=>fn(i));
function ticker(symbol,indices=[79],n=100){
  const events=indices.map(i=>[i,"PANIC"]);
  return {symbol,status:"ok",time:arr(n,time),open:arr(n,()=>100),close:arr(n,()=>100),
    signals:{PANIC_LONG:events,PRESSURE_CONTINUATION:events,EXHAUSTION_LONG:[]}};
}
const context=(rows,opts={},markets={})=>R.context(rows,{...defaults,...opts},markets);
const near=(x,y)=>assert.ok(Math.abs(x-y)<1e-7,x+" vs "+y);
const long="PANIC_LONG",short="PRESSURE_CONTINUATION";
test("next open and fixed horizon, no duplicate fills, unmatched signal",()=>{
  const a=ticker("A",[79,80,81,82,99]);
  a.open[82]=110;
  const g=R.sample(context([a]),long,2);
  assert.equal(g.trades.length,2);
  assert.equal(g.trades[0].entry_time,time(80));
  assert.equal(g.trades[0].net_pct,10);
  assert.equal(g.overlap,2);assert.equal(g.unclosed,1);
  assert.equal(R.sample(context([a]),long,60).tooShort,1);
});
test("paired PANIC charges spread, slippage and commission on both sides",()=>{
  const a=ticker("A",[79,86]);
  a.open[82]=90;
  a.signals.PRESSURE_CONTINUATION[1]=[86,"FORCED_PROXY"];
  const ctx=context([a],{costs:{commission:1,spread:5,slippage:2}});
  const g=R.sample(ctx,short,2);
  const x=g.trades[0];
  assert.equal(x.gross_pct,10);
  assert.equal(x.net_pct,Number(((1-90.0405/99.955)*100-.02).toFixed(5)));
  assert.equal(x.panic_long_net_pct,Number(((89.9595/100.045-1)*100-.02).toFixed(5)));
  assert.equal(g.trades[1].panic_long_net_pct,undefined);
  assert.equal(R.sample(ctx,long,2).trades.length,2);
});
test("open loss can precede a profitable close, even at end of history",()=>{
  const a=ticker("A");a.close[80]=70;a.open[82]=110;
  const p=R.portfolio(context([a]),long,2);
  near(p.drawdown,30);near(p.equity,1100);assert.equal(p.closed,1);
  const q=R.portfolio(context([a],{to:time(80)}),long,2);
  assert.equal(q.open,1);near(q.equity,700);assert.equal(q.closed,0);
  assert.equal(R.portfolio(context([a],{from:time(80)}),long,2).open,0);
});
test("reserve short notional, fractional allocation and final settlement match independent fill math",()=>{
  const a=ticker("A");a.open[82]=80;
  const ctx=context([a],{weight:50,costs:{commission:2,spread:10,slippage:5}});
  near(R.portfolio(ctx,short,2).equity,1000+500*(1-80.08/99.9-.0004));
  near(R.portfolio(ctx,long,2).equity,1000+500*(79.92/100.1-1-.0004));
  assert.ok(R.portfolio(ctx,long,2,2).equity<R.portfolio(ctx,long,2).equity);
});
test("simultaneous orders, capacity rejection does not lock out later signals",()=>{
  const a=ticker("A"),b=ticker("B",[79,81]);a.open[82]=110;b.open[84]=120;
  const p=R.portfolio(context([b,a]),long,2);
  assert.equal(p.skipped,1);assert.equal(p.closed,2);near(p.equity,1320);
  assert.equal(Math.max(...p.curve.map(v=>v.positions)),1);
});
test("missing quote carried forward and counted",()=>{
  const a=ticker("A"),b=ticker("B",[]);
  for(const key of ["time","open","close"])a[key].splice(81,1);
  a.close[80]=85;
  const p=R.portfolio(context([a,b]),long,2);
  assert.equal(p.staleMarks,1);near(p.curve[81].equity,850);
});
test("paired benchmark needs both dates, regime uses only signal close",()=>{
  const a=ticker("A",[209],240);
  const rows=arr(220,i=>({t:time(i)-3600,o:i===212?105:100,c:i===209?110:100}));
  const index=R.indexSeries(rows,1);
  assert.equal(index.get(time(198)).regime,"unknown");
  assert.equal(index.get(time(199)).regime,"flat");
  const ctx=context([a],{regime:"bull"},{sp:index});
  const g=R.sample(ctx,long,2);
  assert.equal(g.trades.length,1);near(R.compare(g.trades,index).excess,-5);
  index.delete(time(212));
  assert.equal(R.compare(g.trades,index).excess,null);
  assert.throws(()=>context([a],{regime:"bull"}));
  assert.throws(()=>context([a],{regime:"bull"},{sp:R.indexSeries(rows.slice(0,100),1)}));
});
test("duplicates and malformed data fail closed",()=>{
  const a=ticker("A");
  assert.throws(()=>context([a,a]));
  a.time[1]=a.time[0];assert.throws(()=>context([a]));
  assert.throws(()=>R.indexSeries([{t:1,c:100,o:100},{t:2,c:101,o:100}]));
});
test("walk-forward excludes trades crossing either boundary and the future cannot select the horizon",()=>{
  const trade=(i,net_pct)=>({signal_time:time(i),entry_time:time(i+1),exit_time:time(i+2),net_pct});
  const g=(horizon,value)=>({horizon,trades:arr(100,i=>trade(i,value))});
  const a=g(1,1),b=g(5,.5);
  a.trades.push(trade(120,-2),trade(118,-999),trade(138,999));
  b.trades.push(trade(121,500));
  const tests=R.walkForward([a,b],arr(200,time));
  assert.equal(tests.length,4);assert.equal(tests[0].horizon,1);
  assert.equal(tests[0].avg,-2);assert.equal(tests[0].count,1);
  assert.equal(tests[1].horizon,5);
  assert.equal(R.walkForward([a],arr(99,time)).length,0);
});
test("seeded block bootstrap and insufficient data",()=>{
  const r=arr(90,i=>i%7===0?-.03:.004);
  assert.deepEqual(R.bootstrap(r),R.bootstrap(r));
  assert.equal(R.bootstrap(r.slice(0,59)),null);
  assert.equal(R.bootstrap(r.map(()=>0)),null);
  assert.equal(R.bootstrap(r.map(()=>-.001)).loss,100);
});

if(process.argv.includes("--compare-php")){
  test("PHP and web agree on accepted fills, directions, overlap, costs and unmatched signals",()=>{
    const {execFileSync}=require("node:child_process");
    const output=execFileSync("php",["tests/backtesting_engine_test.php","--compare-browser"],
      {encoding:"utf8",maxBuffer:10*1024*1024});
    const cases=JSON.parse(output.trim().split("\n").at(-1));
    let checked=0;
    for(const fixture of cases){
      const ctx=context([fixture.row],{costs:fixture.costs});
      for(const group of fixture.groups){
        const g=R.sample(ctx,group.strategy,group.horizon);
        assert.equal(g.trades.length,group.count);
        assert.equal(g.seen,group.signals_seen);
        assert.equal(g.overlap,group.overlap_skipped);
        assert.equal(g.unclosed,group.unclosed);
        g.trades.forEach((trade,i)=>{
          const reference=group.trades[i];
          for(const key of ["symbol","side","setup","signal_time","entry_time","exit_time"])
            assert.equal(trade[key],reference[key]);
          for(const key of ["gross_pct","net_pct","panic_long_net_pct","entry","exit"]){
            if(key in reference)assert.ok(Math.abs(trade[key]-reference[key])<=.00001001,key);
            else assert.equal(trade[key],undefined);
          }
        });
        checked++;
      }
    }
    assert.equal(checked,60);
  });
}
