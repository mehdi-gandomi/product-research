<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Host contract: the only way the module reads host customers. A
 * standalone install binds its own implementation in config/tamasyar.php;
 * with no binding the module simply treats every caller as unknown.
 */
interface CustomerDirectory
{
    /** @return array{id: int, name: ?string}|null */
    public function findByMobile(int $shopId, string $mobile): ?array;

    public function hasOrders(int $shopId, int $customerId): bool;
}
