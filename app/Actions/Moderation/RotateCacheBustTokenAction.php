<?php

namespace App\Actions\Moderation;

use App\Models\Event;
use App\Support\Cache\Keys\EventKeys;
use App\Traits\Cache\InvalidatesCache;
use Illuminate\Support\Str;

final readonly class RotateCacheBustTokenAction
{
  use InvalidatesCache;

  public function execute(Event $event): string
  {
    $token = Str::random(12);

    $event->update(['cache_bust_token' => $token]);

    // Invalidar cache del estado del evento para que todos reciban el token nuevo
    $this->scanAndDelete(EventKeys::eventState($event->code));

    return $token;
  }
}
