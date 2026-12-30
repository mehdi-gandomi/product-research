<?php

namespace App\Http\Controllers;

use App\ChannelConnection;
use App\DirectYar;
use App\EstelamYar;
use App\Jobs\ReceivePhoto;
use App\Jobs\SendReply;
use App\NobatYar;
use App\PersianText;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SocialController extends Controller
{
    public function __invoke(Request $request, string $channel, ?int $shop = null)
    {
        $s = new Store($shop ?? config('services.social.shop'));
        $settings = ChannelConnection::read($s, $channel);
        $secret = $settings['secret'] ?? null;
        abort_unless($secret, 503);
        $meta = in_array($channel, ['instagram', 'whatsapp']);
        if ($request->isMethod('get')) {
            $verify = $settings['verify'] ?? null;
            abort_unless($meta && $verify && hash_equals($verify, (string) $request->query('hub_verify_token')), 403);

            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }
        $raw = $request->getContent();
        if ($meta) {
            abort_unless(hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $request->header('X-Hub-Signature-256', '')), 403);
        } else {
            abort_unless(hash_equals($secret, $request->header('X-Telegram-Bot-Api-Secret-Token', $request->header('X-Webhook-Secret', ''))), 403);
        }
        $payload = $request->json()->all();
        $account = $settings['account'] ?? null;
        if ($account && $meta) {
            foreach ($payload['entry'] ?? [] as $entry) {
                if ($channel === 'instagram') {
                    abort_unless((string) ($entry['id'] ?? '') === $account, 403);
                } else {
                    foreach ($entry['changes'] ?? [] as $change) {
                        abort_unless((string) ($change['value']['metadata']['phone_number_id'] ?? '') === $account, 403);
                    }
                }
            }
        }
        $canSend = ! empty($settings['token']);
        abort_unless(DB::table('shops')->find($s->shop), 503);
        foreach ($this->messages($channel, $payload) as $message) {
            [$key,$sender,$body] = $message;
            $comment = $message[3] ?? null;
            $photo = $message[4] ?? null;
            $extra = $message[5] ?? [];
            if (! is_scalar($sender) || ! is_scalar($key) || ! is_string($body) || trim($body) === '') {
                continue;
            }
            DB::transaction(function () use ($s, $channel, $key, $sender, $body, $comment, $photo, $canSend, $extra) {
                if ($s->rows('inbox_events')->where('channel', $channel)->where('external_id', $key)->exists()) {
                    return;
                }
                $identity = ['channel_kind' => $channel, 'external_id' => (string) $sender];
                $values = ['last_message' => $body, 'unread' => 1, 'status' => 'open', 'updated_at' => now()];
                $chat = $s->rows('conversations')->where($identity)->first();
                if ($chat) {
                    $id = $chat->id;
                    $s->rows('conversations')->where('id', $id)->update($values);
                } else {
                    $id = $s->add('conversations', $identity + $values + ['customer_name' => (string) $sender, 'next_action' => __('shop.messages.reply_customer')]);
                }
                $eventId = $s->add('inbox_events', ['channel' => $channel, 'external_id' => $key, 'conversation_id' => $id, 'body' => $body]);
                if ($photo) {
                    ReceivePhoto::dispatch($s->shop, $eventId, $photo)->afterCommit();

                    return;
                }
                if ($comment !== null) {
                    if (! ($chat->automation_paused ?? false) && $canSend) {
                        // Direct Yar sits beside the old keyword private
                        // reply: while the module is off nothing here runs
                        // and behaviour is exactly as before; a comment no
                        // Direct Yar rule matches also falls through.
                        $direct = new DirectYar($s);
                        if ($channel === 'instagram' && $direct->enabled()) {
                            $result = $direct->handleComment(
                                $id, $body, $comment['id'], $comment['media'] ?: null,
                                $extra['following'] ?? null,
                                commentAt: $extra['at'] ?? null,
                            );
                            if (! in_array($result['status'], ['no_rule', 'no_product', 'module_off', 'paused', 'duplicate'], true)) {
                                if ($result['reply'] !== null) {
                                    SendReply::enqueue($s, $id, mb_substr($result['reply'], 0, 950), 'comment:'.$comment['id'], true, $comment['id'], $result['options']);
                                }

                                return;
                            }
                        }
                        $this->privateReply($s, $id, $comment, $body);
                    }

                    return;
                }
                if ($channel === 'instagram' && ! ($chat->automation_paused ?? false) && $canSend) {
                    $direct = new DirectYar($s);
                    if ($direct->enabled()) {
                        $result = $direct->handleDm(
                            $id, $body, $extra['payload'] ?? null, $extra['following'] ?? null,
                            messageAt: $extra['at'] ?? null, messageId: (string) $key,
                        );
                        if ($result !== null) {
                            if ($result['reply'] !== null) {
                                SendReply::enqueue($s, $id, mb_substr($result['reply'], 0, 950), hash('sha256', $channel.'|'.$key), true, null, $result['options']);
                            }

                            return;
                        }
                    }
                }
                // Nobat Yar sits beside the old commands: while the module
                // is off nothing here runs; «نوبت» and its numbered flow are
                // answered, everything else falls through untouched.
                if (in_array($channel, ['telegram', 'bale'], true)
                    && ! ($chat->automation_paused ?? false) && $canSend) {
                    $nobat = new NobatYar($s);
                    if ($nobat->enabled()) {
                        $reply = $nobat->handleChat($id, $body);
                        if ($reply !== null) {
                            SendReply::enqueue($s, $id, mb_substr($reply, 0, 950), hash('sha256', $channel.'|'.$key));

                            return;
                        }
                    }
                }
                if (($chat->automation_paused ?? false) || ! preg_match('~^(/order|سفارش|قیمت|/price|استعلام)\s+(.+)$~u', trim($body), $match)) {
                    return;
                }
                $items = $s->rows('products')->where('active', 1)->where(fn ($q) => $q->where('sku', trim($match[2]))->orWhere('name', trim($match[2])))->limit(2)->get();
                // استعلام‌یار sits beside the old commands: while the module
                // is off nothing below runs and behaviour is exactly as
                // before; while on, a price-list hit answers with price,
                // stock and last update, and a miss with no catalog product
                // is recorded for a human instead of inventing a price.
                $estelam = new EstelamYar($s);
                if ($estelam->enabled() && $this->estelamCommand($estelam, $s, $channel, $key, $id, $match, $items->count() === 1, $canSend)) {
                    return;
                }
                if ($match[1] === 'استعلام') {
                    return;
                }
                if ($items->count() !== 1) {
                    return;
                }
                $product = $items->first();
                $replyKey = hash('sha256', $channel.'|'.$key);

                if (in_array($match[1], ['قیمت', '/price'])) {
                    if ($canSend) {
                        SendReply::enqueue($s, $id, __('shop.messages.price_reply', ['name' => $product->name, 'price' => number_format($product->price)]), $replyKey);
                    }

                    return;
                }
                try {
                    $orderId = $s->apply('order', ['external_id' => hash('sha256', $channel.'|'.$key), 'channel_kind' => $channel, 'conversation_id' => $id, 'amount' => $product->price, 'title' => $product->name, 'product_id' => $product->id, 'qty' => 1]);
                    if ($canSend) {
                        SendReply::enqueue($s, $id, __('shop.messages.order_waiting', ['id' => $orderId]), $replyKey);
                    }
                } catch (ValidationException $error) {
                    $s->rows('conversations')->where('id', $id)->update(['next_action' => $error->getMessage()]);
                }
            });
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Handle «قیمت/استعلام X» and «سفارش X [تعداد]» from the price lists.
     * Returns false to fall through to the previous catalog behaviour when
     * the list has no hit but the old catalog command would have matched.
     */
    private function estelamCommand(EstelamYar $estelam, Store $s, string $channel, mixed $key, int $chatId, array $match, bool $catalogHit, bool $canSend): bool
    {
        $argument = trim($match[2]);
        $isOrder = in_array($match[1], ['سفارش', '/order'], true);
        $qty = 1;
        $found = $estelam->search($argument);
        if ($isOrder && $found->count() !== 1
            && preg_match('/^(.+?)\s+([0-9۰-۹٠-٩]+)\s*(?:عدد|تا)?$/u', $argument, $qtyMatch)) {
            $candidate = $estelam->search(trim($qtyMatch[1]));
            if ($candidate->count() === 1) {
                $found = $candidate;
                $argument = trim($qtyMatch[1]);
                $qty = max(1, PersianText::parseInteger($qtyMatch[2]) ?? 1);
            }
        }
        if ($found->isEmpty() && $catalogHit && $match[1] !== 'استعلام') {
            return false;
        }
        $replyKey = hash('sha256', $channel.'|'.$key);
        $result = $estelam->inquire($argument, $channel, $chatId, 'chat:'.$replyKey);
        if (! $isOrder || $found->count() !== 1) {
            if ($canSend) {
                SendReply::enqueue($s, $chatId, $result['reply'], $replyKey);
            }

            return true;
        }
        try {
            $orderId = $estelam->convert(
                $found->first()->id, $qty, $channel, $replyKey,
                conversationId: $chatId, inquiryId: $result['inquiry_id'],
            );
            if ($canSend) {
                SendReply::enqueue($s, $chatId, __('shop.messages.order_waiting', ['id' => $orderId]), $replyKey);
            }
        } catch (ValidationException $error) {
            $s->rows('conversations')->where('id', $chatId)->update(['next_action' => $error->getMessage()]);
            if ($canSend) {
                SendReply::enqueue($s, $chatId, $error->getMessage(), $replyKey);
            }
        }

        return true;
    }

    private function privateReply(Store $store, int $chat, array $comment, string $body): void
    {
        $normalize = static fn (string $value) => mb_strtolower(trim(strtr($value, ['ي' => 'ی', 'ك' => 'ک', '‌' => ' '])));
        $text = $normalize($body);
        $rules = $store->rows('ig_rules')->where('active', 1)->where('kind', 'keyword')->where('follow_gate', 0)->latest('id')->get();
        foreach ($rules as $rule) {
            if ($rule->media_id && $rule->media_id !== $comment['media']) {
                continue;
            }
            $keyword = $normalize($rule->keyword);
            if ($keyword === '' || ($rule->match_type === 'exact' ? $text !== $keyword : ! str_contains($text, $keyword))) {
                continue;
            }
            if ($rule->link_url && parse_url($rule->link_url, PHP_URL_HOST) === 'example.com') {
                continue;
            }
            $reply = trim($rule->reply_text."\n".$rule->link_url);
            if ($reply === '') {
                continue;
            }
            SendReply::enqueue($store, $chat, mb_substr($reply, 0, 950), 'comment:'.$comment['id'], true, $comment['id']);
            break;
        }
    }

    private function messages(string $channel, array $payload): \Generator
    {
        if (in_array($channel, ['telegram', 'bale'])) {
            $message = $payload['message'] ?? [];
            $photos = $message['photo'] ?? [];
            $photo = is_array($photos) ? (end($photos)['file_id'] ?? null) : null;
            yield [$payload['update_id'] ?? null, $message['chat']['id'] ?? null, $photo ? __('shop.messages.received_photo', ['caption' => $message['caption'] ?? '']) : ($message['text'] ?? null), null, $photo];

            return;
        }
        foreach ($payload['entry'] ?? [] as $entry) {
            if ($channel === 'instagram') {
                foreach ($entry['changes'] ?? [] as $change) {
                    if (($change['field'] ?? null) !== 'comments') {
                        continue;
                    }
                    $value = $change['value'] ?? [];
                    $sender = $value['from']['id'] ?? null;
                    $id = $value['id'] ?? $value['comment_id'] ?? null;
                    if (! $id || ! $sender || (string) $sender === (string) ($entry['id'] ?? '')) {
                        continue;
                    }
                    yield ['comment:'.$id, $sender, $value['text'] ?? null, ['id' => (string) $id, 'media' => (string) ($value['media']['id'] ?? '')], null, [
                        'following' => isset($value['following']) ? (bool) $value['following'] : null,
                        'at' => isset($value['created_time']) && is_numeric($value['created_time'])
                            ? Carbon::createFromTimestamp((int) $value['created_time']) : null,
                    ]];
                }
                foreach ($entry['messaging'] ?? [] as $event) {
                    if (empty($event['message']['is_echo'])) {
                        $payload = $event['message']['quick_reply']['payload'] ?? null;
                        yield [$event['message']['mid'] ?? null, $event['sender']['id'] ?? null,
                            $event['message']['text'] ?? $payload, null, null, [
                                'payload' => $payload,
                                'following' => isset($event['following']) ? (bool) $event['following'] : null,
                                'at' => isset($event['timestamp']) && is_numeric($event['timestamp'])
                                    ? Carbon::createFromTimestampMs((int) $event['timestamp']) : null,
                            ]];
                    }
                }
            } else {
                foreach ($entry['changes'] ?? [] as $change) {
                    foreach ($change['value']['messages'] ?? [] as $message) {
                        yield [$message['id'] ?? null, $message['from'] ?? null, $message['text']['body'] ?? null];
                    }
                }
            }
        }
    }
}
