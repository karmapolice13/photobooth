@echo off
rem Goes back to the version before the last update. Photos, settings, and private files stay.
rem Windows reads this file while it runs, and an update replaces it. The brackets make Windows read all of it first.
(
    title Photo booth: previous version
    cd /d "%SystemRoot%"
    if not exist "%~dp0setup-sulyaptala.ps1" (
        echo setup-sulyaptala.ps1 is missing next to this file.
        pause
        exit /b 1
    )
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-sulyaptala.ps1" -Task Back %*
    if errorlevel 1 (
        echo.
        echo Going back did not finish. Read the message above or in the other window.
        pause
        exit /b 1
    )
    exit /b 0
)
