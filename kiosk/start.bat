@echo off
cd /d "%~dp0"
rem The kiosk uses the XAMPP PHP, because that PHP can talk to the database.
set PHP=C:\xampp\php\php.exe
if not exist "%PHP%" set PHP=php
echo Starting MedScan Kiosk on http://127.0.0.1:8000
echo Close this window to stop the server.
start "" http://127.0.0.1:8000/
"%PHP%" -S 127.0.0.1:8000 -t .
