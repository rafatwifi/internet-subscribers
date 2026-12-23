@echo off
cd /d "%~dp0"
echo Installing Electron deps...
call npm install
if errorlevel 1 exit /b 1
echo Building Windows installer...
call npm run dist
if errorlevel 1 exit /b 1
echo.
echo Done. Check desktop\dist\
pause
