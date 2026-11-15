@echo off
setlocal
title PAN4A - Avvio Servizi

cd /d "%~dp0"

echo.
echo [PAN4A] Avvio servizi in finestre separate...
echo.

start "PAN4A Backend" cmd /k "cd /d %~dp0 && php -d upload_max_filesize=20M -d post_max_size=25M artisan serve"
start "PAN4A Queue Worker" cmd /k "cd /d %~dp0 && php artisan queue:work"
start "PAN4A Frontend Vite" cmd /k "cd /d %~dp0 && npm run dev"

echo [PAN4A] Servizi avviati.
echo - Backend: http://127.0.0.1:8000
echo - Frontend (Vite): http://127.0.0.1:5173
echo.
echo Premi un tasto per chiudere questa finestra.
pause >nul
