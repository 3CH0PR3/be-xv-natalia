<?php

namespace App\Actions\Moderation;

use App\Events\CachePurgeRequested;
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

    // Notificar a todos los dispositivos conectados vía WebSocket para purga inmediata
    broadcast(new CachePurgeRequested(
      eventCode: $event->code,
      token: $token,
      epoch: now()->timestamp,
    ));

    return $token;
  }
}
