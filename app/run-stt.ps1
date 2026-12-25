# TinyASR/Shenava local STT for Sefaresh Yar (Windows, CPU, no API key)
# Downloads the sherpa-onnx int8 model once (~67 MB), installs sherpa-onnx,
# then starts tools/stt-server.py on http://127.0.0.1:8765
# In the panel: Settings -> LLM/STT -> provider "TinyASR local" -> test.
$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot
$modelDir = Join-Path $PSScriptRoot "models\stt"
New-Item -ItemType Directory -Force $modelDir | Out-Null
$base = "https://huggingface.co/Reza2kn/Shenava-Rizeh-v1.6-sherpa-onnx/resolve/main"
foreach ($f in @("encoder.int8.onnx","decoder.int8.onnx","joiner.int8.onnx","tokens.txt")) {
  $dest = Join-Path $modelDir $f
  if (-not (Test-Path $dest)) { Write-Host "Downloading $f ..."; Invoke-WebRequest "$base/$f" -OutFile $dest }
}
python -m pip install --quiet sherpa-onnx soundfile
Write-Host "Starting TinyASR STT server on http://127.0.0.1:8765 (Ctrl+C to stop)"
python tools\stt-server.py
