@echo off
REM ============================================================
REM  STOCKWISE - pindah dari MySQL ke PostgreSQL (sekali saja)
REM  Isi dulu PG_USERNAME dan PG_PASSWORD di backend\.env
REM  1. salin data MySQL ke PostgreSQL   2. periksa baris per baris
REM  3. hanya kalau identik: .env dipindah ke PostgreSQL
REM  MySQL tidak diubah (tetap sebagai cadangan / rollback).
REM ============================================================
cd /d "%~dp0backend"
php artisan config:clear >nul
php -d memory_limit=3G artisan stockwise:switch-to-pgsql
if errorlevel 1 (
  echo.
  echo [GAGAL] STOCKWISE tetap memakai MySQL. Lihat pesan di atas.
  pause
  exit /b 1
)
echo.
echo [OK] Restart server STOCKWISE (tutup jendela server lalu jalankan start-server.bat).
pause
