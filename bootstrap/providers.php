<?php

return [
  App\Providers\AppServiceProvider::class,
  ...(\App\Providers\HorizonServiceProvider::shouldRegister() ? [App\Providers\HorizonServiceProvider::class] : []),
  App\Providers\RateLimiterProvider::class,
  App\Providers\RouteServiceProvider::class,
];
