@echo off
setlocal
cd /d "C:\Users\hp\Downloads\International_Trend_Unisex_Phase1\INTERNATIONAL-TREND-UNISEX"
"C:\xampp\php\php.exe" "C:\Users\hp\Downloads\International_Trend_Unisex_Phase1\INTERNATIONAL-TREND-UNISEX\scripts\process_receipt_email_outbox.php"
exit /b %errorlevel%
