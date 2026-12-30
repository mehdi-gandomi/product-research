<?php

namespace App;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

/** Existing local STT (TinyASR/sherpa-onnx via resources/transcribe.py). */
final class SpeechTranscriber
{
    public static function transcribe(UploadedFile $file): string
    {
        $process = Process::timeout(60)->run([
            config('services.speech.python'),
            base_path('resources/transcribe.py'),
            storage_path('app/private/stt'),
            $file->getRealPath(),
        ]);
        if (! $process->successful() || ! trim($process->output())) {
            throw ValidationException::withMessages(['audio' => __('shop.errors.audio_failed')]);
        }

        return trim($process->output());
    }
}
