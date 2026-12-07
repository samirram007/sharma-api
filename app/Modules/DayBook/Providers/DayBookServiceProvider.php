<?php

namespace Modules\DayBook\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\DayBook\Contracts\DayBookServiceInterface;
use Modules\DayBook\Services\DayBookService;

class DayBookServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DayBookServiceInterface::class, DayBookService::class);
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
