@echo off
rem Changes between the two saved printers: one cuts the paper into two strips, the other one does not cut it.
rem Windows reads this file while it runs, and an update replaces it. The brackets make Windows read all of it first.
(
    title Photo booth paper
    cd /d "%SystemRoot%"
    if not exist "%~dp0switch-paper.ps1" (
        echo switch-paper.ps1 is missing next to this file.
        pause
        exit /b 1
    )
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0switch-paper.ps1" %*
    if errorlevel 1 (
        echo.
        echo The paper was not changed. Read the message above.
        pause
        exit /b 1
    )
    exit /b 0
)
