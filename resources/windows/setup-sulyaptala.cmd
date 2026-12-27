@echo off
rem Double-click this file to install the booth. It starts setup-sulyaptala.ps1.
title Photo booth setup
if not exist "%~dp0setup-sulyaptala.ps1" (
    echo setup-sulyaptala.ps1 is missing next to this file.
    echo If you opened a ZIP, right-click the ZIP, choose "Extract All", and start this file from the new folder.
    pause
    exit /b 1
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-sulyaptala.ps1" %*
if errorlevel 1 (
    echo.
    echo The setup did not finish. Read the message above or in the other window.
    pause
    exit /b 1
)
