@echo off
rem Double-click to open PokeScan to the phone. See phone-tunnel.ps1.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0phone-tunnel.ps1" %*
pause
