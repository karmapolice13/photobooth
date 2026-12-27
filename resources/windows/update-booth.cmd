@echo off
rem Installs a new photobooth.zip from Downloads. Photos, settings, and private files stay.
title Photo booth update
if not exist "%~dp0setup-sulyaptala.ps1" (
    echo setup-sulyaptala.ps1 is missing next to this file.
    pause
    exit /b 1
)
echo Close the photo booth before you continue. Guests cannot use it during the update.
pause
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-sulyaptala.ps1" -Task Update %*
if errorlevel 1 (
    echo.
    echo The update did not finish. Read the message above or in the other window.
    pause
    exit /b 1
)
