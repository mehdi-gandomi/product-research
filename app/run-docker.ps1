# Sefaresh Yar — local Docker run on Windows (panel + optional bot polling)
# Usage:  powershell -ExecutionPolicy Bypass -File .\run-docker.ps1 [-Bots] [-Dev] [-Down]
#   -Dev   bind-mount source (docker-compose.dev.yml): code edits apply
#          without rebuilding the image; data stays in sefareshyar-data volume.
param([switch]$Bots, [switch]$Dev, [switch]$Down)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
  Write-Host "Docker پیدا نشد. Docker Desktop را نصب و اجراش کن، بعد دوباره تلاش کن." -ForegroundColor Red
  exit 1
}
$composeFiles = @('-f', 'docker-compose.yml')
if ($Dev) { $composeFiles += @('-f', 'docker-compose.dev.yml') }
if ($Down) { docker compose @composeFiles --profile bots down; exit $LASTEXITCODE }
if (-not (Test-Path .env)) {
  Copy-Item .env.example .env
  Write-Host ".env از روی .env.example ساخته شد؛ اگر ربات می‌خواهی توکن‌ها را فقط داخل همین فایل بگذار (نه در چت)."
}
$port = if ($env:PORT) { $env:PORT } else { 3000 }
if ($Bots) { docker compose @composeFiles --profile bots up --build -d }
else { docker compose @composeFiles up --build -d }
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
Write-Host "سفارش‌یار: http://localhost:$port  (داده در volume به نام sefareshyar-data می‌ماند)" -ForegroundColor Green
Write-Host "توقف: .\run-docker.ps1 -Down   |   لاگ: docker compose logs -f"
Start-Process "http://localhost:$port"
