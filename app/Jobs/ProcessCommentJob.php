<?php

namespace App\Jobs;

use App\Actions\Notification\CreateGuestNotificationAction;
use App\Events\CommentCreated;
use App\Http\Resources\Api\V1\MemoryCommentResource;
use App\Models\Memory;
use App\Models\MemoryComment;
use App\Support\Cache\Keys\EventKeys;
use App\Traits\Cache\InvalidatesCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessCommentJob implements ShouldQueue
{
  use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, InvalidatesCache;

  public int $tries = 3;
  public int $timeout = 30;

  public function __construct(
    public int|string $commentId,
    public bool $shouldBroadcast = true
  ) {
    $this->queue = 'high';
  }

  public function handle(): void
  {
    $comment = MemoryComment::with(['deviceLock:id,guest_name,avatar_path,cover_path,actor_key,device_id,updated_at', 'memory.event', 'commentLikes'])->find($this->commentId);
    if (!$comment) {
      return;
    }

    $memory = $comment->memory;
    if (!$memory) {
      return;
    }

    $commentsCount = MemoryComment::where('memory_id', $memory->id)->count();
    $memory->update(['comments_count' => $commentsCount]);

    $this->forgetItem(EventKeys::memory($memory->external_id));
    $this->forgetItem(EventKeys::memoryComments($memory->id));
    $this->scanAndDelete(EventKeys::feedPattern($memory->event_id));

    if ($this->shouldBroadcast) {
      $eventCode = $memory->event?->code ?? config('xv.default_event_code', 'XV-NATALIA');
      $payload = (new MemoryCommentResource($comment))->resolve();

      broadcast(new CommentCreated($eventCode, $memory->external_id, $payload, $commentsCount));
    }

    // Notificación al dueño del recuerdo
    try {
      app(CreateGuestNotificationAction::class)->execute(
        type: 'comment',
        memory: $memory->loadMissing(['event', 'mediaItems']),
        actorName: (string) ($comment->deviceLock?->guest_name ?? 'Alguien'),
        actorKey: (string) ($comment->deviceLock?->actor_key ?? ''),
        actorDeviceId: (string) ($comment->deviceLock?->device_id ?? ''),
        extra: mb_strimwidth((string) ($comment->body ?? ''), 0, 120),
      );
    } catch (\Throwable $e) {
      Log::warning("[ProcessCommentJob] No se pudo crear notificacion para comment#{$this->commentId}: ".$e->getMessage());
    }
  }

  public function failed(\Throwable $exception): void
  {
    Log::error("ProcessCommentJob failed for comment #{$this->commentId}: " . $exception->getMessage(), [
      'exception' => $exception,
    ]);
  }
}
