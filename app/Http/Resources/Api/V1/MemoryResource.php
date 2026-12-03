<?php

namespace App\Http\Resources\Api\V1;

use App\Services\MemoryReactionCounterService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemoryResource extends JsonResource
{
  public function toArray(Request $request): array
  {
    $actorKey = $request->actorKey();
    $deviceId = $request->deviceId();

    $items = $this->relationLoaded('mediaItems')
      ? MemoryMediaItemResource::collection($this->mediaItems)->resolve($request)
      : [];
    $cover = $items[0] ?? null;
    $myChoice = $this->resolveReactionForViewer($actorKey, $deviceId);

    return [
      'id' => $this->external_id,
      'guestName' => $this->resolved_guest_name,
      'avatarUrl' => $this->deviceLock?->avatar_url ?: $this->resolved_avatar_url,
      'tableCode' => $this->table_code,
      'ownerDeviceId' => $this->owner_device_id ?? '',
      'ownerActorKey' => $this->owner_actor_key ?? '',
      'momentTag' => $this->moment_tag,
      'caption' => $this->caption ?? '',
      'mediaType' => $cover['mediaType'] ?? $this->media_type,
      'mediaBlobKey' => $cover['mediaBlobKey'] ?? '',
      'imageUrl' => $cover['imageUrl'] ?? '',
      'playbackUrl' => $cover['playbackUrl'] ?? '',
      'thumbUrl' => $cover['thumbUrl'] ?? '',
      'posterUrl' => $cover['posterUrl'] ?? '',
      'videoMeta' => $cover['videoMeta'] ?? null,
      'mediaItems' => $items,
      'status' => $this->status,
      'likes' => $this->id ? app(MemoryReactionCounterService::class)->getCounts($this->id, ['likes' => (int) ($this->likes_count ?? 0), 'fires' => (int) ($this->fires_count ?? 0), 'cheers' => (int) ($this->cheers_count ?? 0)])['likes'] : (int) ($this->likes_count ?? 0),
      'fires' => $this->id ? app(MemoryReactionCounterService::class)->getCounts($this->id, ['likes' => (int) ($this->likes_count ?? 0), 'fires' => (int) ($this->fires_count ?? 0), 'cheers' => (int) ($this->cheers_count ?? 0)])['fires'] : (int) ($this->fires_count ?? 0),
      'cheers' => $this->id ? app(MemoryReactionCounterService::class)->getCounts($this->id, ['likes' => (int) ($this->likes_count ?? 0), 'fires' => (int) ($this->fires_count ?? 0), 'cheers' => (int) ($this->cheers_count ?? 0)])['cheers'] : (int) ($this->cheers_count ?? 0),
      'shares' => $this->shares_count,
      'sharesCount' => $this->shares_count,
      'likedByMe' => $myChoice === 'likes',
      'firedByMe' => $myChoice === 'fires',
      'cheeredByMe' => $myChoice === 'cheers',
      'commentsCount' => $this->comments_count,
      'comments' => $this->relationLoaded('comments')
        ? MemoryCommentResource::collection($this->comments)->resolve($request)
        : [],
      'reactions' => $this->relationLoaded('reactions')
        ? $this->reactions->map(fn ($r) => [
            'id' => $r->id,
            'choice' => $r->choice,
            'actorKey' => $r->actor_key,
            'deviceId' => $r->device_id,
            'createdAt' => optional($r->created_at)->toIso8601String(),
          ])->values()->all()
        : [],
      'timestampMs' => $this->timestamp_ms,
      'createdAt' => optional($this->created_at)->toIso8601String(),
      'publishedAt' => optional($this->published_at)->toIso8601String(),
      'hotScore' => (int) ($this->hot_score ?? 0),
      'isEdited' => (bool) $this->caption_edited_at,
      'captionEditedAt' => optional($this->caption_edited_at)->toIso8601String(),
    ];
  }
}
