<?php

namespace App\Actions\Notification;

use App\Events\GuestNotificationCreated;
use App\Models\DeviceLock;
use App\Models\GuestNotification;
use App\Models\Memory;
use App\Models\UploadOperation;
use App\Support\Storage\UploadOperationHelper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
    string $requestOrigin = '',
    bool $deduplicateMemory = false,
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
      if ($actorKey === $ownerActorKey || ($actorDeviceId !== '' && $actorDeviceId === $ownerDeviceId)) return;
      if (!$ownerDeviceId && !$ownerActorKey) return;
    }

    $memory->loadMissing(['event', 'mediaItems']);
    $eventCode = $memory->event?->code ?? config('xv.default_event_code', 'XV-NATALIA');

    if ($isBroadcast && $deduplicateMemory && $memory->external_id) {
      $dedupeKey = "xv:notif:memory:{$eventCode}:{$memory->external_id}";
      if (!Cache::add($dedupeKey, 1, 300)) return;

      $alreadyExists = GuestNotification::query()
        ->forEvent($eventCode)
        ->where('type', 'memory')
        ->where('memory_external_id', $memory->external_id)
        ->exists();
      if ($alreadyExists) {
        return;
      }
    }

    // Resolver URL del avatar del actor desde su DeviceLock
    $actorAvatarUrl = $this->resolveActorAvatar($actorKey, $actorDeviceId, $requestOrigin);
    $thumbUrl = $this->resolveThumb($memory, $requestOrigin);

    $notification = GuestNotification::create([
      'event_code'         => $eventCode,
      'owner_device_id'    => $isBroadcast ? 'broadcast' : $ownerDeviceId,
      'owner_actor_key'    => $isBroadcast ? '' : $ownerActorKey,
      'type'               => $type,
      'actor_name'         => $actorName ?: 'Invitado',
      'actor_key'          => $actorKey,
      'actor_avatar_url'   => $actorAvatarUrl,
      'memory_external_id' => $memory->external_id,
      'memory_caption'     => mb_strimwidth((string) ($memory->caption ?? ''), 0, 120),
      'media_thumb_url'    => $thumbUrl,
      'extra'              => mb_strimwidth($extra, 0, 480),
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
          'actorName'        => $notification->actor_name,
          'actorKey'         => $actorKey,
          'actorDeviceId'    => $actorDeviceId,
          'actorAvatarUrl'   => $actorAvatarUrl,
          'memoryExternalId' => $memory->external_id,
          'memoryCaption'    => $notification->memory_caption,
          'mediaThumbUrl'    => $notification->media_thumb_url,
          'extra'            => $notification->extra,
          'isRead'           => false,
          'createdAt'        => $notification->created_at?->toIso8601String(),
        ]
      ));
    } catch (\Throwable $e) {
      Log::warning('[Notification] broadcast error', ['error' => $e->getMessage()]);
    }
  }

  /**
   * Emite la notificación broadcast de publicación nueva una sola vez por recuerdo.
   */
  public function publishForMemory(
    Memory $memory,
    string $tableCode = '',
    string $requestOrigin = '',
  ): void {
    $memory->loadMissing(['event', 'mediaItems']);

    $this->execute(
      type: 'memory',
      memory: $memory,
      actorName: (string) ($memory->guest_name ?: 'Alguien'),
      actorKey: (string) ($memory->owner_actor_key ?? ''),
      actorDeviceId: (string) ($memory->owner_device_id ?? ''),
      extra: $this->buildPublishedMemoryExtra($memory, $tableCode),
      requestOrigin: $requestOrigin,
      deduplicateMemory: true,
    );
  }

  /**
   * Emite notificación de nueva publicación cuando una UploadOperation termina sus archivos.
   */
  public function publishForCompletedOperation(UploadOperation $operation): void
  {
    $total = (int) $operation->total_files;
    $done = (int) $operation->completed_files + (int) $operation->failed_files;

    if ($total <= 0 || $done < $total || (int) $operation->completed_files <= 0 || !$operation->memory_id) return;

    $memory = Memory::with(['event', 'mediaItems'])->find($operation->memory_id);
    if (!$memory || $memory->status !== Memory::STATUS_APPROVED) return;

    $this->publishForMemory(
      memory: $memory,
      tableCode: (string) ($operation->table_code ?? $memory->table_code ?? ''),
      requestOrigin: (string) ($operation->request_origin ?? ''),
    );
  }

  public function resolveThumb(Memory $memory, string $requestOrigin = ''): string
  {
    $items = $memory->mediaItems ?? collect();
    $item = $items->first(static fn ($m) => !empty($m->thumb_path) || !empty($m->poster_path))
      ?? $items->first(static fn ($m) => ($m->media_type ?? '') === 'image' && !empty($m->file_path))
      ?? $items->first();

    if (!$item) return '';

    $path = $item->thumb_path ?: $item->poster_path ?: (($item->media_type ?? '') === 'image' ? $item->file_path : '');
    if (!$path) return '';

    try {
      $url = Storage::disk($item->disk ?: config('xv.media_disk', 'public'))->url($path);
      return $this->normalizeOriginUrl($url, $requestOrigin);
    } catch (\Throwable) { return ''; }
  }

  public function backfillThumbForMemory(Memory $memory, string $requestOrigin = ''): void
  {
    $memory->loadMissing(['event', 'mediaItems']);
    $thumbUrl = $this->resolveThumb($memory, $requestOrigin);
    if ($thumbUrl === '' || !$memory->external_id) return;

    $eventCode = $memory->event?->code ?? config('xv.default_event_code', 'XV-NATALIA');
    GuestNotification::query()
      ->forEvent($eventCode)
      ->where('type', 'memory')
      ->where('memory_external_id', $memory->external_id)
      ->where(function ($q): void {
        $q->whereNull('media_thumb_url')->orWhere('media_thumb_url', '');
      })
      ->update(['media_thumb_url' => $thumbUrl]);
  }

  private function buildPublishedMemoryExtra(Memory $memory, string $tableCode = ''): string
  {
    $items = $memory->mediaItems ?? collect();
    $photoCount = 0;
    $videoCount = 0;

    foreach ($items as $item) {
      if (($item->media_type ?? '') === 'video') $videoCount++;
      else $photoCount++;
    }

    $totalCount = $photoCount + $videoCount;
    if ($totalCount === 0) {
      $totalCount = 1;

      if ($memory->media_type === 'video') $videoCount = 1;
      else $photoCount = 1;
    }

    $kind = match (true) {
      $totalCount >= 2 => 'album',
      $videoCount > 0  => 'video',
      default          => 'photo',
    };

    $payload = [
      'kind'       => $kind,
      'totalCount' => $totalCount,
      'photoCount' => $photoCount,
      'videoCount' => $videoCount,
    ];

    $cleanTable = trim($tableCode);
    if ($cleanTable !== '') {
      $payload['tableCode'] = mb_strimwidth($cleanTable, 0, 60);
    }

    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $kind;
  }

  private function resolveActorAvatar(string $actorKey, string $actorDeviceId, string $requestOrigin = ''): string
  {
    if (!$actorKey && !$actorDeviceId) return '';

    $lock = DeviceLock::query()
      ->where(function ($q) use ($actorKey, $actorDeviceId): void {
        if ($actorKey) $q->orWhere('actor_key', $actorKey);
        if ($actorDeviceId) $q->orWhere('device_id', $actorDeviceId);
      })
      ->whereNotNull('avatar_path')
      ->latest('id')
      ->first(['avatar_path']);

    if (!$lock?->avatar_path) return '';

    try {
      $disk = config('xv.media_disk', 'public');
      $url = Storage::disk($disk)->url($lock->avatar_path);
      return $this->normalizeOriginUrl($url, $requestOrigin);
    } catch (\Throwable) { return ''; }
  }

  private function normalizeOriginUrl(string $url, string $requestOrigin): string
  {
    if ($url === '' || $requestOrigin === '') return $url;

    try {
      return app(UploadOperationHelper::class)->normalizeUrlForOrigin($url, $requestOrigin);
    } catch (\Throwable) { return $url; }
  }
}
