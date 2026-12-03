<?php

namespace App\Jobs;

use App\Models\MemoryMediaItem;
use App\Support\Media\FfmpegVideoProcessor;
use App\Support\Storage\UploadOperationHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Genera la variante ligera de streaming (720p H.264 +faststart) para videos HD/2K,
 * preservando el maestro 2K en `file_path` y publicando `playbackUrl` sin bloquear la subida.
 */
class GenerateVideoPlaybackVariantJob implements ShouldQueue
{
  use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

  public int $tries = 2;
  public int $timeout = 420;

  public function __construct(
    public int|string $mediaItemId,
    public bool $force = false,
  ) {
    $this->queue = 'media-heavy';
  }

  public function handle(FfmpegVideoProcessor $ffmpeg, UploadOperationHelper $helper): void
  {
    $item = MemoryMediaItem::with(['memory.event', 'memory.mediaItems', 'memory.deviceLock'])->find($this->mediaItemId);
    if (!$item || $item->media_type !== 'video' || !$item->file_path) {
      return;
    }

    if (!$ffmpeg->isAvailable()) {
      return;
    }

    $diskName = $item->disk ?: (string) config('xv.media_disk', 'public');
    $disk = Storage::disk($diskName);
    if (!$disk->exists($item->file_path)) {
      return;
    }

    $driver = (string) (config("filesystems.disks.{$diskName}.driver") ?? 'local');
    $tmpSource = null;
    $tmpVariant = tempnam(sys_get_temp_dir(), 'xv_feed_');
    $tmpVariantMp4 = $tmpVariant !== false ? ($tmpVariant . '.mp4') : false;
    $tmpPoster = $tmpVariant !== false ? ($tmpVariant . '.jpg') : false;

    try {
      if ($driver === 'local') {
        $localSource = $disk->path($item->file_path);
      } else {
        $tmpSource = tempnam(sys_get_temp_dir(), 'xv_src_');
        if ($tmpSource === false) {
          return;
        }
        $read = $disk->readStream($item->file_path);
        if ($read === false) {
          return;
        }
        $write = fopen($tmpSource, 'wb');
        if ($write === false) {
          if (is_resource($read)) {
            fclose($read);
          }
          return;
        }
        try {
          stream_copy_to_stream($read, $write);
        } finally {
          if (is_resource($read)) {
            fclose($read);
          }
          fclose($write);
        }
        $localSource = $tmpSource;
      }

      if (!is_file($localSource)) {
        return;
      }

      clearstatcache(true, $localSource);
      $sourceBytes = (int) ($item->byte_size ?: filesize($localSource) ?: 0);
      $probe = $ffmpeg->probeMetadata($localSource);
      if (empty($probe['hasVideo'])) {
        return;
      }

      $updates = [
        'video_width' => $probe['width'] ?? $item->video_width,
        'video_height' => $probe['height'] ?? $item->video_height,
        'video_codec' => $probe['videoCodec'] ?? $item->video_codec,
      ];

      if (empty($item->poster_path) && is_string($tmpPoster)) {
        if ($ffmpeg->extractPosterJpg($localSource, $tmpPoster)) {
          $dir = trim(dirname($item->file_path), '.');
          $posterRel = ($dir !== '' ? "{$dir}/" : '') . pathinfo($item->file_path, PATHINFO_FILENAME) . '-poster.jpg';
          $posterStream = fopen($tmpPoster, 'rb');
          if ($posterStream !== false) {
            try {
              $helper->writeStreamToDisk($disk, $diskName, $posterRel, $posterStream, 'image/jpeg');
              $updates['poster_path'] = $posterRel;
            } finally {
              fclose($posterStream);
            }
          }
        }
      }

      $alreadyHasVariant = !$this->force && !empty($item->optimized_path) && $disk->exists($item->optimized_path);
      if (!$alreadyHasVariant && is_string($tmpVariantMp4) && $ffmpeg->needsFeedVariant($probe, $sourceBytes)) {
        if ($ffmpeg->transcodeFeedVariant($localSource, $tmpVariantMp4)) {
          clearstatcache(true, $tmpVariantMp4);
          $variantBytes = (int) (filesize($tmpVariantMp4) ?: 0);
          $isSubstantiallySmaller = $variantBytes > 0 && ($sourceBytes <= 0 || $variantBytes < (int) floor($sourceBytes * 0.94));
          $wasAbove720p = max((int) ($probe['width'] ?? 0), (int) ($probe['height'] ?? 0)) > FfmpegVideoProcessor::FEED_VIDEO_LONG_EDGE;

          if ($variantBytes > 0 && ($isSubstantiallySmaller || $wasAbove720p)) {
            $dir = trim(dirname($item->file_path), '.');
            $baseName = pathinfo($item->file_path, PATHINFO_FILENAME);
            $variantRel = ($dir !== '' ? "{$dir}/" : '') . "{$baseName}-720p.mp4";
            if ($disk->exists($variantRel)) {
              $disk->delete($variantRel);
            }

            $variantStream = fopen($tmpVariantMp4, 'rb');
            if ($variantStream !== false) {
              try {
                $helper->writeStreamToDisk($disk, $diskName, $variantRel, $variantStream, 'video/mp4');
                $updates['optimized_path'] = $variantRel;
                $updates['optimized_byte_size'] = $variantBytes;
              } finally {
                fclose($variantStream);
              }
            }
          }
        }
      }

      $dirty = array_filter($updates, static fn ($v, $k) => $item->getAttribute($k) !== $v, ARRAY_FILTER_USE_BOTH);
      if (!empty($dirty)) {
        $item->update($dirty);
        if ($item->memory) {
          $helper->invalidateMemoryCaches($item->memory);
          $helper->broadcastMemoryChange($item->memory, null, false);
        }
      }
    } finally {
      foreach ([$tmpSource, $tmpVariant, $tmpVariantMp4, $tmpPoster] as $tmpFile) {
        if (is_string($tmpFile) && is_file($tmpFile)) {
          @unlink($tmpFile);
        }
      }
    }
  }

  public function failed(\Throwable $exception): void
  {
    Log::warning("[VideoVariant] GenerateVideoPlaybackVariantJob failed for media #{$this->mediaItemId}", [
      'error' => $exception->getMessage(),
    ]);
  }
}
