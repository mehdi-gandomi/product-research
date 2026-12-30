<?php

namespace App\Modules\TamasYar\Contracts;

/**
 * Host contract: shop existence and assignee validation. Assignees are
 * soft references (a user id), never a foreign key into host tables.
 */
interface TeamDirectory
{
    public function shopExists(int $shopId): bool;

    public function userExists(int $shopId, int $userId): bool;
}
