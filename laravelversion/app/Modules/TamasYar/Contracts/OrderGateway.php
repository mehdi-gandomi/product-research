<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Host contract for phase 2: turning a recovered call into a host order.
 * Declared now so the boundary is fixed; no adapter is bound yet.
 */
interface OrderGateway
{
    /** Create the order and return its host id. */
    public function createOrderFromCall(int $shopId, object $call, array $input): int;
}
