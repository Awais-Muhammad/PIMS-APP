@echo off
setlocal
call .venv\Scripts\activate.bat
cd mobile_app
python -m unittest tests.test_core tests.test_ui_smoke -v
endlocal
