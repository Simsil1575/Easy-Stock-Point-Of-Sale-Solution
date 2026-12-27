@echo off
setlocal
set "ROOT=%~dp0.."
set "XAMPP=%ROOT%\xampp"
set "URL=http://localhost/"

call "%XAMPP%\apache_start.bat" >nul 2>&1
timeout /t 3 /nobreak >nul

set "CHROME=%ROOT%\browser\chrome.exe"
if exist "%CHROME%" (
    start "" "%CHROME%" --app=%URL% --kiosk --user-data-dir="%ROOT%\browser-profile" --no-first-run --disable-session-crashed-bubble
) else (
    start "" %URL%
)
endlocal