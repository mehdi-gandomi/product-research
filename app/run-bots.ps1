# Sefaresh Yar — local Telegram/Bale bot polling on Windows (no webhook, no domain)
# Tokens are read from .env next to this script; never paste them in chat.
# Usage:  powershell -ExecutionPolicy Bypass -File .\run-bots.ps1
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
if (Test-Path .env) {
  Get-Content .env | ForEach-Object {
    if ($_ -match '^\s*([^#=]+)=(.*)$') { Set-Item "env:$($matches[1].Trim())" $matches[2].Trim() }
  }
}
if (-not $env:TELEGRAM_BOT_TOKEN -and -not $env:BALE_BOT_TOKEN) {
  Write-Host "توکنی در .env نیست. TELEGRAM_BOT_TOKEN یا BALE_BOT_TOKEN را فقط در فایل .env بگذار." -ForegroundColor Red
  exit 1
}
Write-Host "پولینگ ربات شروع شد (بدون وبهوک و دامنه). توقف: Ctrl+C" -ForegroundColor Cyan
Write-Host "نکته: اگر قبلاً وبهوک ثبت کرده‌ای، اول حذفش کن وگرنه پولینگ آپدیت نمی‌گیرد (راهنما: docs/local-run.md)."
npm run bots
