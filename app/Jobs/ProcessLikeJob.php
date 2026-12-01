<?php

namespace App\Jobs;

use App\Actions\Notification\CreateGuestNotificationAction;
use App\Events\MemoryReactionUpdated;
use App\Models\Memory;
use App\Models\MemoryReaction;
use App\Support\Cache\Keys\EventKeys;
use App\Traits\Cache\InvalidatesCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessLikeJob implements ShouldQueue
{
  use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, InvalidatesCache;

  public int $tries = 3;
  public int $timeout = 30;

  public function __construct(
    public int|string $memoryId,
    public string $actorKey,
    public string $choice,
    public ?int $likes = null,
    public ?int $fires = null,
    public ?int $cheers = null,
    public ?string $deviceId = null,
    public bool $shouldBroadcast = true
  ) {
    $this->queue = 'high';
  }

  public function handle(): void
  {
    $memory = Memory::with('event')->find($this->memoryId);
    if (!$memory) {
      return;
    }

    $likes = $this->likes;
    $fires = $this->fires;
    $cheers = $this->cheers;

    if ($likes === null || $fires === null || $cheers === null) {
      $likes = MemoryReaction::where('memory_id', $memory->id)->where('choice', 'likes')->count();
      $fires = MemoryReaction::where('memory_id', $memory->id)->where('choice', 'fires')->count();
      $cheers = MemoryReaction::where('memory_id', $memory->id)->where('choice', 'cheers')->count();
    }

    $memory->update([
      'likes_count' => $likes,
      'fires_count' => $fires,
      'cheers_count' => $cheers,
      'engagement_score' => $likes + ($fires * 2) + ($cheers * 2) + ($memory->comments_count * 3),
      'hot_score' => $this->resolveHotScore($memory, $likes + ($fires * 2) + ($cheers * 2) + ($memory->comments_count * 3)),
    ]);

    $this->forgetItem(EventKeys::memory($memory->external_id));
    $this->scanAndDelete(EventKeys::feedPattern($memory->event_id));

    if ($this->shouldBroadcast) {
      $eventCode = $memory->event?->code ?? config('xv.default_event_code', 'XV-NATALIA');

      broadcast(new MemoryReactionUpdated(
        $eventCode,
        $memory->external_id,
        $likes,
        $fires,
        $cheers,
        $this->actorKey,
        $this->choice,
        $this->deviceId,
        (string) ($memory->owner_actor_key ?? ''),
        (string) ($memory->owner_device_id ?? ''),
      ));
    }

    // Notificación al dueño — siempre, independiente del broadcast WS
    // Solo cuando hay una reacción activa (no al quitar la reacción)
    if (!empty($this->choice)) {
      try {
        app(CreateGuestNotificationAction::class)->execute(
          type: 'reaction',
          memory: $memory->loadMissing(['event', 'mediaItems']),
          actorName: (string) $this->resolveActorName(),
          actorKey: $this->actorKey,
          actorDeviceId: (string) ($this->deviceId ?? ''),
          extra: $this->choice,
        );
      } catch (\Throwable $e) {
        Log::warning("[ProcessLikeJob] No se pudo crear notificacion para memory#{$this->memoryId}: ".$e->getMessage());
      }
    }
  }

  private function resolveActorName(): string
  {
    // 1. Buscar por actor_key exacto
    $name = \App\Models\DeviceLock::where('actor_key', $this->actorKey)->value('guest_name');
    if ($name) return $name;

    // 2. Buscar por device_id
    if ($this->deviceId) {
      $name = \App\Models\DeviceLock::where('device_id', $this->deviceId)->value('guest_name');
      if ($name) return $name;
    }

    // 3. El actor_key tiene formato "mesa-X__nombre-slug"
    // Si el usuario escaneó una mesa diferente a la que hizo checkin,
    // el actor_key es distinto pero el slug del nombre es el mismo.
    // Extraer el slug del nombre y buscar por guest_name_slug.
    if (str_contains($this->actorKey, '__')) {
      $nameSlug = explode('__', $this->actorKey, 2)[1] ?? '';
      if ($nameSlug) {
        $name = \App\Models\DeviceLock::where('guest_name_slug', $nameSlug)->value('guest_name');
        if ($name) return $name;
      }
    }

    return 'Alguien';
  }

  public function failed(\Throwable $exception): void
  {
    Log::error("ProcessLikeJob failed for memory #{$this->memoryId}: " . $exception->getMessage(), [
      'exception' => $exception,
    ]);
  }

  private function resolveHotScore(Memory $memory, int $engagementScore): int
  {
    $boost = 0;
    if ($memory->published_at !== null) {
      $minutesOld = (int) now()->diffInMinutes($memory->published_at, false) * -1;
      if ($minutesOld <= 30) {
        $boost = 1000;
      } elseif ($minutesOld <= 120) {
        $boost = 200;
      }
      $hoursOld = $minutesOld / 60;
      if ($hoursOld <= 72 && $minutesOld > 120) {
        $boost += (int) max(0, 150 - ($hoursOld / 72 * 100));
      }
    }
    return $engagementScore + $boost;
  }
}