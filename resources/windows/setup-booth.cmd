@echo off
rem Opens the booth for the owner: admin panel, camera test, and start page in a normal window.
rem It uses the same Chrome profile as start-booth.cmd, so the camera and print choices apply to both.
setlocal
set "BROWSER=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if not exist "%BROWSER%" set "BROWSER=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"
if not exist "%BROWSER%" set "BROWSER=%LocalAppData%\Google\Chrome\Application\chrome.exe"

rem Edge instead of Chrome: remove "rem" from the next two lines.
rem start "" "%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe" --no-first-run --new-window http://localhost/admin http://localhost/test/preview.php http://localhost/
rem exit /b 0

if not exist "%BROWSER%" goto nochrome
start "" "%BROWSER%" --user-data-dir="C:\photobooth\chrome" --no-first-run --no-default-browser-check --new-window http://localhost/admin http://localhost/test/preview.php http://localhost/
exit /b 0

:nochrome
echo Google Chrome is not installed. Get it from https://www.google.com/chrome/
pause
exit /b 1
