@echo off
setlocal EnableExtensions
cd /d "%~dp0"

title Easy Stock POS - Update Dashboard

set "PHP="
if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP if exist "%~dp0..\php\php.exe" set "PHP=%~dp0..\php\php.exe"
if not defined PHP (
    for /f "delims=" %%P in ('where php 2^>nul') do (
        if not defined PHP set "PHP=%%P"
    )
)

if not defined PHP (
    echo.
    echo Could not find PHP. Install XAMPP or add php.exe to PATH.
    echo Expected: C:\xampp\php\php.exe
    echo.
    pause
    exit /b 1
)

"%PHP%" "%~dp0app_updater_cli.php" --menu
set "ERR=%ERRORLEVEL%"
echo.
if not "%ERR%"=="0" (
    echo Dashboard exited with error %ERR%.
)
pause
exit /b %ERR%
