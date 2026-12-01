@echo off
REM Runs the Kivy app on your PC against your server (QR scanning/GPS need a phone; a paste dialog replaces the scanner).
setlocal
if "%UNI_SERVER_URL%"=="" set /p UNI_SERVER_URL=Server API URL (https://your-domain.com/api): 
call .venv\Scripts\activate.bat
cd mobile_app
python main.py
endlocal
