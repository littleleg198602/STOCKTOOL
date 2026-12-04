# Installs StockTool Equity MT5 background sync without administrator rights.
# Run under the same Windows account that originally stored the DPAPI key.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$taskName = 'StockTool Equity MT5 AutoSync'
$work = Join-Path $env:LOCALAPPDATA 'StockTool\EquitySync'
$private = Join-Path $env:USERPROFILE '.stocktool'
$agent = Join-Path $work 'stocktool_mt5_auto_agent.ps1'
$secret = Join-Path $private 'api_key.dpapi'
$terminalConfig = Join-Path $private 'equity_terminal_path.txt'
$uri = 'https://raw.githubusercontent.com/littleleg198602/STOCKTOOL/main/scripts/stocktool_mt5_auto_agent.ps1?version=equity-v06'

Write-Host ''
Write-Host 'STOCKTOOL / AUTOMATICKÁ SYNCHRONIZACE AKCIÍ' -ForegroundColor Cyan
Write-Host 'H1, H4, D1, W1 / akciový MT5 / každých cca 15 minut' -ForegroundColor White
Write-Host ''
if (-not (Test-Path -LiteralPath $secret)) {
    throw 'Chybí šifrovaný StockTool API klíč v tomto Windows účtu. Nejprve spusť původní synchronizátor StockTool-MT5-MULTI-TF.bat a nastav klíč jednou.'
}
# PowerShell 5.1 strips nested quotation marks from py -c arguments.
# Import-only validation avoids the broken print("...") command that caused
# SyntaxError: '(' was never closed on Windows.
if (-not (Get-Command py -ErrorAction SilentlyContinue)) {
    throw 'Není dostupný Python launcher py. Zkontroluj instalaci Pythonu.'
}
& py -3 -c 'import MetaTrader5; import truststore'
if ($LASTEXITCODE -ne 0) {
    throw 'Python nemůže načíst knihovny MetaTrader5 a truststore. Spusť původní StockTool-MT5-MULTI-TF.bat pro jejich instalaci.'
}
Write-Host 'Python a knihovny MetaTrader5 / truststore: OK' -ForegroundColor Green
New-Item -ItemType Directory -Force -Path $work | Out-Null
Write-Host 'Vyber správný MT5 pro AKCIE. Pokud je na PC více MT5, zadej plnou cestu k terminal64.exe.' -ForegroundColor Yellow
$existing = ''
if (Test-Path -LiteralPath $terminalConfig) {
    $existing = [string](Get-Content -LiteralPath $terminalConfig -TotalCount 1)
    Write-Host ('Předchozí nastavení: ' + $existing)
}
$entered = Read-Host 'Cesta k AKCIOVÉMU terminal64.exe (Enter = ponechat původní / použít výchozí MT5)'
if ($entered.Trim()) {
    $candidate = $entered.Trim().Trim('"')
    if (-not (Test-Path -LiteralPath $candidate) -or
        [IO.Path]::GetFileName($candidate).ToLowerInvariant() -ne 'terminal64.exe') {
        throw 'Cesta není platný soubor terminal64.exe. Instalace se nepovedla.'
    }
    New-Item -ItemType Directory -Force -Path $private | Out-Null
    Set-Content -LiteralPath $terminalConfig -Value $candidate -Encoding UTF8
    Write-Host 'Akciový MT5 terminál uložen. Nejde o heslo.'
} elseif ($existing) {
    Write-Host 'Zachovávám dříve vybraný akciový MT5.'
} else {
    Write-Host 'Použiji výchozí aktuálně dostupný MT5 terminál.'
}

# Upgrade an existing task explicitly: its old PowerShell process otherwise
# keeps polling with the previous logic even after the file is replaced.
$oldTask=Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
if($null -ne $oldTask -and $oldTask.State -eq 'Running'){
    Write-Host 'Zastavuji původní synchronizátor kvůli instalaci nové verze.' -ForegroundColor Yellow
    Stop-ScheduledTask -TaskName $taskName -ErrorAction Stop
    Start-Sleep -Seconds 3
}
Invoke-WebRequest -UseBasicParsing -Uri $uri -OutFile $agent -TimeoutSec 20
if ((Get-Item -LiteralPath $agent).Length -lt 1000) {
    throw 'Stažený agent je neúplný; úloha nebyla vytvořena.'
}
# Scheduled Task launches Windows PowerShell 5.1: its UTF-8 scripts require
# a BOM for Czech text to remain readable.
$agentText=[System.IO.File]::ReadAllText($agent,[System.Text.Encoding]::UTF8)
[System.IO.File]::WriteAllText($agent,$agentText,(New-Object System.Text.UTF8Encoding($true)))
$account = [Security.Principal.WindowsIdentity]::GetCurrent().Name
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoLogo -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "{0}"' -f $agent)
$trigger = New-ScheduledTaskTrigger -AtLogOn -User $account
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId $account -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
Start-ScheduledTask -TaskName $taskName
Write-Host ''
Write-Host 'Úloha StockTool Equity MT5 AutoSync byla vytvořena a spuštěna.' -ForegroundColor Green
Write-Host 'Při příštím přihlášení do Windows se spustí znovu.' -ForegroundColor Green
Write-Host ('Log: ' + (Join-Path $work 'equity-sync.log'))
Write-Host 'Nech přihlášený Windows účet a svůj akciový MT5 zapnutý. Když je PC vypnuté, nemůže sync běžet.'
Write-Host 'Původní ručně spuštěný synchronizátor teď vypni (Ctrl+C), aby neběžely dvě kopie.'
