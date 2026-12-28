<?php

namespace App\Modules\Inventories\Infrastructure\Providers;

use App\Modules\Inventories\Application\InventoryDirectory;
use App\Modules\Inventories\Infrastructure\Persistence\InventoryStore;
use Illuminate\Support\ServiceProvider;

class InventoriesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InventoryDirectory::class, InventoryStore::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Persistence/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../../Presentation/Routes/api_v1.php');
    }
}
