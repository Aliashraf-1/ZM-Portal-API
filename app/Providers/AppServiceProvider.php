<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind application services here when the API grows.
    }

    public function boot(): void
    {
        // Keep the local XAMPP setup simple; production HTTPS should be configured at the web server.
    }
}
