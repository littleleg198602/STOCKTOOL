<?php
declare(strict_types=1);
/**
 * StockTool Backtesting Engine v2.0 – pure PHP library.
 *
 * Reuses the EXACT current live BUY, SHORT and Market Pressure rules.
 * Signal at completed D1 bar i; execution at open(i+1);
 * exit at open(i+1+horizon). Neither signal nor entry can see future bars.
 * Per symbol / strategy / horizon: at most ONE open trade at a time.
 */
if (!defined('STOCKTOOL_BACKTEST_ENGINE')) {
    http_response_code(404);
    exit;
}
define('STOCKTOOL_BUY_RULES', true);
define('STOCKTOOL_SHORT_RULES', true);
define('STOCKTOOL_PRESSURE_RULES', true);
require_once __DIR__ . '/../../buy-scanner/api/buy_rules.php';
require_once __DIR__ . '/../../short-scanner/api/short_rules.php';
require_once __DIR__ . '/../../market-pressure/api/pressure_rules.php';

const BT_STRATEGIES = ['BUY', 'SHORT', 'PRESSURE_REVERSAL', 'PRESSURE_CONTINUATION', 'PANIC_LONG', 'EXHAUSTION_LONG'];
const BT_HORIZONS = [1, 5, 10, 20, 60];

/** Reject corrupted datasets instead of silently producing a profitable curve. */
function bt_prepare(array $dataset, int $now): array {
    $source = $dataset['bars'] ?? null;
    if (!is_array($source)) return ['ok'=>false,'reason'=>'not_an_array','bars'=>[]];
    if (($dataset['timeframe'] ?? '') !== 'D1') return ['ok'=>false,'reason'=>'not_D1','bars'=>[]];
    $clean = []; $seen = [];
    foreach ($source as $row) {
        if (!is_array($row) ||
            !isset($row['t'],$row['o'],$row['h'],$row['l'],$row['c'])) {
            return ['ok'=>false,'reason'=>'bad_OHLC','bars'=>[]];
        }
        $t = (int)$row['t'];
        $o = (float)$row['o'];$h=(float)$row['h'];
        $l = (float)$row['l'];$c=(float)$row['c'];
        $v = isset($row['v']) && is_numeric($row['v']) ? (float)$row['v'] : 0.0;
        if ($t < 946684800 || $t > $now+86400 ||
            !is_finite($o) || !is_finite($h) || !is_finite($l) ||
            !is_finite($c) || !is_finite($v) ||
            $o<=0 || $h<=0 || $l<=0 || $c<=0 || $v<0 ||
            $h < max($o,$c,$l) || $l > min($o,$c,$h)) {
            return ['ok'=>false,'reason'=>'bad_OHLC','bars'=>[]];
        }
        if (isset($seen[(string)$t])) {
            return ['ok'=>false,'reason'=>'duplicate_timestamp','bars'=>[]];
        }
        $seen[(string)$t]=true;
        $clean[]=['t'=>$t,'o'=>$o,'h'=>$h,'l'=>$l,'c'=>$c,'v'=>$v];
    }
    usort($clean, static fn($a,$b) => $a['t']<=>$b['t']);
    $n=count($clean);
    // A delayed upload is still valid historical research but is marked stale.
    $stale = $n>0 && $clean[$n-1]['t'] < $now-10*86400;
    return ['ok'=>true,'reason'=>null,'bars'=>$clean,'stale'=>$stale];
}
function bt_direction(string $strategy): int {
    return in_array($strategy, ['SHORT','PRESSURE_CONTINUATION'], true) ? -1 : 1;
}
function bt_min_history(string $strategy): int {
    return in_array($strategy, ['BUY','SHORT'], true) ? 210 : 80;
}
/** Return a canonical current scanner setup on this historical signal date. */
function bt_signal(array $knownBars, string $symbol, string $strategy): ?string {
    $last=$knownBars[count($knownBars)-1]??null;
    if ($last===null || count($knownBars) < bt_min_history($strategy)) return null;
    // Clock simulates end of THIS bar only. Its future is not in knownBars.
    $asOf = $last['t']+1;
    $input=['symbol'=>$symbol,'timeframe'=>'D1','bars'=>$knownBars];
    if ($strategy==='BUY') {
        $x=analyze_dataset($input,$asOf);
        return $x['candidate'] ? (string)$x['raw_setup'] : null;
    }
    if ($strategy==='SHORT') {
        $x=sh_analyze($input,$asOf);
        return $x['candidate'] ? (string)$x['raw_setup'] : null;
    }
    $x=mp_analyze($input,$asOf);
    if ($strategy==='PANIC_LONG' && $x['panic']) return 'PANIC';
    if ($strategy==='EXHAUSTION_LONG' && $x['exhaustion']) return 'EXHAUSTION';
    if ($strategy==='PRESSURE_REVERSAL' && $x['watch_buy']) return (string)$x['setup'];
    if ($strategy==='PRESSURE_CONTINUATION' && $x['watch_down']) return (string)$x['setup'];
    return null;
}

function bt_net_pct(float $entryOpen, float $exitOpen, int $direction, array $costs): float {
    $impact=($costs['spread']/2+$costs['slippage'])/10000;
    $entryExecuted=$entryOpen*(1+$direction*$impact);
    $exitExecuted=$exitOpen*(1-$direction*$impact);
    return $direction*($exitExecuted/$entryExecuted-1)*100
        -2*$costs['commission']/100;
}
/**
 * Execution at following OPEN (no same-bar fill), fixed OPEN h trading bars
 * later. Spread is full bid-ask in bps, half paid at each execution.
 * Slippage and commissions apply to both entry and exit.
 */
function bt_trade(array $bars, int $signalIndex, string $symbol,
                  string $strategy, string $setup, int $h,
                  array $costs): array {
    $entryIndex=$signalIndex+1;
    $exitIndex=$entryIndex+$h;
    $direction=bt_direction($strategy);
    $entryOpen=$bars[$entryIndex]['o'];
    $exitOpen=$bars[$exitIndex]['o'];
    $gross=$direction*($exitOpen/$entryOpen-1)*100;
    $net=bt_net_pct($entryOpen,$exitOpen,$direction,$costs);
    $trade = [
        'symbol'=>$symbol,'strategy'=>$strategy,'setup'=>$setup,
        'horizon'=>$h, 'side'=>$direction===1?'LONG':'SHORT',
        'signal_time'=>$bars[$signalIndex]['t'],
        'entry_time'=>$bars[$entryIndex]['t'],
        'exit_time'=>$bars[$exitIndex]['t'],
        'entry'=>round($entryOpen,6),
        'exit'=>round($exitOpen,6),
        'gross_pct'=>round($gross,5),'net_pct'=>round($net,5)
    ];
    if ($strategy==='PRESSURE_CONTINUATION' && $setup==='PANIC') {
        $trade['panic_long_net_pct'] = round(bt_net_pct($entryOpen,$exitOpen,1,$costs),5);
    }
    return $trade;
}

/** Evaluate all selected horizons using ONE historical signal pass. */
function bt_evaluate(array $bars,string $symbol,string $strategy,
                     array $horizons,array $costs): array {
    $n=count($bars);
    $min=bt_min_history($strategy);
    // Evaluate ALL historical signal dates, including the most recent D1.
    // A recent signal without a future exit is counted as "unclosed",
    // never as a winning or losing trade.
    $lastSignalIndex=$n-1;
    $signals=[];
    for($i=$min-1; $i<=$lastSignalIndex; $i++) {
        $known=array_slice($bars,0,$i+1);
        $setup=bt_signal($known,$symbol,$strategy);
        if($setup!==null) $signals[]=['i'=>$i,'setup'=>$setup];
    }
    $groups=[];
    foreach($horizons as $h) {
        $items=[]; $nextAvailableEntry=0; $unclosed=0; $overlaps=0;
        foreach($signals as $signal) {
            $enter=$signal['i']+1;
            $leave=$enter+$h;
            if($enter < $nextAvailableEntry) { $overlaps++; continue; }
            if($leave >= $n) { $unclosed++; $nextAvailableEntry=$leave+1; continue; }
            $items[]=bt_trade($bars,$signal['i'],$symbol,$strategy,$signal['setup'],$h,$costs);
            // A new trade may enter at the NEXT day's open after exit.
            // A signal at close before this day is still eligible.
            $nextAvailableEntry=$leave+1;
        }
        $groups[]=[
            'strategy'=>$strategy,'horizon'=>$h,'trades'=>$items,
            'count'=>count($items),'unclosed'=>$unclosed,'overlap_skipped'=>$overlaps,
            'signals_seen'=>count($signals),
            'min_bars_required'=>$min+$h+1
        ];
    }
    return $groups;
}
function bt_analyze_dataset(array $data,array $strategies,array $horizons,
                            array $costs,int $now): array {
    $symbol=(string)($data['symbol']??'');
    $prepared=bt_prepare($data,$now);
    $bars=$prepared['bars'];
    $n=count($bars);
    $result=[
        'symbol'=>$symbol,'status'=>'ok','reason'=>null,
        'bars'=>$n,'stale'=>($prepared['stale']??false),
        'last_time'=>$n?$bars[$n-1]['t']:null,
        'groups'=>[]
    ];
    if (!$prepared['ok']) {
        $result['status']='bad_data';
        $result['reason']=$prepared['reason'];
        return $result;
    }
    foreach($strategies as $strategy) {
        $groups=bt_evaluate($bars,$symbol,$strategy,$horizons,$costs);
        foreach($groups as $group) {
            $required=bt_min_history($strategy)+(int)$group['horizon']+1;
            if($n<$required) {
                $result['groups'][]=[
                    'strategy'=>$strategy, 'horizon'=>(int)$group['horizon'],
                    'status'=>'too_short','required'=>$required,'available'=>$n
                ];
            } else {
                $result['groups'][]=['strategy'=>$strategy,'status'=>'ok']+$group;
            }
        }
    }
    return $result;
}

/**
 * Single pass for long histories. Keep Wilder smoothing from the first bar
 * and use the same classifiers as the scanners. Only indices, setup names and
 * the D1 marks are sent once, regardless of the number of holding periods.
 */
function bt_series(array $data, array $strategies, int $now): array {
    $prepared = bt_prepare($data, $now);
    $bars = $prepared['bars'];
    $row = [
        'symbol'=>$data['symbol'], 'status'=>$prepared['ok'] ? 'ok' : 'bad_data',
        'reason'=>$prepared['reason'], 'stale'=>$prepared['stale'] ?? false,
        'updated_at'=>(int)($data['updated_at'] ?? 0), 'bars'=>count($bars),
        'time'=>array_column($bars,'t'), 'open'=>array_column($bars,'o'),
        'close'=>array_column($bars,'c'), 'signals'=>array_fill_keys($strategies, [])
    ];
    $signals = &$row['signals'];
    $stock = isset($signals['BUY']) || isset($signals['SHORT']);
    $pressure = count(array_diff($strategies, ['BUY','SHORT'])) > 0;
    $lastPressure = null;
    $closes = $row['close'];
    $highs = array_column($bars, 'h');
    $lows = array_column($bars, 'l');
    $gain = $loss = $atr = 0.0;
    for ($i=1, $n=count($bars); $i<$n; $i++) {
        $bar = $bars[$i];
        $close = $closes[$i];
        if ($pressure && $i >= 74) {
            $features = mp_features($bars, $i);
            if ($features !== null) {
                $age = $lastPressure === null ? null : $i - $lastPressure;
                if ($i >= 79) {
                    $result = ['setup'=>'NONE', 'reasons'=>[]];
                    mp_classify($bars, $i+1, $features, $age !== null && $age <= 5 ? $age : null, $result);
                    if (isset($signals['PANIC_LONG']) && $result['panic'])
                        $signals['PANIC_LONG'][] = [$i, 'PANIC'];
                    if (isset($signals['EXHAUSTION_LONG']) && $result['exhaustion'])
                        $signals['EXHAUSTION_LONG'][] = [$i, 'EXHAUSTION'];
                    if (isset($signals['PRESSURE_REVERSAL']) && $result['watch_buy'])
                        $signals['PRESSURE_REVERSAL'][] = [$i, $result['setup']];
                    if (isset($signals['PRESSURE_CONTINUATION']) && $result['watch_down'])
                        $signals['PRESSURE_CONTINUATION'][] = [$i, $result['setup']];
                }
                if ($features['panic'] || $features['forced']) $lastPressure = $i;
            }
        }
        if (!$stock) continue;
        $delta = $close - $closes[$i-1];
        $range = mp_range($bar, $closes[$i-1]);
        if ($i <= 14) {
            $gain += max($delta, 0.0);
            $loss += max(-$delta, 0.0);
            $atr += $range;
            if ($i === 14) {
                $gain /= 14;
                $loss /= 14;
                $atr /= 14;
            }
            continue;
        }
        $gain = ($gain * 13 + max($delta, 0.0)) / 14;
        $loss = ($loss * 13 + max(-$delta, 0.0)) / 14;
        $atr = ($atr * 13 + $range) / 14;
        if ($i < 209) continue;
        $rsi = $loss == 0 ? ($gain == 0 ? 50 : 100) : 100 - 100/(1+$gain/$loss);
        $sma50 = array_sum(array_slice($closes,$i-49,50))/50;
        $past50 = array_sum(array_slice($closes,$i-54,50))/50;
        $sma200 = array_sum(array_slice($closes,$i-199,200))/200;
        $reasons = [];
        if (isset($signals['BUY']) && $close > $sma200 && $sma50 > $sma200 && $sma50 >= $past50) {
            $setup = buy_classify(true,$close,max(array_slice($highs,$i-20,20)),
                                  $sma50,$sma200,$rsi,$reasons);
            if (in_array($setup, ['TREND','BREAKOUT','PULLBACK'], true)) $signals['BUY'][] = [$i,$setup];
        }
        if (isset($signals['SHORT']) && $close < $sma200 && $sma50 < $sma200 && $sma50 < $past50) {
            [$setup,$flags] = sh_classify(true,$bar,min(array_slice($lows,$i-20,20)),
                $sma50,$sma200,$rsi,($close/$closes[$i-5]-1)*100,($close/$closes[$i-20]-1)*100,
                ($close/$sma50-1)*100,$atr/$close*100,$closes[$i-1],$reasons);
            if (!$flags && in_array($setup,['DOWNTREND','BREAKDOWN','FAILED_RALLY'],true))
                $signals['SHORT'][] = [$i,$setup];
        }
    }
    return $row;
}
