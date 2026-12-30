"""Decode a short voice note offline and return a UTF-8 transcript."""
import subprocess
import sys
from pathlib import Path

import numpy as np
import sherpa_onnx

models = Path(sys.argv[1])
sample_rate = 16000
samples = subprocess.run(
    ["ffmpeg", "-nostdin", "-loglevel", "error", "-protocol_whitelist", "file",
     "-i", sys.argv[2], "-vn", "-ac", "1", "-ar", str(sample_rate),
     "-t", "121", "-f", "f32le", "pipe:1"],
    check=True, capture_output=True, timeout=20,
)
audio = np.frombuffer(samples.stdout, dtype="<f4")
if not 0 < len(audio) <= 120 * sample_rate:
    sys.exit(2)

recognizer = sherpa_onnx.OfflineRecognizer.from_transducer(
    encoder=str(models / "encoder.int8.onnx"),
    decoder=str(models / "decoder.int8.onnx"),
    joiner=str(models / "joiner.int8.onnx"),
    tokens=str(models / "tokens.txt"),
    num_threads=2, provider="cpu",
)
stream = recognizer.create_stream()
stream.accept_waveform(sample_rate, audio)
recognizer.decode_stream(stream)
sys.stdout.buffer.write(stream.result.text.strip().encode("utf-8"))
