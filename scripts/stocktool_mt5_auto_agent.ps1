# StockTool Equity MT5 background agent / browser-triggered manual refresh.
# Runs only under the signed-in Windows account (DPAPI key stays on this PC).
# No remote shell execution: only a fixed --once stocks H1,H4,D1,W1 operation.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$work = Join-Path $env:LOCALAPPDATA 'StockTool\EquitySync'
$private = Join-Path $env:USERPROFILE '.stocktool'
$syncPath = Join-Path $work 'stocktool_mt5_sync.py'
$logPath = Join-Path $work 'equity-sync.log'
$archive = Join-Path $work 'equity-sync.old.log'
$keyPath = Join-Path $private 'api_key.dpapi'
$terminalPathFile = Join-Path $private 'equity_terminal_path.txt'
$rawScript = 'https://raw.githubusercontent.com/littleleg198602/STOCKTOOL/main/scripts/stocktool_mt5_sync.py?version=equity-v06'
$mutex = New-Object -TypeName System.Threading.Mutex -ArgumentList @($false, 'Local\StockTool_Equity_AutoSync_Watchdog')
$acquired = $false
$nextRegular = Get-Date
$nextDownload = Get-Date

function Write-AgentLog([string]$line) {
    try {
        if ((Test-Path -LiteralPath $logPath) -and (Get-Item -LiteralPath $logPath).Length -gt 2097152) {
            Move-Item -Force -LiteralPath $logPath -Destination $archive
        }
        Add-Content -LiteralPath $logPath -Encoding UTF8 -Value ("{0} {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'),$line)
    } catch { }
}
function Update-Connector {
    try {
        $downloaded = Join-Path $work 'stocktool_mt5_sync.tmp'
        Invoke-WebRequest -UseBasicParsing -Uri $rawScript -OutFile $downloaded -TimeoutSec 20
        if ((Get-Item -LiteralPath $downloaded).Length -lt 1000) {
            throw 'Stažený synchronizátor není kompletní.'
        }
        Move-Item -LiteralPath $downloaded -Destination $syncPath -Force
    } catch {
        Write-AgentLog ("GitHub nedostupný: "+$_.Exception.Message+". Použiji již stažený konektor.")
    }
}
function Invoke-Control([string]$operation,[string]$jobId="",[bool]$ok=$false,[string]$info="") {
    $pyArgs=@('-3',$syncPath,'--remote-control',$operation)
    if($jobId){$pyArgs+=@('--job-id',$jobId)}
    if($operation -eq 'finish'){
        if($ok){$pyArgs+='--job-success'}
        $pyArgs+=@('--job-message',$info)
    }
    $output = & py @pyArgs 2>&1
    if($LASTEXITCODE -ne 0){
        $text=(@($output) | Out-String).Trim()
        throw ('Komunikační API neodpovídá: '+$text.Substring(0,[Math]::Min(250,$text.Length)))
    }
    $json=(@($output) | Out-String).Trim() | ConvertFrom-Json
    if(-not $json.ok){throw 'Synchronizační API nepotvrdilo požadavek.'}
    return $json
}
function Invoke-EquitySync([string]$jobId="") {
    $argsPy=@('-3',$syncPath,'--once','--universe','stocks','--max-symbols','700',
      '--timeframes','H1,H4,D1,W1','--initial-bars','300','--delay','0.3','--agent-heartbeat')
    if(Test-Path -LiteralPath $terminalPathFile){
        $path=((Get-Content -LiteralPath $terminalPathFile -TotalCount 1) -as [string]).Trim([char]0xFEFF).Trim().Trim('"')
        if(-not $path -or -not (Test-Path -LiteralPath $path) -or
           [IO.Path]::GetFileName($path).ToLowerInvariant() -ne 'terminal64.exe'){
            Write-AgentLog 'CHYBNÁ CESTA k akciovému MT5 v equity_terminal_path.txt.'
            return $false
        }
        $argsPy+=@('--terminal-path',$path)
    }
    if($jobId){$argsPy+=@('--job-id',$jobId)}
    Write-AgentLog ('Začínám '+$(if($jobId){'ruční aktualizaci z webu.'}else{'pravidelnou kontrolu MT5.'}))
    $code=1
    try {
        & py @argsPy 2>&1 | ForEach-Object { Write-AgentLog ([string]$_) }
        $code=$LASTEXITCODE
    } catch { Write-AgentLog ('Chyba spuštění: '+$_.Exception.Message) }
    if($code -eq 0){
        Write-AgentLog 'Cyklus dokončen bez fatální chyby.'
        return $true
    }
    Write-AgentLog ('Cyklus selhal, návratový kód '+$code+'.')
    return $false
}
try {
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    $acquired = $mutex.WaitOne(0)
    if(-not $acquired){Write-AgentLog 'Synchronizátor už běží; druhou kopii nespouštím.';exit 0}
    Write-AgentLog 'Start Equity MT5 agenta: automatický cyklus a ruční aktualizace z webu.'
    while($true){
        try {
            if(-not (Test-Path -LiteralPath $keyPath)){
                Write-AgentLog 'Chybí šifrovaný klíč DPAPI. Nejprve spusť synchronizátor pod tímto Windows účtem.'
                Start-Sleep -Seconds 90
                continue
            }
            if((Get-Date) -ge $nextDownload){
                Update-Connector
                $nextDownload=(Get-Date).AddHours(6)
            }
            if(-not (Test-Path -LiteralPath $syncPath)){
                Write-AgentLog 'Synchronizátor se zatím nepodařilo stáhnout.'
                Start-Sleep -Seconds 90;continue
            }
            $command=$null
            try{$command=Invoke-Control -operation 'poll'}
            catch{Write-AgentLog ('Nelze ověřit požadavky z webu: '+$_.Exception.Message)}
            if($null -ne $command -and $command.claimed -eq $true -and
               $command.job -and $command.job.id -match '^[a-f0-9]{32}$'){
                $jobId=[string]$command.job.id
                $ok=Invoke-EquitySync -jobId $jobId
                $result=if($ok){'Kontrola MT5 dokončena. Nové uzavřené svíčky byly přeneseny, pokud byly k dispozici.'}
                        else{'Aktualizace MT5 selhala. Zkontroluj log PC synchronizátoru.'}
                try{[void](Invoke-Control -operation 'finish' -jobId $jobId -ok $ok -info $result)}
                catch{Write-AgentLog ('Nepodařilo se potvrdit ruční aktualizaci: '+$_.Exception.Message)}
                $nextRegular=(Get-Date).AddMinutes($(if($ok){15}else{5}))
            }elseif((Get-Date) -ge $nextRegular){
                $ok=Invoke-EquitySync
                $nextRegular=(Get-Date).AddMinutes($(if($ok){15}else{5}))
            }
        } catch {Write-AgentLog ('CHYBA AGENTA: '+$_.Exception.Message)}
        Start-Sleep -Seconds 20
    }
}finally{
    if($acquired){try{$mutex.ReleaseMutex()}catch{}}
    $mutex.Dispose()
}
