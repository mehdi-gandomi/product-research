<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Turning a recovered call into a host order. Bound to
 * app/HostAdapters/TamasYarOrderGateway in this host; a standalone
 * install binds its own (or none, and conversion is unavailable).
 */
interface OrderGateway
{
    /** Create the order and return its host id. */
    public function createOrderFromCall(int $shopId, object $call, array $input): int;
}
