<?php

namespace Modules\Freight\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Freight\Contracts\FreightServiceInterface;
use Modules\Freight\Services\FreightService;

class FreightServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FreightServiceInterface::class, FreightService::class);
    }

    public function boot(): void
    {
        $this->loadRoutes();
    }

    private function loadRoutes(): void
    {
        Route::middleware('api')
            ->prefix('api')
            ->group(__DIR__.'/../Routes/api.php');
    }
}
