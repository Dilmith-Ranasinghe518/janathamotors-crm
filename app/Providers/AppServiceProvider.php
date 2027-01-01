<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        // Built React files are linked as /build/… (no host or http/https), so they load the
        // same way behind the hosting's HTTPS proxy and on any domain the site is reached by.
        \Illuminate\Support\Facades\Vite::createAssetPathsUsing(fn (string $path) => '/'.ltrim($path, '/'));

        // Activity log: note every record created / updated / deleted during a request, field by field.
        $this->app->scoped(\App\Support\ActivityRecorder::class);
        foreach (['created', 'updated', 'deleted'] as $event) {
            \Illuminate\Support\Facades\Event::listen("eloquent.{$event}: *", function (string $name, array $data) use ($event) {
                if (($data[0] ?? null) instanceof \Illuminate\Database\Eloquent\Model) {
                    app(\App\Support\ActivityRecorder::class)->{$event}($data[0]);
                }
            });
        }

        // Product search keeps an index of the catalogue: rebuild it when anything it searches changes.
        foreach ([\App\Models\Product::class, \App\Models\Brand::class, \App\Models\Category::class, \App\Models\VehicleBrand::class, \App\Models\VehicleModel::class, \App\Models\Store::class] as $model) {
            $model::saved(fn () => \App\Support\ProductSearch::flush());
            $model::deleted(fn () => \App\Support\ProductSearch::flush());
        }

        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            return $user->hasRole('Admin') ? true : null;
        });

        // Sign-in: 5 tries a minute per account + IP, and 20 a minute per IP across accounts.
        RateLimiter::for('login', function (Request $request) {
            $login = strtolower(trim((string) $request->input('login', $request->input('email'))));

            return [
                Limit::perMinute(5)->by($login.'|'.$request->ip())->response(fn () => response()->json([
                    'message' => 'Too many sign-in attempts. Please wait a minute and try again.',
                ], 429)),
                Limit::perMinute(20)->by('ip:'.$request->ip())->response(fn () => response()->json([
                    'message' => 'Too many sign-in attempts from this network. Please wait a minute and try again.',
                ], 429)),
            ];
        });

        // Everything else: generous per-user ceiling against runaway scripts / abuse.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));

        // Passwords: at least 8 characters with letters and numbers.
        Password::defaults(fn () => Password::min(8)->letters()->numbers());
    }
}
