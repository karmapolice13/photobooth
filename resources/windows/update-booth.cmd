@echo off
rem Looks for a new version of the booth and installs it. Photos, settings, and private files stay.
rem Windows reads this file while it runs, and an update replaces it. The brackets make Windows read all of it first.
(
    title Photo booth update
    cd /d "%SystemRoot%"
    if not exist "%~dp0setup-sulyaptala.ps1" (
        echo setup-sulyaptala.ps1 is missing next to this file.
        pause
        exit /b 1
    )
    echo Do this only while no guests are here. The booth stops for some minutes.
    echo.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-sulyaptala.ps1" -Task Update %*
    if errorlevel 1 (
        echo.
        echo The update did not finish. Read the message above or in the other window.
        pause
        exit /b 1
    )
    exit /b 0
)
