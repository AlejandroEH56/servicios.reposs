<?php

namespace App\Modules\Inventories\Application;

interface InventoryDirectory
{
    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(string $actor, string $action, ?string $inventory, ?string $record, array $input, ?int $version, ?string $key, string $correlation): array;
}
