<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Outside production, saving a column that isn't fillable (e.g. a
        // misspelled one) fails loudly instead of being ignored.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
