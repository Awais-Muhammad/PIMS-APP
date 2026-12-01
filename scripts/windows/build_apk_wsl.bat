@echo off
REM Builds the APK locally inside WSL2 (Ubuntu). First time takes 30-60 min and ~10 GB. GitHub Actions is the easier route (docs\APK_BUILD.md).
REM Usage: scripts\windows\build_apk_wsl.bat debug   |   release 1.0.1 2 https://your-domain.com/api
setlocal
where wsl >nul 2>nul || (echo WSL is not installed. Run "wsl --install -d Ubuntu" in an Administrator PowerShell, reboot, then retry. & exit /b 1)
wsl bash -lc "cd \"$(wslpath '%CD%')\" && bash scripts/build_apk_local.sh %*"
endlocal
