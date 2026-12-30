<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Host contract for phase 2: sending the follow-up message. Declared now
 * so the boundary is fixed; phase 1 sends nothing and binds no adapter.
 */
interface Messenger
{
    /** @return array{ok: bool, detail: ?string} */
    public function send(int $shopId, string $channel, string $number, string $body): array;
}
