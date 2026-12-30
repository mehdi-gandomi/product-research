<?php

namespace App\Jobs;

use App\ChannelConnection;
use App\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ReceivePhoto implements ShouldQueue
{
    use Dispatchable,Queueable;

    public int $tries = 3;

    public array $backoff = [20, 90];

    public function __construct(public int $shop, public int $event, public string $fileId) {}

    public function handle(): void
    {
        $s = new Store($this->shop);
        $row = $s->rows('inbox_events')->find($this->event);
        if (! $row || $row->attachment) {
            return;
        }
        $host = match ($row->channel) {
            'telegram' => 'api.telegram.org','bale' => 'tapi.bale.ai',default => null
        };
        $token = ChannelConnection::read($s, $row->channel)['token'] ?? null;
        if (! $token || ! $host) {
            return;
        }
        $max = 4194304;
        try {
            $file = Http::timeout(10)->withoutRedirecting()->get("https://$host/bot$token/getFile", ['file_id' => $this->fileId])->json('result');
            $path = $file['file_path'] ?? '';
            if (! preg_match('~^[a-zA-Z0-9_/-]+\.[a-zA-Z0-9]+$~D', $path) || ($file['file_size'] ?? 0) > $max) {
                throw new RuntimeException('Invalid photo');
            }
            $response = Http::withoutRedirecting()->timeout(15)->withOptions(['stream' => true])->get("https://$host/file/bot$token/$path");
            if (! $response->successful()) {
                throw new RuntimeException('Photo unavailable');
            }
            $stream = $response->toPsrResponse()->getBody();
            $bytes = '';
            while (! $stream->eof() && strlen($bytes) <= $max) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $bytes .= $chunk;
            }
        } catch (ConnectionException) {
            throw new RuntimeException('Bot unavailable');
        }
        if (strlen($bytes) > $max || ! in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['image/jpeg', 'image/png'], true)) {
            throw new RuntimeException('Unsupported photo');
        }
        $hash = 'file-'.hash('sha256', $bytes);
        if (! Storage::disk('local')->put("proofs/$this->shop/$hash", $bytes)) {
            throw new RuntimeException('Unable to save photo');
        }
        $s->rows('inbox_events')->where('id', $row->id)->update(['attachment' => $hash]);
    }

    public function failed(?\Throwable $error): void
    {
        (new Store($this->shop))->rows('inbox_events')->where('id', $this->event)->whereNull('attachment')->update(['attachment' => 'failed']);
    }
}
