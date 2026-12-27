@echo off
rem Starts the booth for guests: full screen, and it prints without a dialog.
rem Close all booth windows first. Chrome reads these options only when it starts.
setlocal
title Starting the photo booth
set "BROWSER=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if not exist "%BROWSER%" set "BROWSER=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"
if not exist "%BROWSER%" set "BROWSER=%LocalAppData%\Google\Chrome\Application\chrome.exe"
set TRIES=0
echo Waiting for the web server...

:wait
"%SystemRoot%\System32\curl.exe" -s -f --noproxy "*" --max-time 5 -o NUL http://localhost/
if not errorlevel 1 goto launch
set /a TRIES+=1
if %TRIES% equ 15 goto warning
:again
timeout /t 2 /nobreak >nul
goto wait

:warning
echo.
echo WARNING: http://localhost does not answer.
echo The web server is probably not running. Open Terminal (Admin) and enter:
echo.
echo     Start-Service Apache2.4
echo.
echo The booth opens by itself as soon as the server answers.
goto again

:launch
rem Edge instead of Chrome: remove "rem" from the next two lines. Edge forgets the camera choice at every start.
rem start "" "%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe" --kiosk http://localhost --edge-kiosk-type=fullscreen --kiosk-printing --no-first-run
rem exit /b 0

if not exist "%BROWSER%" goto nochrome
start "" "%BROWSER%" --kiosk http://localhost --kiosk-printing --user-data-dir="C:\photobooth\chrome" --no-first-run --no-default-browser-check --disable-features=Translate --hide-crash-restore-bubble --disable-pinch --overscroll-history-navigation=0
exit /b 0

:nochrome
echo.
echo Google Chrome is not installed. Get it from https://www.google.com/chrome/
echo To use Microsoft Edge, open this file in Notepad and follow the note above "nochrome".
pause
exit /b 1
