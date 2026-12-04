@echo off
setlocal EnableExtensions
title StockTool - automaticka aktualizace akcii z MT5
chcp 65001 >nul
echo.
echo =====================================================
echo STOCKTOOL - AUTOMATICKA SYNCHRONIZACE AKCII
echo Synchronizace H1 H4 D1 W1 po prihlaseni do Windows.
echo Jednorazove nastaveni, stavajici sifrovany klic.
echo =====================================================
echo.
set "SETUP=%TEMP%\StockTool_Equity_Install_%RANDOM%.ps1"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference='Stop';Invoke-WebRequest -UseBasicParsing -Uri 'https://raw.githubusercontent.com/littleleg198602/STOCKTOOL/main/scripts/stocktool_mt5_auto_install.ps1' -OutFile '%SETUP%' -TimeoutSec 20"
if errorlevel 1 goto failed
rem GitHub RAW is UTF-8 without BOM. PowerShell 5.1 otherwise garbles Czech text.
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$f='%SETUP%'; $t=[System.IO.File]::ReadAllText($f,[System.Text.Encoding]::UTF8); [System.IO.File]::WriteAllText($f,$t,(New-Object System.Text.UTF8Encoding($true)))"
if errorlevel 1 goto failed
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%SETUP%"
if errorlevel 1 goto failed
del "%SETUP%" >nul 2>&1
echo.
echo HOTOVO. Kontroluj %LOCALAPPDATA%\StockTool\EquitySync\equity-sync.log
pause
exit /b 0
:failed
echo.
echo CHYBA. Zkontroluj vypis vyse, klic nikdy neposilej do chatu.
if exist "%SETUP%" del "%SETUP%" >nul 2>&1
pause
exit /b 1
