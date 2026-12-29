@echo off
rem Brings back settings and photos from a backup. The ones of this PC are kept in C:\photobooth\backup.
rem Windows reads this file while it runs, and an update replaces it. The brackets make Windows read all of it first.
(
    title Photo booth restore
    cd /d "%SystemRoot%"
    if not exist "%~dp0setup-sulyaptala.ps1" (
        echo setup-sulyaptala.ps1 is missing next to this file.
        pause
        exit /b 1
    )
    echo Do this only while no guests are here. The booth stops for some minutes.
    echo.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-sulyaptala.ps1" -Task Restore %*
    if errorlevel 1 (
        echo.
        echo The restore did not finish. Read the message above or in the other window.
        pause
        exit /b 1
    )
    exit /b 0
)
