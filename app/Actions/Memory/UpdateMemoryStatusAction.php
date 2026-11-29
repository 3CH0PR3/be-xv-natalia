<?php

namespace App\Actions\Memory;

use App\DTOs\Moderation\UpdateMemoryStatusData;
use App\Events\MemoryUpdated;
use App\Http\Resources\Api\V1\MemoryResource;
use App\Models\Memory;
use Illuminate\Support\Facades\DB;

class UpdateMemoryStatusAction
{
  public function execute(UpdateMemoryStatusData|string $dtoOrExternalId, ?string $status = null): Memory
  {
    $externalId = $dtoOrExternalId instanceof UpdateMemoryStatusData
      ? $dtoOrExternalId->externalId
      : $dtoOrExternalId;

    $targetStatus = $dtoOrExternalId instanceof UpdateMemoryStatusData
      ? $dtoOrExternalId->status
      : (string) $status;

    return DB::transaction(function () use ($externalId, $targetStatus): Memory {
      $memory = Memory::with('event')->where('external_id', $externalId)->lockForUpdate()->firstOrFail();

      $updateData = ['status' => $targetStatus];

      // Al aprobar, fijar published_at (si aún no tiene) y hot_score inicial.
      if ($targetStatus === Memory::STATUS_APPROVED) {
        if ($memory->published_at === null) {
          $updateData['published_at'] = now();
        }
        $updateData['hot_score'] = 1000 + (int) ($memory->engagement_score ?? 0);
      }

      $memory->update($updateData);
      $fresh = $memory->fresh(['mediaItems', 'reactions', 'comments.commentLikes']);

      DB::afterCommit(static function () use ($memory, $fresh): void {
        $payload = (new MemoryResource($fresh))->resolve();
        broadcast(new MemoryUpdated($memory->event->code, $payload))->toOthers();
      });

      return $fresh;
    });
  }
}
