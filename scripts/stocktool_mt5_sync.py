#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""StockTool MT5 bulk bridge: read candles DIRECTLY from a running MT5 terminal.

No CSV, no EA, no orders. One Python process for hundreds of symbols.
Push completed OHLCV bars to private StockTool API via HTTPS.

Examples:
    py -3 stocktool_mt5_sync.py --discover
    py -3 stocktool_mt5_sync.py --once --max-symbols 10
    py -3 stocktool_mt5_sync.py --loop --max-symbols 700 --timeframe D1
"""
from __future__ import annotations

import argparse
import ctypes
from ctypes import wintypes
from datetime import datetime, timezone
import getpass
import json
import os
from pathlib import Path
import re
import ssl
import sys
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen
from urllib.parse import urlparse


_TLS_CONTEXT = None


def https_context():
    """Verify TLS using the Windows system trust store (not insecure mode).

    Windows Schannel can retrieve missing intermediate certificates when
    Python/OpenSSL cannot build the certificate chain on its own.
    """
    global _TLS_CONTEXT
    if _TLS_CONTEXT is not None:
        return _TLS_CONTEXT
    if os.name == "nt":
        try:
            import truststore
        except ImportError as exc:
            raise RuntimeError(
                "Chybi balik truststore pro certifikaty Windows. "
                "Spust: py -3 -m pip install truststore"
            ) from exc
        _TLS_CONTEXT = truststore.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    else:
        _TLS_CONTEXT = ssl.create_default_context()
    return _TLS_CONTEXT


API_URL = "https://www.stocktool.eu/test/data-manager/api/ingest.php"
CONTROL_URL = "https://www.stocktool.eu/test/data-manager/api/sync-control.php"
PRIVATE_FOLDER = Path.home() / ".stocktool"
SECRET_PATH = PRIVATE_FOLDER / "api_key.dpapi"
STATE_PATH = PRIVATE_FOLDER / "mt5_bulk_state.json"
TIMEFRAMES = ("M1", "M5", "M15", "M30", "H1", "H4", "D1", "W1")
TIMEFRAME_SECONDS = {"M1": 60, "M5": 300, "M15": 900, "M30": 1800,
                     "H1": 3600, "H4": 14400, "D1": 86400, "W1": 604800}
# Metadata path naming is defined by the broker. This is intentionally conservative.
STOCK_PATH = re.compile(r"stock|share|equit|equity|acciones|aktie|akcj", re.IGNORECASE)
MARKET_PATH = re.compile(r"index|indice|indices|forex|currency|currenc|metal|commodity|commodit|energy|crypto|future|futures|fx|cfd|spot", re.IGNORECASE)
NAME = re.compile(r"^[A-Za-z0-9._:-]{1,30}$")
MARKET_NAME = re.compile(r"^[A-Za-z0-9._:#@+-]{1,40}$")
# Market wrapper enables extended broker-symbol support for file lists.
MARKET_SYNC = False


def log(line: str) -> None:
    print(datetime.now().strftime("%H:%M:%S"), line, flush=True)


def protected_bytes(value: bytes, decrypt: bool) -> bytes:
    """Windows DPAPI: local key protected for the current Windows login."""
    if os.name != "nt":
        raise RuntimeError("Bezpečné uložení klíče v této verzi vyžaduje Windows.")
    class DATA_BLOB(ctypes.Structure):
        _fields_ = [("cbData", wintypes.DWORD), ("pbData", ctypes.POINTER(ctypes.c_byte))]
    crypt32 = ctypes.WinDLL("crypt32", use_last_error=True)
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    crypt32.CryptProtectData.argtypes = [
        ctypes.POINTER(DATA_BLOB), wintypes.LPCWSTR, ctypes.c_void_p,
        ctypes.c_void_p, ctypes.c_void_p, wintypes.DWORD,
        ctypes.POINTER(DATA_BLOB),
    ]
    crypt32.CryptProtectData.restype = wintypes.BOOL
    crypt32.CryptUnprotectData.argtypes = [
        ctypes.POINTER(DATA_BLOB), ctypes.c_void_p, ctypes.c_void_p,
        ctypes.c_void_p, ctypes.c_void_p, wintypes.DWORD,
        ctypes.POINTER(DATA_BLOB),
    ]
    crypt32.CryptUnprotectData.restype = wintypes.BOOL
    kernel32.LocalFree.argtypes = [ctypes.c_void_p]
    kernel32.LocalFree.restype = ctypes.c_void_p
    buffer = (ctypes.c_byte * len(value)).from_buffer_copy(value)
    source = DATA_BLOB(len(value), ctypes.cast(buffer, ctypes.POINTER(ctypes.c_byte)))
    result = DATA_BLOB()
    operation = crypt32.CryptUnprotectData if decrypt else crypt32.CryptProtectData
    if not operation(ctypes.byref(source), None, None, None, None, 0, ctypes.byref(result)):
        raise OSError("Windows nedovolil načíst/uložit šifrovaný API klíč.")
    try:
        return ctypes.string_at(result.pbData, result.cbData)
    finally:
        kernel32.LocalFree(ctypes.cast(result.pbData, ctypes.c_void_p))


def ask_api_key() -> str:
    """Open a native password dialog: Ctrl+V works reliably on Windows."""
    try:
        import tkinter as tk
        from tkinter import simpledialog
        root = tk.Tk()
        root.withdraw()
        root.attributes("-topmost", True)
        try:
            result = simpledialog.askstring(
                "StockTool – API klíč",
                "Vlož svůj StockTool API klíč z FORPSI (Ctrl+V):\n"
                "Z bezpečnostních důvodů se místo znaků zobrazují hvězdičky.",
                parent=root,
                show="*",
            )
        finally:
            root.destroy()
        if result is None:
            raise RuntimeError("Zadání klíče bylo zrušeno.")
        return result.strip()
    except Exception as exc:
        if isinstance(exc, RuntimeError) and str(exc) == "Zadání klíče bylo zrušeno.":
            raise
        print("Grafické okno nelze otevřít; použij pravé tlačítko pro vložení klíče.")
        print("V konzoli se vložené znaky z bezpečnostních důvodů nezobrazují.")
        return getpass.getpass("StockTool API klíč: ").strip()


def get_api_key(reset: bool = False) -> str:
    env = os.getenv("STOCKTOOL_API_KEY", "").strip()
    if env:
        if len(env) < 32:
            raise ValueError("STOCKTOOL_API_KEY musí mít alespoň 32 znaků.")
        return env
    if reset:
        SECRET_PATH.unlink(missing_ok=True)
    if SECRET_PATH.is_file():
        key = protected_bytes(SECRET_PATH.read_bytes(), decrypt=True).decode("utf-8")
        if len(key) >= 32:
            return key
        raise ValueError("Dříve uložený klíč je příliš krátký.")
    print("\nPRVNÍ SPUŠTĚNÍ: vlož soukromý StockTool API klíč z FORPSI.")
    print("Klíč se uloží šifrovaně pomocí Windows DPAPI, nikoliv do GitHubu.\n")
    key = ask_api_key()
    if len(key) < 32 or "\r" in key or "\n" in key:
        raise ValueError("Klíč musí mít alespoň 32 znaků.")
    PRIVATE_FOLDER.mkdir(parents=True, exist_ok=True)
    SECRET_PATH.write_bytes(protected_bytes(key.encode("utf-8"), decrypt=False))
    log("API klíč bezpečně uložen pro tento Windows účet.")
    return key


def remote_control(action: str, api_key: str, job_id: str = "",
                   *, success: bool = False, message: str = "",
                   progress: int = 0, total: int = 0) -> dict:
    """Bounded, authenticated HTTPS command channel; no server-side MT5 execution.

    The Windows connector alone claims pending jobs from the private server
    queue. A successful response here does NOT mean candles have arrived.
    """
    if action not in ("poll", "heartbeat", "finish", "cycle-start", "cycle-heartbeat", "cycle-finish"):
        raise ValueError("Unsupported remote operation.")
    if job_id and not re.fullmatch(r"[a-f0-9]{32}", job_id):
        raise ValueError("Invalid job identifier.")
    url = CONTROL_URL + ("?worker=poll" if action == "poll" else "")
    payload = None
    headers = {"Accept": "application/json",
               "User-Agent": "StockToolMT5Bulk/1.2",
               "X-StockTool-Key": api_key}
    if action != "poll":
        data = {"action": action, "id": job_id}
        if action in ("finish", "cycle-finish"):
            data.update({"success": success, "message": message[:180]})
        if action in ("heartbeat", "cycle-heartbeat"):
            data.update({"progress": progress, "total": total})
        payload = json.dumps(data).encode("utf-8")
        headers["Content-Type"] = "application/json"
    request = Request(url, data=payload, headers=headers,
                      method="GET" if action == "poll" else "POST")
    try:
        with urlopen(request, timeout=15, context=https_context()) as response:
            if not response.geturl().startswith("https://"):
                raise ConnectionError("Server returned insecure redirect.")
            data = json.loads(response.read(24000).decode("utf-8"))
    except (HTTPError, URLError, TimeoutError, OSError, ValueError) as exc:
        raise ConnectionError("MT5 control API not reachable: " + error_detail(exc)) from exc
    if not isinstance(data, dict) or not data.get("ok"):
        raise ConnectionError("MT5 control API returned an unsuccessful response.")
    return data


def load_state() -> dict:
    if not STATE_PATH.is_file():
        return {}
    try:
        data = json.loads(STATE_PATH.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (ValueError, OSError):
        log("UPOZORNĚNÍ: místní stav nelze načíst; bezpečně zopakujeme část historie.")
        return {}


def save_state(state: dict) -> None:
    PRIVATE_FOLDER.mkdir(parents=True, exist_ok=True)
    tmp = STATE_PATH.with_suffix(".tmp")
    tmp.write_text(json.dumps(state, separators=(",", ":")), encoding="utf-8")
    os.replace(tmp, STATE_PATH)


def arguments() -> argparse.Namespace:
    p = argparse.ArgumentParser(description="StockTool – automatická hromadná synchronizace MT5 (bez CSV).")
    mode = p.add_mutually_exclusive_group()
    mode.add_argument("--check-api", action="store_true", help="Zkontroluje HTTPS a API klíč bez připojení MT5.")
    mode.add_argument("--discover", action="store_true", help="Vypíše vybrané instrumenty brokera, bez odesílání.")
    mode.add_argument("--once", action="store_true", help="Provede jednu synchronizaci a skončí.")
    mode.add_argument("--loop", action="store_true", help="Pravidelně synchronizuje, dokud běží počítač a MT5.")
    mode.add_argument("--remote-control", choices=["poll","heartbeat","finish","cycle-start","cycle-heartbeat","cycle-finish"], default="",
                      help="Control channel for the authenticated PC agent (does not initialize MT5).")
    p.add_argument("--universe", choices=["stocks", "markets", "marketwatch", "file"], default="stocks",
                   help="stocks: pouze akcie; markets: indexy/forex/kovy podle cesty brokera; marketwatch: viditelné symboly; file: vlastní TXT seznam")
    p.add_argument("--symbols-file", type=Path, default=None, help="TXT se symboly po řádcích (jen pro --universe file).")
    p.add_argument("--max-symbols", type=int, default=700, help="Maximum instrumentů. Výchozí: 700.")
    p.add_argument("--timeframe", choices=TIMEFRAMES, default="D1",
                   help="Zpetna kompatibilita: jeden interval, vychozi D1.")
    p.add_argument("--timeframes", default="",
                   help="Vice MT5 intervalu v jediném procesu, např. H1,H4,D1,W1.")
    p.add_argument("--initial-bars", type=int, default=300, help="Počet dokončených svíček při prvním importu (1..5000).")
    p.add_argument("--d1-bars", type=int, default=2500,
                   help="Cílový počet uzavřených denních svíček včetně doplnění starších dat (1..5000).")
    p.add_argument("--interval-minutes", type=float, default=15.0, help="Interval kontroly, pokud je --loop.")
    p.add_argument("--delay", type=float, default=0.3, help="Minimální prodleva mezi HTTPS požadavky v sekundách.")
    p.add_argument("--reset-key", action="store_true", help="Při dalším připojení zadat nový API klíč.")
    p.add_argument("--terminal-path", type=str, default=None, help="Volitelná cesta k terminal64.exe.")
    p.add_argument("--job-id", default="", type=str, help="Opaque server job identifier for status/progress.")
    p.add_argument("--job-success", action="store_true", help="Report successful job completion.")
    p.add_argument("--job-message", default="", type=str, help="Brief outcome text for the Data Manager.")
    p.add_argument("--agent-heartbeat", action="store_true",
                   help="Update live Windows-agent presence while syncing local stock history.")
    return p.parse_args()


def get_symbols(mt5, cfg: argparse.Namespace) -> list[str]:
    symbols = mt5.symbols_get()
    if symbols is None:
        raise RuntimeError("Nelze načíst symboly z MT5: " + str(mt5.last_error()))
    if cfg.universe == "file":
        if not cfg.symbols_file or not cfg.symbols_file.is_file():
            raise ValueError("Zadej --symbols-file CESTA_K_TXT.")
        lines = cfg.symbols_file.read_text(encoding="utf-8-sig").splitlines()
        requested = list(dict.fromkeys(x.strip() for x in lines if x.strip() and not x.lstrip().startswith("#")))
        available = {s.name for s in symbols}
        missing = [s for s in requested if s not in available]
        if missing:
            log(f"CHYBÍ u brokera ({len(missing)}): " + ", ".join(missing[:15]) + ("..." if len(missing) > 15 else ""))
        symbol_pattern = MARKET_NAME if MARKET_SYNC else NAME
        found = [s for s in requested if s in available and symbol_pattern.fullmatch(s)]
    else:
        found = sorted({
            s.name for s in symbols
            if (MARKET_NAME if MARKET_SYNC else NAME).fullmatch(s.name) and (
                bool(getattr(s, "visible", False)) if cfg.universe == "marketwatch" else
                (bool(MARKET_PATH.search(str(getattr(s, "path", ""))))
                 and not bool(STOCK_PATH.search(str(getattr(s, "path", "")))))
                if cfg.universe == "markets" else
                bool(STOCK_PATH.search(str(getattr(s, "path", ""))))
            )
        })
    if MARKET_SYNC:
        # Even manual Market Watch/file selection must not silently import
        # known equity instruments into the isolated market dataset.
        stock_names = {s.name for s in symbols if STOCK_PATH.search(str(getattr(s, "path", "")))}
        removed = [name for name in found if name in stock_names]
        if removed:
            log(f"ODFILTROVÁNO {len(removed)} akcií: Market data přijímají pouze neakciové instrumenty.")
            found = [name for name in found if name not in stock_names]
    if len(found) > cfg.max_symbols:
        log(f"POZOR: nalezeno {len(found)} symbolů, limit je {cfg.max_symbols}. "
            "Pro kompletní pokrytí zvyš --max-symbols nebo použij --universe file.")
        found = found[:cfg.max_symbols]
    return found


def rates_to_bars(rates, before_time: int) -> list[dict]:
    out = []
    for row in rates:
        t = int(row["time"])
        if t >= before_time:
            continue  # Exclude still-open candle.
        out.append({
            "t": t, "o": float(row["open"]), "h": float(row["high"]),
            "l": float(row["low"]), "c": float(row["close"]),
            "v": int(row["tick_volume"])
        })
    # Deduplicate by timestamp; sorted oldest first, safe for incremental batches.
    return list({bar["t"]: bar for bar in sorted(out, key=lambda b: b["t"])}.values())


def error_detail(exc: Exception) -> str:
    """Keep the underlying TLS/DNS/timeout reason (never expose credentials)."""
    if isinstance(exc, HTTPError):
        return f"HTTP {exc.code} {exc.reason}"
    if isinstance(exc, URLError):
        reason = exc.reason
        return f"URLError: {type(reason).__name__}: {reason}"
    return f"{type(exc).__name__}: {exc}"


def preflight(api_key: str) -> None:
    """Check HTTPS reachability and authentication once before touching 700 tickers."""
    root = API_URL.rsplit("/", 1)[0]
    endpoints = [
        ("stav API", root + "/status.php", {}),
        ("ověření klíče", root + "/datasets.php", {"X-StockTool-Key": api_key}),
    ]
    for label, url, headers in endpoints:
        request = Request(url, headers={
            "Accept": "application/json", "User-Agent": "StockToolMT5Bulk/1.1",
            **headers
        }, method="GET")
        try:
            with urlopen(request, timeout=15, context=https_context()) as response:
                final_url = response.geturl()
                if not final_url.startswith("https://"):
                    raise RuntimeError("Server přesměroval HTTPS na nezabezpečené HTTP.")
                data = json.loads(response.read(200000).decode("utf-8"))
                if not data.get("ok"):
                    raise RuntimeError(f"{label}: server nevrátil ok:true.")
                if label == "stav API" and not data.get("configured"):
                    raise RuntimeError("API ještě nemá nastavený soukromý config.php na FORPSI.")
                if MARKET_SYNC and data.get("dataset") != "market":
                    raise RuntimeError("Market konektor odmítá zapisovat mimo oddělenou Market MT5 databázi.")
        except (HTTPError, URLError, TimeoutError, OSError, ValueError) as exc:
            raise ConnectionError(f"Nelze provést {label} ({url}): {error_detail(exc)}") from exc
        log(f"OK: {label} – HTTPS funguje.")
    log("Připojení na FORPSI v pořádku. Začínám synchronizovat svíčky z MT5.")


def post_chunk(api_key: str, symbol: str, timeframe: str, bars: list[dict], delay: float) -> None:
    payload = json.dumps({"symbol": symbol, "timeframe": timeframe, "bars": bars}, separators=(",", ":")).encode("utf-8")
    if len(payload) > 500000:
        raise ValueError("Dávka překračuje maximální velikost serverového požadavku.")
    req = Request(API_URL, payload, {
        "Content-Type": "application/json",
        "X-StockTool-Key": api_key,
        "Accept": "application/json",
        "User-Agent": "StockToolMT5Bulk/1.0"
    }, method="POST")
    last_error = None
    for attempt in range(3):
        try:
            with urlopen(req, timeout=25, context=https_context()) as response:
                data = json.loads(response.read(100000).decode("utf-8"))
                if not data.get("ok"):
                    raise RuntimeError("Server vrátil neúspěšnou odpověď.")
                if MARKET_SYNC and data.get("dataset") != "market":
                    raise RuntimeError("Přenos zastaven: server nepotvrdil správné Market úložiště.")
            if delay:
                time.sleep(delay)
            return
        except HTTPError as exc:
            last_error = f"HTTP {exc.code}"
            if exc.code in (400, 401, 403, 405, 413, 422):
                raise ConnectionError(f"Server odmítl data ({last_error}); ověř nastavení/klíč.") from exc
        except (URLError, TimeoutError, OSError, ValueError) as exc:
            last_error = error_detail(exc)
        time.sleep(min(2 ** attempt * 2, 8))
    raise ConnectionError(f"HTTPS spojení se StockTool API selhalo ({last_error}).")


def newest_closed_position(mt5, symbol: str, timeframe: int, name: str):
    """Find newest completed candle, including MT5 position 0 after period end.

    MT5 index 0 means the most recent candle. On weekends/market closures
    bar 0 can already be completed; blindly skipping it loses that bar.
    Conservative completion rule: candle open + nominal period <= UTC now.
    """
    most_recent = mt5.copy_rates_from_pos(symbol, timeframe, 0, 1)
    if most_recent is None or len(most_recent) == 0:
        return None
    opened_at = int(most_recent[0]["time"])
    position = 0 if opened_at + TIMEFRAME_SECONDS[name] <= time.time() - 5 else 1
    recent_closed = mt5.copy_rates_from_pos(symbol, timeframe, position, 1)
    if recent_closed is None or len(recent_closed) == 0:
        return None
    return position, int(recent_closed[0]["time"])


def sync_one(mt5, symbol: str, timeframe_name: str,
             cfg: argparse.Namespace, key: str, state: dict) -> tuple[str, int]:
    timeframe = getattr(mt5, "TIMEFRAME_" + timeframe_name)
    state_id = symbol + "|" + timeframe_name
    last_time = int(state.get(state_id, 0))
    info = mt5.symbol_info(symbol)
    was_selected = bool(info and getattr(info, "select", False))
    if not mt5.symbol_select(symbol, True):
        return ("symbol nedostupný v Market Watch", 0)
    try:
        completion = newest_closed_position(mt5, symbol, timeframe, timeframe_name)
        if completion is None:
            return ("bez dostupné historie", 0)
        newest_pos, latest_closed = completion
        history_key = state_id + "|history"
        history = state.get(history_key, {})
        target = max(cfg.initial_bars, cfg.d1_bars) if timeframe_name == "D1" else cfg.initial_bars
        backfill = timeframe_name == "D1" and (
            history.get("target", 0) < target or
            (history.get("count", 0) < target and time.time() >= history.get("retry_at", 0))
        )
        if last_time >= latest_closed and not backfill:
            return ("beze změny", 0)

        if backfill:
            rates = mt5.copy_rates_from_pos(symbol, timeframe, newest_pos, target)
            if rates is None or len(rates) == 0:
                return ("historie D1 se nenačetla", 0)
            # If a terminal was offline longer than the requested window,
            # include the missing middle before advancing its high-water mark.
            if last_time and int(rates[0]["time"]) > last_time:
                gap = mt5.copy_rates_range(symbol, timeframe,
                    datetime.fromtimestamp(last_time, tz=timezone.utc),
                    datetime.fromtimestamp(int(rates[0]["time"]), tz=timezone.utc))
                if gap is None or len(gap) == 0:
                    return ("chybí návaznost historie D1", 0)
                rates = [*gap, *rates]
        elif last_time:
            # Range includes the last acknowledged candle; the server deduplicates.
            dt_from = datetime.fromtimestamp(last_time, tz=timezone.utc)
            dt_to = datetime.fromtimestamp(int(time.time()), tz=timezone.utc)
            rates = mt5.copy_rates_range(symbol, timeframe, dt_from, dt_to)
        else:
            rates = mt5.copy_rates_from_pos(
                symbol, timeframe, newest_pos, cfg.initial_bars
            )
        if rates is None or len(rates) == 0:
            return ("historie se nenačetla", 0)

        # Do not send the currently forming candle; can include bar0 after close.
        bars = rates_to_bars(rates, latest_closed + 1)
        if not bars:
            return ("bez nových uzavřených svíček", 0)
        total = 0
        if backfill:
            # Retry acknowledged chunks idempotently if the previous upload stopped.
            oldest = history.get("oldest")
            if oldest and last_time:
                pending = [b for b in bars if b["t"] < oldest or b["t"] >= last_time]
            else:
                pending = bars
        else:
            pending = bars
        for pos in range(0, len(pending), 300):
            chunk = pending[pos:pos + 300]
            post_chunk(key, symbol, timeframe_name, chunk, cfg.delay)
            # Persist only AFTER a successfully acknowledged server response.
            state[state_id] = max(last_time, chunk[-1]["t"])
            save_state(state)
            total += len(chunk)
        if backfill:
            state[history_key] = {
                "target": target, "count": len(bars),
                "oldest": min(history.get("oldest", bars[0]["t"]), bars[0]["t"]),
                "retry_at": int(time.time()) + 7 * 86400,
            }
            save_state(state)
            if len(bars) < target:
                log(f"{symbol} D1: dostupných {len(bars)} z {target}, další kontrola za týden.")
        return ("synchronizováno", total)
    finally:
        if not was_selected:
            mt5.symbol_select(symbol, False)


def run_cycle(mt5, cfg: argparse.Namespace, key: str, state: dict,
              symbols: list[str], timeframes: tuple[str, ...]) -> bool:
    stats = {"ok": 0, "unchanged": 0, "failed": 0, "bars": 0}
    fatal = False
    started = time.monotonic()
    total_tasks = len(symbols) * len(timeframes)
    done = 0
    cycle_id = ""
    if not MARKET_SYNC and cfg.agent_heartbeat and not cfg.job_id:
        # The routine run advertises its existence BEFORE processing candle
        # tasks. A manual browser request can join it without another pass.
        try:
            response = remote_control("cycle-start", key)
            candidate = response.get("cycle", {}).get("id", "")
            if isinstance(candidate, str) and re.fullmatch(r"[a-f0-9]{32}", candidate):
                cycle_id = candidate
                log("Pravidelný MT5 cyklus viditelný na webu; ruční tlačítko se k němu připojí.")
        except (ConnectionError, OSError, ValueError) as error:
            log(f"Web zatím nevidí průběh pravidelného cyklu: {error}")
    for symbol in symbols:
        for tf_name in timeframes:
            done += 1
            try:
                status, count = sync_one(mt5, symbol, tf_name, cfg, key, state)
                if status == "synchronizováno":
                    stats["ok"] += 1
                    stats["bars"] += count
                elif status == "beze změny":
                    stats["unchanged"] += 1
                else:
                    stats["failed"] += 1
                    log(f"[{done}/{total_tasks}] {symbol} {tf_name}: {status}")
            except ConnectionError as error:
                stats["failed"] += 1
                log(f"[{done}/{total_tasks}] {symbol} {tf_name}: CHYBA {error}")
                log("Zastavuji cyklus kvůli problému se serverem/HTTPS.")
                fatal = True
                break
            except Exception as error:
                stats["failed"] += 1
                log(f"[{done}/{total_tasks}] {symbol} {tf_name}: CHYBA {error}")
            if not MARKET_SYNC and (cfg.job_id or cfg.agent_heartbeat) and (done % 50 == 0 or done == total_tasks):
                try:
                    if cycle_id:
                        remote_control("cycle-heartbeat", key, cycle_id,
                                       progress=done, total=total_tasks)
                    elif cfg.job_id:
                        remote_control("heartbeat", key, cfg.job_id,
                                       progress=done, total=total_tasks)
                    else:
                        # Fallback for an older server without cycle commands.
                        remote_control("heartbeat", key, "", progress=done, total=total_tasks)
                except (ConnectionError, OSError) as exc:
                    log(f"Stav synchronizace se nepodařilo nahlásit: {exc}")
            if done % 50 == 0 or done == total_tasks:
                log(f"Průběh {done}/{total_tasks} | přenosy {stats['ok']} | "
                    f"beze změny {stats['unchanged']} | problémy {stats['failed']} | "
                    f"odesláno svíček {stats['bars']:,}")
        if fatal:
            break
    log(f"Cyklus dokončen: {done}/{total_tasks} symbolů/intervalů, "
        f"{stats['bars']:,} svíček, {stats['failed']} problémů. "
        f"Doba {round(time.monotonic() - started)} s.")
    success = not fatal and stats["ok"] + stats["unchanged"] > 0
    if cycle_id:
        try:
            remote_control("cycle-finish", key, cycle_id, success=success,
                           message="Dokončen přenos uzavřených svíček." if success
                           else "Synchronizace skončila chybou.")
        except (ConnectionError, OSError) as error:
            log(f"Dokončení cyklu se nepodařilo potvrdit na webu: {error}")
    if not success:
        log("CYKLUS NEPROSEL: synchronizace není úspěšně potvrzena.")
    return success


def main() -> int:
    cfg = arguments()
    chosen = cfg.timeframes or cfg.timeframe
    timeframes = tuple(dict.fromkeys(x.strip().upper() for x in chosen.split(",") if x.strip()))
    if not timeframes or any(tf not in TIMEFRAMES for tf in timeframes):
        print("CHYBA: neplatný interval. Povoleno např. --timeframes H1,H4,D1,W1.", file=sys.stderr)
        return 2
    if not 1 <= cfg.max_symbols <= 20000 or not 1 <= cfg.initial_bars <= 5000 or not 1 <= cfg.d1_bars <= 5000:
        print("Chyba: --max-symbols 1..20000, --initial-bars a --d1-bars 1..5000.", file=sys.stderr)
        return 2
    if cfg.delay < 0.1 or not 1 <= cfg.interval_minutes <= 1440:
        print("Chyba: --delay nejméně 0.1 s; --interval-minutes 1..1440.", file=sys.stderr)
        return 2
    if cfg.remote_control:
        try:
            response = remote_control(
                cfg.remote_control, get_api_key(cfg.reset_key),
                cfg.job_id, success=cfg.job_success, message=cfg.job_message
            )
            # One concise JSON line: safe to parse from PowerShell.
            print(json.dumps(response, ensure_ascii=False))
            return 0
        except Exception as error:
            log(f"Chyba řízení synchronizace: {error}")
            return 8
    if cfg.check_api:
        try:
            log("Kontroluji HTTPS spojeni na StockTool; bez MT5 a bez odesilani svíček.")
            preflight(get_api_key(cfg.reset_key))
            log("VYSLEDEK: API dostupne a klic spravny.")
            return 0
        except Exception as error:
            log(f"VYSLEDEK: CHYBA spojeni – {error}")
            return 1
    try:
        import MetaTrader5 as mt5
    except ImportError:
        log("CHYBA: chybí knihovna MetaTrader5. Nainstaluj: py -3 -m pip install MetaTrader5")
        return 3
    initialized = mt5.initialize(path=cfg.terminal_path) if cfg.terminal_path else mt5.initialize()
    if not initialized:
        log(f"CHYBA: MT5 není dostupný. Otevři přihlášený terminál. Detail: {mt5.last_error()}")
        return 4
    try:
        symbols = get_symbols(mt5, cfg)
        log(f"Broker: {getattr(mt5.account_info(), 'server', 'nezjištěn')} | "
            f"nalezeno {len(symbols)} symbolů | zdroj: {cfg.universe}")
        if not symbols:
            log("Nenalezeny žádné symboly. Broker může mít jiný název složky akcií; "
                "zkus --universe marketwatch nebo --universe file.")
            return 5
        if cfg.discover:
            log("PŘEHLED SYMBOLŮ (bez stahování a odesílání dat):")
            for symbol in symbols: print(symbol)
            return 0
        log("Casove ramce: " + ", ".join(timeframes))
        key = get_api_key(cfg.reset_key)
        preflight(key)
        state = load_state()
        while True:
            if not run_cycle(mt5, cfg, key, state, symbols, timeframes):
                return 7
            if not cfg.loop:
                return 0
            log(f"Další kontrola nejdříve za {cfg.interval_minutes:g} minut. Ukončení: Ctrl+C.")
            time.sleep(cfg.interval_minutes * 60)
    except KeyboardInterrupt:
        log("Ukončeno uživatelem.")
        return 0
    except Exception as exc:
        log(f"CHYBA: {exc}")
        return 1
    finally:
        mt5.shutdown()


if __name__ == "__main__":
    raise SystemExit(main())
