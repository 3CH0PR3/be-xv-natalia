<?php

namespace App\Providers;

use App\Services\MonitoringAuthService;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
  /**
   * Solo registrar Horizon en Linux/Mac (producción/staging).
   * En Windows (desarrollo local) Horizon no funciona — usar queue:work directamente.
   */
  public static function shouldRegister(): bool
  {
    return DIRECTORY_SEPARATOR === '/' && (bool) config('horizon.enabled', true);
  }
  /**
   * Bootstrap any application services.
   */
  public function boot(): void
  {
    parent::boot();

    // Horizon::routeSmsNotificationsTo('15556667777');
    // Horizon::routeMailNotificationsTo('example@example.com');
    // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
  }

  /**
   * Configure the Horizon authorization services.
   */
  protected function authorization(): void
  {
    Horizon::auth(function ($request): bool {
      return MonitoringAuthService::authorize($request);
    });
  }

  /**
   * Register the Horizon gate.
   *
   * This gate determines who can access Horizon in non-local environments.
   */
  protected function gate(): void
  {
    Gate::define('viewHorizon', function ($user = null): bool {
      return MonitoringAuthService::authorize(request());
    });
  }
}
