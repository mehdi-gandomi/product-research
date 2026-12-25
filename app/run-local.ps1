# Sefaresh Yar — one-click local run on Windows (no Docker, no domain needed)
# Usage:  powershell -ExecutionPolicy Bypass -File .\run-local.ps1 [-SkipTest] [-Port 3000]
param([switch]$SkipTest, [int]$Port = 3000)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

# 1) Check Node 22+ (built-in SQLite needs it)
$node = Get-Command node -ErrorAction SilentlyContinue
if (-not $node) {
  Write-Host "Node.js پیدا نشد. از https://nodejs.org نسخهٔ 22 یا بالاتر (LTS) را نصب کن و دوباره اجرا کن." -ForegroundColor Red
  exit 1
}
$ver = (node --version) -replace '^v',''
if ([int]($ver.Split('.')[0]) -lt 22) {
  Write-Host "نسخهٔ Node تو $ver است؛ سفارش‌یار Node 22 یا بالاتر می‌خواهد. از https://nodejs.org به‌روز کن." -ForegroundColor Red
  exit 1
}
Write-Host "Node $ver OK" -ForegroundColor Green

# 2) Load .env if present (bot tokens etc. stay local, never committed)
if (Test-Path .env) {
  Get-Content .env | ForEach-Object {
    if ($_ -match '^\s*([^#=]+)=(.*)$') { Set-Item "env:$($matches[1].Trim())" $matches[2].Trim() }
  }
}

# 3) Tests first (skip with -SkipTest)
if (-not $SkipTest) {
  Write-Host "در حال اجرای تست‌ها..."
  npm test
  if ($LASTEXITCODE -ne 0) { Write-Host "تست‌ها رد شدند؛ سرور بالا نمی‌آید." -ForegroundColor Red; exit 1 }
}

# 4) Pick a free port starting from $Port
function Test-PortFree($p) {
  $l = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $p)
  try { $l.Start(); $l.Stop(); return $true } catch { return $false }
}
while (-not (Test-PortFree $Port)) { $Port++ }

# 5) Start server, wait for health, open browser
$env:PORT = "$Port"; $env:HOST = '127.0.0.1'
if (-not $env:DB_FILE) { $env:DB_FILE = Join-Path $PSScriptRoot 'data\sefareshyar.db' }
Write-Host "سفارش‌یار روی http://localhost:$Port بالا می‌آید... (توقف: Ctrl+C)" -ForegroundColor Cyan
$proc = Start-Process node -ArgumentList 'src/server.js' -PassThru -NoNewWindow
try {
  $ok = $false
  foreach ($i in 1..30) {
    Start-Sleep -Milliseconds 500
    try { if ((Invoke-RestMethod "http://127.0.0.1:$Port/api/health").ok) { $ok = $true; break } } catch {}
  }
  if ($ok) { Start-Process "http://localhost:$Port" }
  else { Write-Host "سرور جواب نداد؛ خروجی بالا را بررسی کن." -ForegroundColor Red }
  Wait-Process $proc.Id
} finally {
  if (-not $proc.HasExited) { Stop-Process $proc.Id -Force }
}
