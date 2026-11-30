<?php

namespace App\Actions\Notification;

use App\Events\GuestNotificationCreated;
use App\Models\DeviceLock;
use App\Models\GuestNotification;
use App\Models\Memory;
use Illuminate\Support\Facades\Log;

final readonly class CreateGuestNotificationAction
{
  /**
   * Crea una notificación para el dueño de un recuerdo cuando alguien
   * reacciona, comenta, o publica contenido nuevo.
   *
   * Para tipo 'memory' el owner es 'broadcast' — se envía a todos los participantes.
   *
   * No genera notificación si el actor ES el dueño (evitar auto-notificación).
   */
  public function execute(
    string $type,
    Memory $memory,
    string $actorName,
    string $actorKey,
    string $actorDeviceId,
    string $extra = '',
  ): void {
    $ownerDeviceId = (string) ($memory->owner_device_id ?? '');
    $ownerActorKey = (string) ($memory->owner_actor_key ?? '');

    // Para notificaciones de publicación nueva → broadcast global
    $isBroadcast = ($type === 'memory');

    // Si la memoria no tiene owner_device_id, buscarlo desde el device_lock
    if (!$isBroadcast && !$ownerDeviceId && $ownerActorKey) {
      $ownerDeviceId = (string) (DeviceLock::where('actor_key', $ownerActorKey)->value('device_id') ?? '');
    }

    if (!$isBroadcast) {
      // No notificar al propio autor en reacciones/comentarios
      if ($actorKey === $ownerActorKey || $actorDeviceId === $ownerDeviceId) {
        return;
      }
      if (!$ownerDeviceId && !$ownerActorKey) {
        return;
      }
    }

    $eventCode = $memory->event?->code ?? config('xv.default_event_code', 'XV-NATALIA');

    // Resolver URL del avatar del actor desde su DeviceLock
    $actorAvatarUrl = $this->resolveActorAvatar($actorKey, $actorDeviceId);

    $notification = GuestNotification::create([
      'event_code'         => $eventCode,
      'owner_device_id'    => $isBroadcast ? 'broadcast' : $ownerDeviceId,
      'owner_actor_key'    => $isBroadcast ? '' : $ownerActorKey,
      'type'               => $type,
      'actor_name'         => $actorName,
      'actor_key'          => $actorKey,
      'actor_avatar_url'   => $actorAvatarUrl,
      'memory_external_id' => $memory->external_id,
      'memory_caption'     => mb_strimwidth((string) ($memory->caption ?? ''), 0, 120),
      'media_thumb_url'    => $this->resolveThumb($memory),
      'extra'              => mb_strimwidth($extra, 0, 240),
      'is_read'            => false,
    ]);

    try {
      broadcast(new GuestNotificationCreated(
        $eventCode,
        $isBroadcast ? 'broadcast' : $ownerDeviceId,
        $isBroadcast ? '' : $ownerActorKey,
        [
          'id'               => $notification->id,
          'type'             => $type,
          'actorName'        => $actorName,
          'actorKey'         => $actorKey,
          'actorAvatarUrl'   => $actorAvatarUrl,
          'memoryExternalId' => $memory->external_id,
          'memoryCaption'    => $notification->memory_caption,
          'mediaThumbUrl'    => $notification->media_thumb_url,
          'extra'            => $extra,
          'isRead'           => false,
          'createdAt'        => $notification->created_at?->toIso8601String(),
        ]
      ));
    } catch (\Throwable $e) {
      Log::warning('[Notification] broadcast error', ['error' => $e->getMessage()]);
    }
  }

  private function resolveActorAvatar(string $actorKey, string $actorDeviceId): string
  {
    if (!$actorKey && !$actorDeviceId) {
      return '';
    }

    $lock = DeviceLock::query()
      ->where(function ($q) use ($actorKey, $actorDeviceId): void {
        if ($actorKey) {
          $q->orWhere('actor_key', $actorKey);
        }
        if ($actorDeviceId) {
          $q->orWhere('device_id', $actorDeviceId);
        }
      })
      ->whereNotNull('avatar_path')
      ->latest('id')
      ->first(['avatar_path', 'disk']);

    if (!$lock?->avatar_path) {
      return '';
    }

    try {
      $disk = $lock->disk ?: config('xv.media_disk', 'public');
      return \Illuminate\Support\Facades\Storage::disk($disk)->url($lock->avatar_path);
    } catch (\Throwable) {
      return '';
    }
  }

  private function resolveThumb(Memory $memory): string
  {
    $item = $memory->mediaItems?->first();
    if (!$item) {
      return '';
    }
    $path = $item->thumb_path ?: $item->poster_path ?: $item->file_path ?: '';
    if (!$path) {
      return '';
    }
    try {
      return \Illuminate\Support\Facades\Storage::disk($item->disk ?: 'public')->url($path);
    } catch (\Throwable) {
      return '';
    }
  }
}
