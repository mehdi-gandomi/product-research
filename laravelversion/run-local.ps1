$ErrorActionPreference = 'Stop'
$php = (Get-Command php.exe).Source
$artisan = Join-Path $PSScriptRoot 'artisan'
$services = [ordered]@{
    web = 'serve --host=127.0.0.1 --port=8050'
    queue = 'queue:work --tries=3 --sleep=5'
    schedule = 'schedule:work'
}
foreach ($name in $services.Keys) {
    $pidFile = Join-Path $PSScriptRoot "storage\framework\shop-$name.pid"
    if (Test-Path -LiteralPath $pidFile) {
        $savedId = [int](Get-Content -LiteralPath $pidFile -Raw)
        $running = Get-CimInstance Win32_Process -Filter "ProcessId=$savedId"
        if ($running.CommandLine -and $running.CommandLine.Contains($artisan) -and $running.CommandLine.Contains($services[$name])) {
            continue
        }
    }
    if ($name -eq 'web' -and (Get-NetTCPConnection -LocalPort 8050 -State Listen -ErrorAction SilentlyContinue)) {
        throw 'Port 8050 is already in use.'
    }
    $arguments = @(('"' + $artisan + '"'), $services[$name])
    $process = Start-Process -FilePath $php -ArgumentList $arguments -WorkingDirectory $PSScriptRoot -WindowStyle Hidden -PassThru
    Set-Content -LiteralPath $pidFile -Value $process.Id
}
foreach ($attempt in 1..20) {
    try {
        $page = Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:8050/admin/login' -TimeoutSec 5
        if ($page.StatusCode -eq 200) {
            Write-Output 'http://127.0.0.1:8050/admin'
            return
        }
    } catch {
        Start-Sleep -Seconds 1
    }
}
throw 'Laravel did not respond. Check storage/logs.'
