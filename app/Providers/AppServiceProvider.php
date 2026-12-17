<?php

namespace App\Providers;

use App\Services\EnvFileWriter;
use App\Services\Http\HostResolver;
use App\Services\Http\SystemHostResolver;
use App\Services\Images\Contracts\BackgroundRemover;
use App\Services\Images\RembgBackgroundRemover;
use App\Services\Search\Contracts\WebSearchProvider;
use App\Services\Search\SerperProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EnvFileWriter::class, fn () => new EnvFileWriter(base_path('.env')));
        $this->app->bind(WebSearchProvider::class, SerperProvider::class);
        $this->app->bind(HostResolver::class, SystemHostResolver::class);
        $this->app->bind(BackgroundRemover::class, RembgBackgroundRemover::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
