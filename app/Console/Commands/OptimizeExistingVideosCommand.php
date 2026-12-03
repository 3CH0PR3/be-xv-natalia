<?php

namespace App\Console\Commands;

use App\Jobs\GenerateVideoPlaybackVariantJob;
use App\Models\MemoryMediaItem;
use App\Support\Media\FfmpegVideoProcessor;
use App\Support\Storage\UploadOperationHelper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Inspecciona y normaliza videos existentes: mueve atomo moov (+faststart),
 * transcodifica >2K/HEVC/no-H264 a MP4 H.264 2K y genera variante 720p para feed.
 */
class OptimizeExistingVideosCommand extends Command
{
  protected $signature = 'xv:optimize-videos
    {--dry-run : Solo diagnosticar videos sin modificar almacenamiento ni BD}
    {--force : Regenerar variantes aunque ya existan}
    {--limit=0 : Maximo de items de video a procesar (0 = todos)}';

  protected $description = 'Normaliza videos existentes (+faststart, H.264 2K) y genera variantes ligeras 720p para reproduccion rapida.';

  public function handle(FfmpegVideoProcessor $ffmpeg, UploadOperationHelper $helper): int
  {
    if (!$ffmpeg->isAvailable()) {
      $this->error('FFmpeg no está disponible en este entorno.');

      return Command::FAILURE;
    }

    $dryRun = (bool) $this->option('dry-run');
    $force = (bool) $this->option('force');
    $limit = max(0, (int) $this->option('limit'));

    $query = MemoryMediaItem::with(['memory.event', 'memory.mediaItems', 'memory.deviceLock'])
      ->where('media_type', 'video')
      ->orderByDesc('created_at');

    if ($limit > 0) {
      $query->limit($limit);
    }

    $items = $query->get();
    $this->info("Inspeccionando {$items->count()} video(s)...");

    $normalized = 0;
    $variantsCreated = 0;
    $skipped = 0;

    foreach ($items as $item) {
      $diskName = $item->disk ?: (string) config('xv.media_disk', 'public');
      $disk = Storage::disk($diskName);
      if (!$item->file_path || !$disk->exists($item->file_path)) {
        $this->warn("SKIP #{$item->external_id}: archivo faltante ({$item->file_path}).");
        $skipped++;
        continue;
      }

      $driver = (string) (config("filesystems.disks.{$diskName}.driver") ?? 'local');
      $tmpSource = null;
      $tmpConverted = null;

      try {
        if ($driver === 'local') {
          $localSource = $disk->path($item->file_path);
        } else {
          $tmpSource = tempnam(sys_get_temp_dir(), 'xv_opt_src_');
          if ($tmpSource === false) {
            continue;
          }
          $in = $disk->readStream($item->file_path);
          $out = fopen($tmpSource, 'wb');
          if ($in === false || $out === false) {
            if (is_resource($in)) {
              fclose($in);
            }
            if (is_resource($out)) {
              fclose($out);
            }
            continue;
          }
          try {
            stream_copy_to_stream($in, $out);
          } finally {
            fclose($in);
            fclose($out);
          }
          $localSource = $tmpSource;
        }

        $probe = $ffmpeg->probeMetadata($localSource);
        $strategy = $ffmpeg->resolveVideoStrategy(basename($item->file_path), $item->mime_type, $probe);
        $sourceBytes = (int) (filesize($localSource) ?: $item->byte_size ?: 0);
        $needsVariant = $ffmpeg->needsFeedVariant($probe, $sourceBytes) && ($force || empty($item->optimized_path) || !$disk->exists($item->optimized_path));

        $this->line(sprintf(
          '[%s] %dx%d %s faststart=%s size=%.1fMB strategy=%s variantNeeded=%s',
          $item->external_id,
          (int) ($probe['width'] ?? 0),
          (int) ($probe['height'] ?? 0),
          (string) ($probe['videoCodec'] ?? '?'),
          ($probe['hasFastStart'] ?? null) === true ? 'yes' : (($probe['hasFastStart'] ?? null) === false ? 'NO' : '?'),
          $sourceBytes / 1048576,
          $strategy,
          $needsVariant ? 'yes' : 'no',
        ));

        if ($dryRun) {
          continue;
        }

        if ($strategy !== 'passthrough') {
          $tmpBase = tempnam(sys_get_temp_dir(), 'xv_opt_out_');
          $tmpConverted = $tmpBase !== false ? ($tmpBase . '.mp4') : null;
          if ($tmpBase !== false) {
            @unlink($tmpBase);
          }

          if (is_string($tmpConverted)) {
            $ok = $strategy === 'remux'
              ? $ffmpeg->remuxToMp4($localSource, $tmpConverted)
              : $ffmpeg->transcodeToMp4($localSource, $tmpConverted);
            if (!$ok && $strategy === 'remux') {
              $ok = $ffmpeg->transcodeToMp4($localSource, $tmpConverted);
            }

            if ($ok && is_file($tmpConverted)) {
              $newRel = preg_replace('/\.[^.\/]+$/', '', $item->file_path) . '.mp4';
              $oldRel = $item->file_path;
              if ($oldRel !== $newRel && $disk->exists($newRel)) {
                $disk->delete($newRel);
              }
              $stream = fopen($tmpConverted, 'rb');
              if ($stream !== false) {
                try {
                  $helper->writeStreamToDisk($disk, $diskName, $newRel, $stream, 'video/mp4');
                } finally {
                  fclose($stream);
                }
              }
              if ($oldRel !== $newRel && $disk->exists($oldRel)) {
                $disk->delete($oldRel);
              }

              $newBytes = (int) (filesize($tmpConverted) ?: 0);
              $newProbe = $ffmpeg->probeMetadata($tmpConverted);
              $item->update([
                'file_path' => $newRel,
                'mime_type' => 'video/mp4',
                'byte_size' => $newBytes,
                'video_width' => $newProbe['width'] ?? $item->video_width,
                'video_height' => $newProbe['height'] ?? $item->video_height,
                'video_codec' => $newProbe['videoCodec'] ?? $item->video_codec,
              ]);
              $normalized++;
            }
          }
        } else {
          $item->update([
            'video_width' => $probe['width'] ?? $item->video_width,
            'video_height' => $probe['height'] ?? $item->video_height,
            'video_codec' => $probe['videoCodec'] ?? $item->video_codec,
          ]);
        }

        if ($needsVariant) {
          GenerateVideoPlaybackVariantJob::dispatchSync($item->id, $force);
          $variantsCreated++;
        } elseif ($item->memory) {
          $helper->invalidateMemoryCaches($item->memory);
          $helper->broadcastMemoryChange($item->memory, null, false);
        }
      } finally {
        foreach ([$tmpSource, $tmpConverted] as $tmp) {
          if (is_string($tmp) && is_file($tmp)) {
            @unlink($tmp);
          }
        }
      }
    }

    $this->info("Listo. Normalizados={$normalized}, Variantes720p={$variantsCreated}, Omitidos={$skipped}.");

    return Command::SUCCESS;
  }
}
