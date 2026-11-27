@echo off
setlocal
set "BACKUP_DIR=C:\Users\hp\Downloads\International_Trend_Unisex_Phase1\INTERNATIONAL-TREND-UNISEX\storage\backups"
if not exist "%BACKUP_DIR%" mkdir "%BACKUP_DIR%"
set "STAMP=%DATE:~10,4%%DATE:~4,2%%DATE:~7,2%-%TIME:~0,2%%TIME:~3,2%%TIME:~6,2%"
set "STAMP=%STAMP: =0%"
"C:\xampp\mysql\bin\mysqldump.exe" --protocol=TCP --host=127.0.0.1 --port=3306 --user=root --single-transaction --routines --triggers international_trend_unisex > "%BACKUP_DIR%\database-%STAMP%.sql"
exit /b %errorlevel%
