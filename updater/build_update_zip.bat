@echo off
setlocal EnableExtensions
cd /d "%~dp0"

title Easy Stock POS - Build and Upload Update

echo Building POS update package and uploading to GitHub...
echo.

set "PHP="
if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP if exist "%~dp0..\..\php\php.exe" set "PHP=%~dp0..\..\php\php.exe"
if not defined PHP if exist "%~dp0..\php\php.exe" set "PHP=%~dp0..\php\php.exe"
if not defined PHP (
    for /f "delims=" %%P in ('where php 2^>nul') do (
        if not defined PHP set "PHP=%%P"
    )
)

if not defined PHP (
    echo.
    echo Could not find PHP. Expected: C:\xampp\php\php.exe
    echo.
    pause
    exit /b 1
)

REM Optional: build_update_zip.bat v1.2.3
REM Default tag when omitted: vYYYY.MM.DD
set "TAG_ARG="
if not "%~1"=="" set "TAG_ARG=--tag=%~1"

"%PHP%" "%~dp0app_updater_cli.php" build-upload %TAG_ARG%
set "ERR=%ERRORLEVEL%"

echo.
if not "%ERR%"=="0" (
    echo Build/upload failed with error %ERR%.
    echo Make sure a GitHub token is set ^(updater_dashboard.bat option 2^).
    pause
    exit /b %ERR%
)

echo Done.
pause
exit /b 0
