@echo off
setlocal
title StockTool - zastavit automatickou synchronizaci akcii
echo.
echo Odstranim automaticke spousteni akcioveho MT5 z Windows.
echo Existujici svicky, MT5 a sifrovany API klic zustanou.
echo.
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference='Stop'; $name='StockTool Equity MT5 AutoSync';$t=Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue; if($null -ne $t){Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue;Unregister-ScheduledTask -TaskName $name -Confirm:$false;Write-Host 'Automaticky sync odebran.'}else{Write-Host 'Automaticka uloha nebyla nalezena.'}"
if errorlevel 1 goto failed
echo.
echo Pokud jsi spustil puvodni rucni synchronizator, zastav ho sam Ctrl+C.
pause
exit /b 0
:failed
echo.
echo Nepodarilo se odebrat naplanovanou ulohu. Zkontroluj prava Windows.
pause
exit /b 1
