@echo off
cd /d "%~dp0..\xampp"
call apache_start.bat
echo Apache start requested. Open http://localhost/ in your browser.
pause