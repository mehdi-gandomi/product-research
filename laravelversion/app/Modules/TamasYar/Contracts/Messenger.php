<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Sending the follow-up message. No host binding by default: the
 * module uses its MockMessenger until the shop saves channel keys,
 * then its HttpMessenger. A host may bind its own adapter in
 * config/tamasyar.php instead.
 */
interface Messenger
{
    /** @return array{ok: bool, detail: ?string} */
    public function send(int $shopId, string $channel, string $number, string $body): array;
}
