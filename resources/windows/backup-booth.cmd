@echo off
rem Copies photos, settings, and private files to a new folder with the date, for example on a USB drive.
setlocal
title Photo booth backup
set "SOURCE=C:\Apache24\htdocs"
if not exist "%SOURCE%\index.php" (
    echo The booth was not found in %SOURCE%.
    pause
    exit /b 1
)

set "TARGET=%~1"
if defined TARGET goto check
echo Plug in the USB drive. The backup holds guest photos and passwords, so keep it safe.
echo.
set /p "TARGET=Drive or folder for the backup, for example E:\  "
if not defined TARGET goto invalid
set "TARGET=%TARGET:"=%"
if not defined TARGET goto invalid

:check
rem Accept E, E: and E:\
if "%TARGET:~1%"=="" set "TARGET=%TARGET%:"
if "%TARGET:~-1%"=="\" set "TARGET=%TARGET:~0,-1%"
rem "ver" resets the error level.
ver >nul
pushd "%TARGET%\" 2>nul
if errorlevel 1 goto invalid
popd
rem Phones could open a backup inside the web folder. 18 is the length of SOURCE.
if /i "%TARGET:~0,18%"=="%SOURCE%" goto public

set "STAMP="
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmmss"') do set "STAMP=%%i"
if not defined STAMP goto failed
set "FOLDER=%TARGET%\booth-backup-%STAMP%"

for %%f in (data config private) do (
    if exist "%SOURCE%\%%f\" (
        echo Copying %%f...
        robocopy "%SOURCE%\%%f" "%FOLDER%\%%f" /E /R:2 /W:2 /FFT /NP /NFL /NDL /NJH /NJS
        if errorlevel 8 goto failed
    )
)
rem Written last, so Restore Booth knows that the backup is complete and which version made it.
copy /y "%SOURCE%\package.json" "%FOLDER%\booth-version.json" >nul
if errorlevel 1 goto failed
echo.
echo The backup is finished: %FOLDER%
echo To bring it back, here or on another PC, use "Restore Booth" on the desktop.
echo If you use QR Download: its keys are not in this backup. Keep them in a safe place.
echo Use "Safely remove hardware" before you unplug the drive.
pause
exit /b 0

:invalid
echo This drive or folder does not exist. Nothing was copied.
pause
exit /b 1

:public
echo Choose a folder outside %SOURCE%. Nothing was copied.
pause
exit /b 1

:failed
echo.
echo The backup is NOT complete. Check that the drive has enough space, then try again.
pause
exit /b 1
