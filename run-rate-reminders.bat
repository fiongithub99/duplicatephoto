@echo off
setlocal

cd /d "C:\Users\fion\Documents\New project"

if not exist "logs" mkdir "logs"

php rate-reminder-cron.php >> "logs\rate-reminder-cron.log" 2>>&1
