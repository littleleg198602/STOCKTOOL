# StockTool Equity MT5 background agent - Windows PowerShell 5.1 compatible.
# Runs only under the signed-in Windows user, using existing DPAPI credentials.
# No API key, password or MT5 account credentials are saved by this script.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$work = Join-Path $env:LOCALAPPDATA 'StockTool\EquitySync'
$private = Join-Path $env:USERPROFILE '.stocktool'
$syncPath = Join-Path $work 'stocktool_mt5_sync.py'
$logPath = Join-Path $work 'equity-sync.log'
$archive = Join-Path $work 'equity-sync.old.log'
$keyPath = Join-Path $private 'api_key.dpapi'
$terminalPathFile = Join-Path $private 'equity_terminal_path.txt'
$rawScript = 'https://raw.githubusercontent.com/littleleg198602/STOCKTOOL/main/scripts/stocktool_mt5_sync.py'
$mutex = New-Object System.Threading.Mutex($false, 'Local\StockTool_Equity_AutoSync_Watchdog')
$acquired = $false

function Write-AgentLog([string]$line) {
    try {
        if ((Test-Path -LiteralPath $logPath) -and (Get-Item -LiteralPath $logPath).Length -gt 2097152) {
            Move-Item -Force -LiteralPath $logPath -Destination $archive
        }
        $stamp = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
        Add-Content -LiteralPath $logPath -Encoding UTF8 -Value ("{0} {1}" -f $stamp,$line)
    } catch { }
}
try {
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    $acquired = $mutex.WaitOne(0)
    if (-not $acquired) {
        Write-AgentLog 'Další agent už běží. Duplicitní synchronizaci nespouštím.'
        exit 0
    }
    Write-AgentLog 'Agent spuštěn. Synchronizace akcií H1 H4 D1 W1.'
    while ($true) {
        $delay = 300
        try {
            if (-not (Test-Path -LiteralPath $keyPath)) {
                Write-AgentLog 'CHYBÍ ŠIFROVANÝ API KLÍČ: nejprve spusť existující MT5 sync jednou ve stejném Windows účtu.'
            } else {
                try {
                    $downloaded = Join-Path $work 'stocktool_mt5_sync.tmp'
                    Invoke-WebRequest -UseBasicParsing -Uri $rawScript -OutFile $downloaded -TimeoutSec 15
                    if ((Get-Item -LiteralPath $downloaded).Length -gt 1000) {
                        Move-Item -LiteralPath $downloaded -Destination $syncPath -Force
                    } else { throw 'Stažený konektor je neplatně krátký.' }
                } catch {
                    Write-AgentLog ("GitHub dočasně nedostupný: " + $_.Exception.Message + '. Použiji předchozí ověřený soubor, pokud existuje.')
                }
                if (Test-Path -LiteralPath $syncPath) {
                    $args = @('-3',$syncPath,'--once','--universe','stocks','--max-symbols','700',
                              '--timeframes','H1,H4,D1,W1','--initial-bars','300','--delay','0.3')
                    if (Test-Path -LiteralPath $terminalPathFile) {
                        $terminalPath = ((Get-Content -LiteralPath $terminalPathFile -TotalCount 1) -as [string]).Trim().Trim('"')
                        if ($terminalPath -and (Test-Path -LiteralPath $terminalPath) -and
                            [IO.Path]::GetFileName($terminalPath).ToLowerInvariant() -eq 'terminal64.exe') {
                            $args += @('--terminal-path',$terminalPath)
                        } else {
                            Write-AgentLog 'CHYBNÁ CESTA k akciovému MT5. Oprav equity_terminal_path.txt.'
                            Start-Sleep -Seconds 300
                            continue
                        }
                    }
                    Write-AgentLog 'Spouštím synchronizační cyklus…'
                    $exitCode = 1
                    try {
                        & py @args 2>&1 | ForEach-Object { Write-AgentLog ([string]$_) }
                        $exitCode = $LASTEXITCODE
                    } catch { Write-AgentLog ("Výjimka procesu: " + $_.Exception.Message) }
                    if ($exitCode -eq 0) {
                        Write-AgentLog 'Cyklus dokončen bez fatální chyby. Další kontrola nejdříve za 15 minut.'
                        $delay = 900
                    } else {
                        Write-AgentLog ("Synchronizace skončila s kódem " + $exitCode + '. Opakuji za 5 minut.')
                    }
                } else {
                    Write-AgentLog 'Nenalezen Python konektor: nelze se připojit ani stáhnout aktuální skript.'
                }
            }
        } catch {
            Write-AgentLog ("CHYBA AGENTA: " + $_.Exception.Message)
        }
        Start-Sleep -Seconds $delay
    }
} finally {
    if ($acquired) {
        try { $mutex.ReleaseMutex() } catch { }
    }
    $mutex.Dispose()
}
