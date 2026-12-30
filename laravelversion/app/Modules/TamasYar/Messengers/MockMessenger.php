<?php

namespace App\Modules\TamasYar\Messengers;

use App\Modules\TamasYar\Contracts\Messenger;

/**
 * Default messenger: sends nothing anywhere. Used until the shop saves
 * real channel keys in the encrypted panel settings (or .env), so the
 * whole flow — template, rules, log — is testable with zero cost and
 * no message ever leaves the server by accident.
 */
class MockMessenger implements Messenger
{
    public function send(int $shopId, string $channel, string $number, string $body): array
    {
        return ['ok' => true, 'detail' => 'mock'];
    }
}
