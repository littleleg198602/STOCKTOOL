"use strict";
(function(root){
  const day = t => Math.floor(t/86400)*86400;
  const side = strategy => ["SHORT","PRESSURE_CONTINUATION"].includes(strategy) ? -1 : 1;
  const mean = values => values.length ? values.reduce((a,b)=>a+b,0)/values.length : null;
  const round = x => Math.round(x*1e5)/1e5;

  function net(entry,exit,d,costs){
    const impact=(costs.spread/2+costs.slippage)/10000;
    return d*(exit*(1-d*impact)/(entry*(1+d*impact))-1)*100-2*costs.commission/100;
  }
  function indexSeries(bars,offset=0){
    const prices=new Map();
    let sum=0,last=-Infinity;
    for(let i=0;i<bars.length;i++){
      const b=bars[i],t=day(Number(b.t)+3600*offset);
      if(!Number.isFinite(t)||t<=last||!Number.isFinite(+b.o)||!Number.isFinite(+b.c)||!(b.o>0&&b.c>0)) throw Error("Neplatná D1 indexu.");
      last=t;
      sum+=Number(b.c);
      if(i>=200) sum-=Number(bars[i-200].c);
      let regime="unknown";
      if(i>=199){
        const distance=b.c/(sum/200)-1;
        regime=distance>0.0200000001?"bull":distance< -0.0200000001?"bear":"flat";
      }
      prices.set(t,{open:Number(b.o),regime});
    }
    return prices;
  }
  function context(rows,options,markets){
    const calendar=new Set(),symbols=new Set();
    const universe=rows.filter(r=>r.status==="ok").sort((a,b)=>a.symbol.localeCompare(b.symbol,"en"));
    for(const row of universe){
      if(symbols.has(row.symbol)) throw Error("Opakovaný titul: "+row.symbol);
      symbols.add(row.symbol);
      if(!row.signals||row.time.length!==row.open.length||row.close.length!==row.time.length)
        throw Error("Chybí časová řada D1. Zkontroluj verzi API.");
      row.days=row.time.map(day);
      for(let i=0;i<row.days.length;i++){
        const d=row.days[i];
        if(!Number.isFinite(d)||d<=row.days[i-1]||!(row.open[i]>0&&row.close[i]>0))
          throw Error("Neplatná nebo duplicitní D1 pro "+row.symbol);
        if(d>=options.from&&d<=options.to) calendar.add(d);
      }
    }
    const dates=Array.from(calendar).sort((a,b)=>a-b);
    if(!dates.length) throw Error("Pro zvolené období nejsou platná data D1.");
    const index=markets[options.regimeIndex];
    if(options.regime!=="all"&&!index?.size) throw Error("Pro filtr režimu je potřeba index D1.");
    if(options.regime!=="all"&&!dates.some(t=>index.has(t)&&index.get(t).regime!=="unknown"))
      throw Error("Ve vybraném období chybí režim trhu. Ověř data indexu a 200 svíček pro SMA.");
    return {universe,dates,options,markets,index};
  }
  function eligible(ctx,date){
    const {from,to,regime}=ctx.options;
    if(date<from||date>to) return false;
    return regime==="all"||ctx.index?.get(date)?.regime===regime;
  }
  function sample(ctx,strategy,horizon){
    const required=(["BUY","SHORT"].includes(strategy)?210:80)+horizon+1;
    const group={strategy,horizon,trades:[],seen:0,unclosed:0,overlap:0,tooShort:0,required};
    const d=side(strategy),costs=ctx.options.costs;
    for(const row of ctx.universe){
      if(row.days.length<required){group.tooShort++;continue;}
      let next=0;
      for(const [i,setup] of row.signals[strategy]){
        if(!eligible(ctx,row.days[i])) continue;
        group.seen++;
        const enter=i+1,leave=enter+horizon;
        if(enter<next){group.overlap++;continue;}
        next=leave+1;
        if(leave>=row.days.length||row.days[leave]>ctx.options.to){group.unclosed++;continue;}
        const entry=row.open[enter],exit=row.open[leave];
        const trade={
          symbol:row.symbol,strategy,setup,horizon,side:d===1?"LONG":"SHORT",
          signal_time:row.time[i],entry_time:row.time[enter],exit_time:row.time[leave],
          entry,exit,gross_pct:round(d*(exit/entry-1)*100),net_pct:round(net(entry,exit,d,costs))
        };
        if(strategy==="PRESSURE_CONTINUATION"&&setup==="PANIC")
          trade.panic_long_net_pct=round(net(entry,exit,1,costs));
        group.trades.push(trade);
      }
    }
    return group;
  }
  function compare(trades,index){
    const stock=[],market=[];
    for(const trade of trades){
      const a=index?.get(day(trade.entry_time)),b=index?.get(day(trade.exit_time));
      if(!a||!b) continue;
      stock.push(trade.net_pct);
      market.push((b.open/a.open-1)*100);
    }
    const own=mean(stock),reference=mean(market);
    return {count:stock.length,own,reference,excess:stock.length?own-reference:null};
  }
  function describe(trades,index){
    const regimes={bull:[],flat:[],bear:[],unknown:[]};
    const entries=new Map(),values=[];
    for(const trade of trades){
      const key=day(trade.entry_time);
      const bucket=entries.get(key)||{sum:0,count:0};
      bucket.sum+=trade.net_pct;
      bucket.count++;
      entries.set(key,bucket);
      values.push(trade.net_pct);
      const regime=index?.get(day(trade.signal_time))?.regime||"unknown";
      regimes[regime].push(trade.net_pct);
    }
    values.sort((a,b)=>a-b);
    return {days:entries.size,dayMean:mean(Array.from(entries.values(),b=>b.sum/b.count)),
      trimmed:mean(values.slice(0,-5)),
      regimes:Object.entries(regimes).map(([name,v])=>({name,count:v.length,avg:mean(v)}))};
  }

  // Positions follow raw signals, including those still open at the right boundary.
  // A capacity rejection must never block the next eligible signal.
  function portfolio(ctx,strategy,horizon,multiplier=1){
    const {capital,slots,weight,from,to}=ctx.options;
    const costs=Object.fromEntries(Object.entries(ctx.options.costs).map(([k,v])=>[k,v*multiplier]));
    const d=side(strategy),orders=new Map();
    for(const row of ctx.universe){
      for(const [i] of row.signals[strategy]){
        const t=row.days[i+1];
        if(!eligible(ctx,row.days[i])||t==null||t<from||t>to) continue;
        if(!orders.has(t)) orders.set(t,[]);
        orders.get(t).push({row,index:i+1});
      }
    }
    const active=new Map(),curve=[],returns=[];
    let equity=capital,peak=capital,drawdown=0,settled=capital,closed=0,skipped=0,overlap=0;
    let staleMarks=0,bankrupt=false;
    const impact=(costs.spread/2+costs.slippage)/10000,fee=costs.commission/10000;
    for(const t of ctx.dates){
      const exited=new Set();
      let reserved=0,atOpen=settled;
      for(const [symbol,p] of active){
        const row=p.row;
        if(row.days[p.mark+1]===t) p.mark++;
        const fresh=row.days[p.mark]===t;
        if(!fresh) staleMarks++;
        if(p.mark===p.exit){
          const pnl=p.amount*net(p.entry,row.open[p.mark],d,costs)/100;
          settled+=pnl;
          atOpen+=pnl;
          active.delete(symbol);
          exited.add(symbol);
          closed++;
          continue;
        }
        const price=fresh?row.open[p.mark]:row.close[p.mark];
        atOpen+=d*p.units*(price-p.fill)-p.amount*fee;
        reserved+=p.amount*(1+fee);
      }
      const budget=Math.max(0,atOpen)*weight/100;
      let free=Math.max(0,Math.min(settled,atOpen)-reserved);
      for(const {row,index} of orders.get(t)||[]){
        if(active.has(row.symbol)||exited.has(row.symbol)){overlap++;continue;}
        if(active.size>=slots||free<=1e-8||budget<=0){skipped++;continue;}
        const amount=Math.min(budget,free/(1+fee));
        const entry=row.open[index],fill=entry*(1+d*impact);
        active.set(row.symbol,{row,entry,fill,units:amount/fill,amount,mark:index,exit:index+horizon});
        free-=amount*(1+fee);
      }
      const before=equity;
      equity=settled;
      for(const p of active.values()) equity+=d*p.units*(p.row.close[p.mark]-p.fill)-p.amount*fee;
      peak=Math.max(peak,equity);
      drawdown=Math.max(drawdown,100*(1-equity/peak));
      returns.push(equity/before-1);
      curve.push({t,value:100*equity/capital,equity,positions:active.size});
      if(equity<=0){bankrupt=true;break;}
    }
    return {equity,pct:100*(equity/capital-1),drawdown,closed,skipped,overlap,open:active.size,
      staleMarks,bankrupt,curve,returns};
  }

  // Train on completed trades only. Each validation window is observed once.
  function walkForward(groups,dates){
    if(dates.length<100) return [];
    const result=[];
    for(let fold=0;fold<4;fold++){
      const start=dates[Math.floor(dates.length*(6+fold)/10)];
      const end=dates[Math.floor(dates.length*(7+fold)/10)-1];
      let winner=null;
      for(const g of groups){
        let sum=0,count=0;
        const days=new Set();
        for(const t of g.trades){
          if(day(t.exit_time)>=start) continue;
          sum+=t.net_pct;
          count++;
          days.add(day(t.entry_time));
        }
        if(count<30||days.size<10) continue;
        if(!winner||sum/count>winner.train) winner={group:g,train:sum/count,count};
      }
      if(!winner){result.push({start,end,count:0});continue;}
      const test=winner.group.trades.filter(t=>day(t.signal_time)>=start&&day(t.exit_time)<=end);
      result.push({start,end,horizon:winner.group.horizon,train:winner.train,trainCount:winner.count,
        count:test.length,avg:mean(test.map(t=>t.net_pct))});
    }
    return result;
  }

  // Circular block bootstrap preserves consecutive five-session returns.
  function bootstrap(returns,runs=500,seed=42){
    if(returns.length<60||returns.filter(x=>x!==0).length<10) return null;
    const results=[],drawdowns=[];
    function random(){
      seed=(Math.imul(seed,1664525)+1013904223)>>>0;
      return seed/4294967296;
    }
    for(let run=0;run<runs;run++){
      let equity=1,peak=1,dd=0,index=0;
      for(let i=0;i<returns.length;i++){
        if(i%5===0) index=Math.floor(random()*returns.length);
        equity=Math.max(0,equity*(1+returns[index]));
        index=(index+1)%returns.length;
        peak=Math.max(peak,equity);
        dd=Math.max(dd,1-equity/peak);
      }
      results.push(100*(equity-1));
      drawdowns.push(100*dd);
    }
    results.sort((a,b)=>a-b);
    drawdowns.sort((a,b)=>a-b);
    return {dd95:drawdowns[Math.ceil(runs*.95)-1],p05:results[Math.ceil(runs*.05)-1],
      loss:100*results.filter(v=>v<0).length/runs};
  }
  root.StockResearch={day,net,indexSeries,context,sample,portfolio,compare,describe,walkForward,bootstrap};
})(typeof window==="undefined"?globalThis:window);
