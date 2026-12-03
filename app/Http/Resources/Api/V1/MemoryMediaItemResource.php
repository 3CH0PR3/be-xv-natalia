<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\MemoryMediaItem */
class MemoryMediaItemResource extends JsonResource
{
  public function toArray(Request $request): array
  {
    $urls = $this->publicUrls();

    return [
      'id' => $this->external_id,
      'mediaType' => $this->media_type,
      'mediaBlobKey' => $this->media_blob_key ?? '',
      'imageUrl' => $urls['imageUrl'],
      'playbackUrl' => $urls['playbackUrl'] ?? '',
      'thumbUrl' => $urls['thumbUrl'],
      'posterUrl' => $urls['posterUrl'],
      'videoMeta' => $this->media_type === 'video' ? [
        'width' => $this->video_width ? (int) $this->video_width : null,
        'height' => $this->video_height ? (int) $this->video_height : null,
        'codec' => $this->video_codec ?: null,
        'byteSize' => (int) ($this->byte_size ?? 0),
        'optimizedByteSize' => $this->optimized_byte_size ? (int) $this->optimized_byte_size : null,
        'hasOptimizedVariant' => !empty($urls['playbackUrl']),
      ] : null,
    ];
  }
}
