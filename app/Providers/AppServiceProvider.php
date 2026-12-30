<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        RateLimiter::for('login', fn ($r) => [Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()), Limit::perMinute(30)->by($r->ip())]);
        RateLimiter::for('api', fn ($r) => Limit::perMinute(180)->by($r->user()?->id ?? $r->ip()));
        RateLimiter::for('codes', fn ($r) => [Limit::perMinute(5)->by($r->user()->id.'|'.$r->route('id')), Limit::perHour(20)->by('ticket|'.$r->route('id'))]);
        RateLimiter::for('tracking', fn ($r) => Limit::perMinute(60)->by($r->ip()));
    }
}
