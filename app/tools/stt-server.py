#!/usr/bin/env python3
"""Local TinyASR/Shenava STT server for Sefaresh Yar (no API key, CPU only).

Uses the sherpa-onnx int8 export of Reza2kn/Shenava-Rizeh-v1.6 (a fine-tune of
dkaraush/tinyasr en-fa). Model files live in ./models/stt/ (see run-stt.ps1).
Endpoints: GET /health, POST /transcribe {audioBase64, mime} -> {text}
Accepts wav/ogg/mp3 (converted to 16kHz mono wav via ffmpeg if needed).
"""
import base64, io, json, os, subprocess, tempfile
from http.server import BaseHTTPRequestHandler, HTTPServer

MODEL_DIR = os.environ.get("STT_MODEL_DIR", os.path.join(os.path.dirname(__file__), "..", "models", "stt"))
PORT = int(os.environ.get("STT_PORT", "8765"))

import sherpa_onnx
import soundfile as sf

recognizer = sherpa_onnx.OfflineRecognizer.from_transducer(
    encoder=os.path.join(MODEL_DIR, "encoder.int8.onnx"),
    decoder=os.path.join(MODEL_DIR, "decoder.int8.onnx"),
    joiner=os.path.join(MODEL_DIR, "joiner.int8.onnx"),
    tokens=os.path.join(MODEL_DIR, "tokens.txt"),
    num_threads=int(os.environ.get("STT_THREADS", "2")),
    provider="cpu",
)

def transcribe(raw: bytes, mime: str) -> str:
    try:
        audio, sr = sf.read(io.BytesIO(raw), dtype="float32")
        if getattr(audio, "ndim", 1) > 1:
            audio = audio[:, 0]
    except Exception:
        with tempfile.NamedTemporaryFile(suffix=".audio", delete=False) as f:
            f.write(raw); src = f.name
        dst = src + ".wav"
        subprocess.run(["ffmpeg", "-y", "-v", "error", "-i", src, "-ar", "16000", "-ac", "1", dst], check=True)
        audio, sr = sf.read(dst, dtype="float32")
    stream = recognizer.create_stream()
    stream.accept_waveform(sr, audio)
    recognizer.decode_stream(stream)
    return stream.result.text.strip()

class Handler(BaseHTTPRequestHandler):
    def _json(self, code, obj):
        body = json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.end_headers(); self.wfile.write(body)
    def do_GET(self):
        self._json(200, {"ok": True, "model": "shenava-rizeh-v1.6-int8"}) if self.path == "/health" else self._json(404, {})
    def do_POST(self):
        if self.path != "/transcribe":
            return self._json(404, {})
        data = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0))))
        raw = base64.b64decode(data.get("audioBase64", ""))
        self._json(200, {"text": transcribe(raw, data.get("mime", "audio/wav"))})
    def log_message(self, *a):
        pass

if __name__ == "__main__":
    print(f"TinyASR STT server on http://127.0.0.1:{PORT} (model: {MODEL_DIR})")
    HTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
