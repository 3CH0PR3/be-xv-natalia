<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GuestNotification;
use App\Support\Storage\UploadOperationHelper;
use App\Traits\Api\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
  use ApiResponser;

  public function index(Request $request): JsonResponse
  {
    $deviceId = $request->deviceId();
    $actorKey = $request->actorKey();
    $eventCode = $request->eventCode();
    $origin = rtrim((string) $request->getSchemeAndHttpHost(), '/');
    $helper = app(UploadOperationHelper::class);

    $mapper = static fn ($n) => [
      'id'               => $n->id,
      'type'             => $n->type,
      'actorName'        => $n->actor_name,
      'actorKey'         => $n->actor_key,
      'actorAvatarUrl'   => $helper->normalizeUrlForOrigin($n->actor_avatar_url ?? '', $origin),
      'memoryExternalId' => $n->memory_external_id,
      'memoryCaption'    => $n->memory_caption,
      'mediaThumbUrl'    => $helper->normalizeUrlForOrigin($n->media_thumb_url ?? '', $origin),
      'extra'            => $n->extra,
      'isRead'           => (bool) $n->is_read,
      'createdAt'        => $n->created_at?->toIso8601String(),
    ];

    // Globales: checkins y publicaciones nuevas (broadcast a todos)
    // El estado de lectura para broadcasts se gestiona localmente por dispositivo/navegador
    $global = GuestNotification::forEvent($eventCode)
      ->where('owner_device_id', 'broadcast')
      ->whereIn('type', ['checkin', 'memory'])
      ->orderByDesc('created_at')
      ->limit(30)
      ->get()
      ->map(static fn ($n) => tap($n, static fn ($x) => $x->is_read = false));

    if ($deviceId === '' && $actorKey === '') {
      $notifications = $global->map($mapper)->values();
      return $this->sendResponse(
        ['notifications' => $notifications->all(), 'unread' => 0],
        'Notificaciones globales.'
      );
    }

    // Privadas: reacciones y comentarios dirigidos al dueño
    $private = GuestNotification::forEvent($eventCode)
      ->forOwner($deviceId, $actorKey)
      ->whereIn('type', ['reaction', 'comment'])
      ->orderByDesc('created_at')
      ->limit(40)
      ->get();

    $notifications = $private->merge($global)
      ->sortByDesc('created_at')
      ->values()
      ->map($mapper);

    $unread = $notifications->where('isRead', false)->count();

    return $this->sendResponse(
      ['notifications' => $notifications->all(), 'unread' => $unread],
      'Notificaciones recuperadas.'
    );
  }

  public function markRead(Request $request, int|string $id): JsonResponse
  {
    $deviceId = (string) $request->header('X-Device-Id', '');
    $actorKey = (string) $request->header('X-Actor-Key', '');

    GuestNotification::where('id', $id)
      ->where(function ($q) use ($deviceId, $actorKey): void {
        $q->where('owner_device_id', 'broadcast')
          ->orWhere('owner_device_id', $deviceId)
          ->orWhere('owner_actor_key', $actorKey);
      })
      ->update(['is_read' => true]);

    return $this->sendResponse([], 'Notificación marcada como leída.');
  }

  public function markAllRead(Request $request): JsonResponse
  {
    $deviceId = (string) $request->header('X-Device-Id', '');
    $actorKey = (string) $request->header('X-Actor-Key', '');
    $eventCode = (string) config('xv.default_event_code', 'XV-NATALIA');

    // Solo marcar como leídas las notificaciones privadas del dueño (reacciones y comentarios).
    // Las broadcast (checkin/memory) son globales — no se tocan en el backend
    // para evitar que un dispositivo las marque leídas para todos los demás.
    GuestNotification::forEvent($eventCode)
      ->forOwner($deviceId, $actorKey)
      ->whereIn('type', ['reaction', 'comment'])
      ->unread()
      ->update(['is_read' => true]);

    return $this->sendResponse([], 'Todas las notificaciones marcadas como leidas.');
  }
}
