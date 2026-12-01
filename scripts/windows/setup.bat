@echo off
REM Local development helper (Windows): creates a Python venv and installs desktop dependencies for running the app UI and tests.
setlocal
where py >nul 2>nul || (echo Install Python 3.11 from python.org first. & exit /b 1)
if not exist .venv (py -3.11 -m venv .venv || py -3 -m venv .venv)
call .venv\Scripts\activate.bat
python -m pip install --upgrade pip
pip install -r mobile_app\requirements-dev.txt
echo.
echo Done. Run the mobile app on desktop (for UI testing):  scripts\windows\run_desktop_app.bat
endlocal
