<?php

namespace App\Jobs;

use App\ChannelConnection;
use App\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class SendReply implements ShouldQueue
{
    use Dispatchable,Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $shop, public int $outbox) {}

    public static function enqueue(Store $store, int $chatId, string $body, string $key, bool $automatic = true, ?string $commentId = null, array $quickReplies = []): void
    {
        $row = $store->add('outbox', ['kind' => 'social', 'entity_id' => $chatId, 'dedupe_key' => $key, 'payload' => json_encode(compact('body', 'automatic', 'commentId', 'quickReplies'))]);
        self::dispatch($store->shop, $row)->afterCommit();
    }

    public function handle(): void
    {
        $s = new Store($this->shop);
        $row = $s->rows('outbox')->where('id', $this->outbox)->where('status', 'pending')->first();
        if (! $row) {
            return;
        }
        $chat = $s->rows('conversations')->find($row->entity_id);
        $payload = json_decode($row->payload);
        $channel = $chat->channel_kind;
        $connection = ChannelConnection::read($s, $channel);
        $token = $connection['token'] ?? null;
        $target = $chat->external_id;
        $body = $payload->body;
        if ($payload->automatic && $chat->automation_paused) {
            $s->rows('outbox')->where('id', $row->id)->update(['status' => 'skipped']);

            return;
        }
        if (! $token || ! $target) {
            throw new \RuntimeException('Channel not configured');
        }
        $request = Http::timeout(10)->withoutRedirecting();
        if (in_array($channel, ['telegram', 'bale'])) {
            $host = $channel === 'telegram' ? 'api.telegram.org' : 'tapi.bale.ai';
            $url = "https://$host/bot$token/sendMessage";
            $data = ['chat_id' => $target, 'text' => $body];
        } else {
            $url = $connection['endpoint'] ?? null;
            if (! in_array(parse_url($url ?? '', PHP_URL_HOST), ['graph.facebook.com', 'graph.instagram.com'], true) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw new \RuntimeException('Invalid Meta endpoint');
            }
            $request->withToken($token);
            $recipient = isset($payload->commentId) ? ['comment_id' => $payload->commentId] : ['id' => $target];
            $message = ['text' => $body];
            if ($channel === 'instagram' && ! empty($payload->quickReplies)) {
                $message['quick_replies'] = collect($payload->quickReplies)->take(13)
                    ->map(fn ($option) => ['content_type' => 'text', 'title' => mb_substr((string) $option->title, 0, 20), 'payload' => (string) $option->payload])
                    ->values()->all();
            }
            $data = $channel === 'instagram' ? ['recipient' => $recipient, 'message' => $message] : ['messaging_product' => 'whatsapp', 'to' => $target, 'type' => 'text', 'text' => ['body' => $body]];
        }
        try {
            $response = $request->post($url, $data);
        } catch (ConnectionException) {
            throw new \RuntimeException('Channel unreachable');
        }
        if (! $response->successful() || $response->json('ok') === false) {
            throw new \RuntimeException('Reply failed '.$response->status());
        }
        $s->rows('outbox')->where('id', $row->id)->update(['status' => 'sent']);
    }

    public function failed(?\Throwable $error): void
    {
        (new Store($this->shop))->rows('outbox')->where('id', $this->outbox)->where('status', 'pending')->update(['status' => 'failed']);
    }
}
