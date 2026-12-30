<?php

namespace App\Modules\TamasYar\Messengers;

use App\Modules\TamasYar\Contracts\Messenger;
use Illuminate\Support\Facades\Http;

/**
 * Real sending through the shop's own provider endpoint per channel
 * (SMS panel, WhatsApp/Telegram/Bale gateway). The endpoint and key
 * come from the encrypted panel settings or .env — never from code —
 * and are only used when both are present; otherwise TamasYar falls
 * back to MockMessenger. Payload: {api_key, sender, channel, to, text}.
 */
class HttpMessenger implements Messenger
{
    /** @param array<string, ?string> $settings e.g. sms_url, sms_key, sms_sender */
    public function __construct(private readonly array $settings) {}

    public function send(int $shopId, string $channel, string $number, string $body): array
    {
        $url = $this->settings[$channel.'_url'] ?? null;
        $key = $this->settings[$channel.'_key'] ?? null;
        if (empty($url) || empty($key)) {
            return ['ok' => false, 'detail' => 'not_configured'];
        }
        try {
            $response = Http::timeout(10)->acceptJson()->post($url, [
                'api_key' => $key,
                'sender' => $this->settings[$channel.'_sender'] ?? null,
                'channel' => $channel,
                'to' => $number,
                'text' => $body,
            ]);

            return $response->successful()
                ? ['ok' => true, 'detail' => 'http_'.$response->status()]
                : ['ok' => false, 'detail' => 'http_'.$response->status()];
        } catch (\Throwable $error) {
            // Class only: messages can echo the endpoint or key.
            return ['ok' => false, 'detail' => class_basename($error)];
        }
    }
}
