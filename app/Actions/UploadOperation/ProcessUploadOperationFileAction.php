<?php

namespace App\Actions\UploadOperation;

use App\Actions\Notification\CreateGuestNotificationAction;
use App\Jobs\GenerateVideoPlaybackVariantJob;
use App\Models\Event;
use App\Models\Memory;
use App\Models\MemoryMediaItem;
use App\Models\UploadOperation;
use App\Models\UploadOperationFile;
use App\Support\Media\FfmpegVideoProcessor;
use App\Support\Storage\UploadOperationHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final readonly class ProcessUploadOperationFileAction
{
  public function __construct(
    private UploadOperationHelper $helper,
    private MarkOperationFileFailedAction $markFailedAction,
    private FfmpegVideoProcessor $ffmpeg,
  ) {}

  public function execute(int|string $uploadOperationFileId): void
  {
    $file = UploadOperationFile::with(['operation.event', 'operation.deviceLock'])->find($uploadOperationFileId);
    if (!$file || !$file->operation) return;
    if ($file->status === UploadOperationFile::STATUS_COMPLETED && $file->memory_media_item_id) return;

    $operation = $file->operation;
    $event = $operation->event;
    if (!$event) {
      $this->markFailedAction->executeById($file->id, 'EVENT_MISSING', 'Evento asociado no encontrado.');
      return;
    }

    $alreadyCompleted = DB::transaction(function () use ($operation, $file): bool {
      $lockedOp = UploadOperation::where('id', $operation->id)->lockForUpdate()->firstOrFail();
      $lockedFile = UploadOperationFile::where('id', $file->id)->lockForUpdate()->firstOrFail();

      if ($lockedFile->status === UploadOperationFile::STATUS_COMPLETED && $lockedFile->memory_media_item_id) return true;

      $lockedFile->update(['status' => UploadOperationFile::STATUS_PROCESSING]);
      $refreshedBefore = $this->helper->recalculateOperation($lockedOp);
      $changedFile = $refreshedBefore->files->firstWhere('id', $lockedFile->id);

      DB::afterCommit(function () use ($refreshedBefore, $changedFile): void {
        $this->helper->broadcastOperation($refreshedBefore, false, $changedFile);
      });

      return false;
    });

    if ($alreadyCompleted) return;

    $file->refresh();
    $operation->refresh();

    $targetDiskName = $file->disk ?: (string) config('xv.media_disk', 'public');
    $targetDisk = Storage::disk($targetDiskName);
    $driver = (string) ($targetDisk->getConfig()['driver'] ?? 'local');
    $stagingPath = $this->helper->stagingPathFor($event, $operation, $file);
    $chunkDir = $this->helper->chunkDirFor($event, $operation, $file);

    $receivedIndices = $file->receivedChunksList();
    if (count($receivedIndices) < $file->total_chunks) {
      throw new \RuntimeException(
        "Faltan fragmentos por recibir para \"{$file->original_name}\" (" . count($receivedIndices) . "/{$file->total_chunks})."
      );
    }

    $overrideExt = null;
    $resolvedMime = $file->mime_type;
    $generatedPosterPath = null;
    $videoProbe = [];
    $hasChunkParts = $targetDisk->directoryExists($chunkDir)
      || $targetDisk->exists($this->helper->chunkPartPathFor($event, $operation, $file, 0));

    $singleChunkPath = ((int) $file->total_chunks === 1 && $hasChunkParts)
      ? $this->helper->chunkPartPathFor($event, $operation, $file, 0)
      : null;

    if ($file->media_type === 'image' && $singleChunkPath !== null && $targetDisk->exists($singleChunkPath)) {
      $assembledSize = (int) $targetDisk->size($singleChunkPath);
      if ($assembledSize <= 0 || ($file->byte_size > 0 && $assembledSize < $file->byte_size)) {
        throw new \RuntimeException(
          "El archivo ensamblado \"{$file->original_name}\" quedó incompleto ({$assembledSize}/{$file->byte_size} bytes)."
        );
      }

      $signature = $this->helper->detectImageSignature($targetDiskName, $singleChunkPath);
      if ($signature !== null) {
        if (!empty($signature['forbidden'])) {
          $targetDisk->delete($singleChunkPath);
          $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
          $this->markFailedAction->executeById($file->id, 'INVALID_MEDIA_TYPE', 'El formato GIF no está permitido.');

          return;
        }
        if (!$signature['webRenderable']) {
          $targetDisk->delete($singleChunkPath);
          $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
          $this->markFailedAction->executeById(
            $file->id,
            'UNSUPPORTED_IMAGE_ENCODING',
            "La imagen \"{$file->original_name}\" está en formato HEIC/RAW sin convertir y no es compatible con la web."
          );

          return;
        }
        $overrideExt = $signature['ext'];
        $resolvedMime = $signature['mime'];
      }

      $finalPath = $this->helper->finalPathFor($event, $operation, $file, $overrideExt);
      if ($targetDisk->exists($finalPath)) {
        $targetDisk->delete($finalPath);
      }
      $targetDisk->move($singleChunkPath, $finalPath);
    } elseif ($driver !== 'local' && $hasChunkParts) {
      $remoteOutcome = $this->assembleAndFinalizeRemoteChunks($file, $event, $operation, $targetDisk, $targetDiskName, $resolvedMime);
      if ($remoteOutcome['failed'] === true) {
        return;
      }
      $assembledSize = $remoteOutcome['byteSize'];
      $resolvedMime = $remoteOutcome['resolvedMime'];
      $generatedPosterPath = $remoteOutcome['posterPath'];
      $finalPath = $remoteOutcome['finalPath'];
      $videoProbe = $remoteOutcome['videoProbe'] ?? [];
    } else {
      if ($hasChunkParts) {
        $assembledSize = $this->assembleFromChunkParts($file, $event, $operation, $targetDisk, $targetDiskName, $stagingPath);
      } elseif ($targetDisk->exists($stagingPath)) {
        $assembledSize = (int) $targetDisk->size($stagingPath);
      } else {
        $assembledSize = $this->assembleFromLegacyParts($file, $targetDisk, $targetDiskName, $stagingPath);
      }

      if ($assembledSize <= 0 || ($file->byte_size > 0 && $assembledSize < $file->byte_size)) {
        throw new \RuntimeException(
          "El archivo ensamblado \"{$file->original_name}\" quedó incompleto ({$assembledSize}/{$file->byte_size} bytes)."
        );
      }

      if ($file->media_type === 'image') {
        $signature = $this->helper->detectImageSignature($targetDiskName, $stagingPath);
        if ($signature !== null) {
          if (!empty($signature['forbidden'])) {
            $targetDisk->delete($stagingPath);
            $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
            $this->markFailedAction->executeById($file->id, 'INVALID_MEDIA_TYPE', 'El formato GIF no está permitido.');

            return;
          }
          if (!$signature['webRenderable']) {
            $targetDisk->delete($stagingPath);
            $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
            $this->markFailedAction->executeById(
              $file->id,
              'UNSUPPORTED_IMAGE_ENCODING',
              "La imagen \"{$file->original_name}\" está en formato HEIC/RAW sin convertir y no es compatible con la web."
            );

            return;
          }
          $overrideExt = $signature['ext'];
          $resolvedMime = $signature['mime'];
        }
      } elseif ($file->media_type === 'video') {
        $videoOutcome = $this->processVideoWithFfmpeg($targetDisk, $targetDiskName, $stagingPath, $event, $operation, $file);
        if (!empty($videoOutcome['failed'])) {
          return;
        }
        $overrideExt = $videoOutcome['overrideExt'];
        if ($videoOutcome['resolvedMime'] !== null) {
          $resolvedMime = $videoOutcome['resolvedMime'];
        }
        if ($videoOutcome['byteSize'] !== null) {
          $assembledSize = $videoOutcome['byteSize'];
        }
        $generatedPosterPath = $videoOutcome['posterPath'];
        $videoProbe = $videoOutcome['videoProbe'] ?? [];
      }

      $finalPath = $this->helper->finalPathFor($event, $operation, $file, $overrideExt);
      if ($targetDisk->exists($finalPath)) {
        $targetDisk->delete($finalPath);
      }
      $targetDisk->move($stagingPath, $finalPath);
    }

    $thumbPath = $file->media_type === 'image' ? $finalPath : null;

    DB::transaction(function () use (
      $operation,
      $file,
      $event,
      $targetDiskName,
      $finalPath,
      $thumbPath,
      $generatedPosterPath,
      $resolvedMime,
      $assembledSize,
      $videoProbe
    ): void {
      $lockedOp = UploadOperation::where('id', $operation->id)->lockForUpdate()->firstOrFail();
      $lockedFile = UploadOperationFile::where('id', $file->id)->lockForUpdate()->firstOrFail();

      if ($lockedFile->status === UploadOperationFile::STATUS_COMPLETED && $lockedFile->memory_media_item_id) {
        return;
      }

      $isNewMemory = false;
      $memory = $lockedOp->memory_id ? Memory::find($lockedOp->memory_id) : null;
      if (!$memory) {
        $memory = Memory::where('external_id', $lockedOp->memory_external_id)->first();
      }

      if (!$memory) {
        $memory = Memory::create([
          'external_id' => $lockedOp->memory_external_id,
          'event_id' => $event->id,
          'event_table_id' => $lockedOp->event_table_id,
          'device_lock_id' => $lockedOp->device_lock_id,
          'guest_name' => $lockedOp->guest_name,
          'table_code' => $lockedOp->table_code,
          'owner_device_id' => $lockedOp->owner_device_id,
          'owner_actor_key' => $lockedOp->owner_actor_key,
          'moment_tag' => $lockedOp->moment_tag ?: 'Fiesta en Vivo',
          'caption' => $lockedOp->caption ?? '',
          'media_type' => $lockedFile->media_type,
          'status' => Memory::STATUS_APPROVED,
          'timestamp_ms' => (int) round(microtime(true) * 1000),
        ]);
        $isNewMemory = true;
      }

      if ((string) $lockedOp->memory_id !== (string) $memory->id) {
        $lockedOp->update(['memory_id' => $memory->id]);
      }

      $resolvedPosterPath = $lockedFile->poster_path ?: $generatedPosterPath;

      $mediaItem = MemoryMediaItem::firstOrCreate(
        [
          'memory_id' => $memory->id,
          'external_id' => $lockedFile->file_key,
        ],
        [
          'media_blob_key' => '',
          'media_type' => $lockedFile->media_type,
          'disk' => $targetDiskName,
          'file_path' => $finalPath,
          'thumb_path' => $lockedFile->media_type === 'image' ? $thumbPath : null,
          'poster_path' => $resolvedPosterPath,
          'mime_type' => $resolvedMime,
          'byte_size' => $assembledSize,
          'video_width' => isset($videoProbe['width']) ? (int) $videoProbe['width'] : null,
          'video_height' => isset($videoProbe['height']) ? (int) $videoProbe['height'] : null,
          'video_codec' => isset($videoProbe['videoCodec']) ? (string) $videoProbe['videoCodec'] : null,
          'sort_order' => $lockedFile->sort_order,
        ]
      );

      $shouldGenerateFeedVariant = $lockedFile->media_type === 'video'
        && $this->ffmpeg->isEnabled()
        && ($assembledSize >= 65536 || ($videoProbe['hasFastStart'] ?? null) !== null)
        && $this->ffmpeg->needsFeedVariant($videoProbe, $assembledSize);

      $coverMediaType = $memory->mediaItems()->orderBy('sort_order')->value('media_type');
      if ($coverMediaType && $memory->media_type !== $coverMediaType) {
        $memory->update(['media_type' => $coverMediaType]);
      }

      $lockedFile->update([
        'memory_media_item_id' => $mediaItem->id,
        'mime_type' => $resolvedMime,
        'byte_size' => $assembledSize,
        'poster_path' => $resolvedPosterPath,
        'status' => UploadOperationFile::STATUS_COMPLETED,
        'final_path' => $finalPath,
        'uploaded_bytes' => $assembledSize,
        'processed_at' => now(),
        'error_code' => null,
        'error_message' => null,
      ]);

      $memory->touch();
      $freshOp = $this->helper->recalculateOperation($lockedOp);
      $completedFile = $freshOp->files->firstWhere('id', $lockedFile->id);

      DB::afterCommit(function () use ($freshOp, $completedFile, $memory, $event, $lockedOp, $lockedFile, $targetDiskName, $isNewMemory, $mediaItem, $shouldGenerateFeedVariant): void {
        $this->helper->deleteChunkDirectory($targetDiskName, $event, $lockedOp, $lockedFile);
        if ($lockedFile->temp_dir) {
          Storage::disk(UploadOperationHelper::CHUNK_DISK)->deleteDirectory($lockedFile->temp_dir);
        }
        $this->helper->clearRedisChunkKeys($lockedFile->id);
        $this->helper->invalidateMemoryCaches($memory);
        $this->helper->broadcastOperation($freshOp, false, $completedFile);
        $this->helper->broadcastMemoryChange($memory, $freshOp->request_origin, $isNewMemory);

        if ($shouldGenerateFeedVariant) {
          GenerateVideoPlaybackVariantJob::dispatch($mediaItem->id);
        }

        try {
          app(CreateGuestNotificationAction::class)->publishForCompletedOperation($freshOp);
        } catch (\Throwable $e) {
          Log::warning('[UploadOperation] Non-fatal notification broadcast error', [
            'operation_key' => $freshOp->operation_key,
            'error' => $e->getMessage(),
          ]);
        }
      });
    });
  }

  public function cleanupFailedStaging(int|string $uploadOperationFileId): void
  {
    $file = UploadOperationFile::with('operation.event')->find($uploadOperationFileId);
    if (!$file || !$file->operation || !$file->operation->event) {
      return;
    }
    $targetDiskName = $file->disk ?: (string) config('xv.media_disk', 'public');
    $stagingPath = $this->helper->stagingPathFor($file->operation->event, $file->operation, $file);
    $disk = Storage::disk($targetDiskName);
    if ($disk->exists($stagingPath)) {
      $disk->delete($stagingPath);
    }
    if ($disk->exists($stagingPath . '.mp4')) {
      $disk->delete($stagingPath . '.mp4');
    }
    $this->helper->deleteChunkDirectory($targetDiskName, $file->operation->event, $file->operation, $file);
    if ($file->temp_dir) {
      Storage::disk(UploadOperationHelper::CHUNK_DISK)->deleteDirectory($file->temp_dir);
    }
  }

  private function processVideoWithFfmpeg(
    $targetDisk,
    string $targetDiskName,
    string $stagingPath,
    Event $event,
    UploadOperation $operation,
    UploadOperationFile $file,
  ): array {
    $result = [
      'failed' => false,
      'overrideExt' => null,
      'resolvedMime' => null,
      'byteSize' => null,
      'posterPath' => null,
      'videoProbe' => [],
    ];

    if (!$this->ffmpeg->isAvailable()) {
      return $result;
    }

    $stagingAbs = $targetDisk->path($stagingPath);
    $transcodedAbs = $targetDisk->path($stagingPath . '.mp4');

    $ffmpegOutcome = $this->runFfmpegOnLocalPath(
      stagingAbs: $stagingAbs,
      onConverted: function (string $convertedAbs) use ($targetDisk, $stagingPath, &$result): ?string {
        $targetDisk->delete($stagingPath);
        $targetDisk->move($stagingPath . '.mp4', $stagingPath);
        $result['overrideExt'] = 'mp4';
        $result['resolvedMime'] = 'video/mp4';
        $result['byteSize'] = (int) $targetDisk->size($stagingPath);

        return $targetDisk->path($stagingPath);
      },
      posterTargetFor: static fn (string $posterRel): string => $targetDisk->path($posterRel),
      onPosterReady: static function (string $posterRel) use (&$result): void {
        $result['posterPath'] = $posterRel;
      },
      convertedAbs: $transcodedAbs,
      event: $event,
      operation: $operation,
      file: $file,
    );

    if (!empty($ffmpegOutcome['failed'])) {
      $targetDisk->delete($stagingPath);
      if ($targetDisk->exists($stagingPath . '.mp4')) {
        $targetDisk->delete($stagingPath . '.mp4');
      }
      $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
      $this->markFailedAction->executeById(
        $file->id,
        (string) ($ffmpegOutcome['errorCode'] ?: 'VIDEO_TRANSCODE_FAILED'),
        (string) ($ffmpegOutcome['errorMessage'] ?: "No se pudo procesar el video \"{$file->original_name}\".")
      );

      return ['failed' => true];
    }

    $result['videoProbe'] = $ffmpegOutcome['probe'] ?? [];

    return $result;
  }

  private function assembleAndFinalizeRemoteChunks(
    UploadOperationFile $file,
    Event $event,
    UploadOperation $operation,
    $targetDisk,
    string $targetDiskName,
    string $initialMime,
  ): array {
    $tmpLocal = tempnam(sys_get_temp_dir(), 'xv_op_');
    $tmpConverted = $tmpLocal !== false ? ($tmpLocal . '.mp4') : false;
    $tmpPoster = $tmpLocal !== false ? ($tmpLocal . '.jpg') : false;
    if ($tmpLocal === false) {
      throw new \RuntimeException('No se pudo asignar archivo temporal para ensamblar la multimedia.');
    }

    try {
      $outHandle = fopen($tmpLocal, 'wb');
      if ($outHandle === false) {
        throw new \RuntimeException('No se pudo abrir flujo temporal de escritura.');
      }

      try {
        $this->concatenateChunkStreams($file, $event, $operation, $targetDisk, $outHandle);
      } finally {
        fclose($outHandle);
      }

      clearstatcache(true, $tmpLocal);
      $assembledSize = (int) (filesize($tmpLocal) ?: 0);
      if ($assembledSize <= 0 || ($file->byte_size > 0 && $assembledSize < $file->byte_size)) {
        throw new \RuntimeException(
          "El archivo ensamblado \"{$file->original_name}\" quedó incompleto ({$assembledSize}/{$file->byte_size} bytes)."
        );
      }

      $overrideExt = null;
      $resolvedMime = $initialMime;
      $posterPath = null;
      $localFinalPath = $tmpLocal;
      $videoProbe = [];

      if ($file->media_type === 'image') {
        $signature = $this->helper->detectImageSignatureFromLocalPath($tmpLocal);
        if ($signature !== null) {
          if (!empty($signature['forbidden'])) {
            $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
            $this->markFailedAction->executeById($file->id, 'INVALID_MEDIA_TYPE', 'El formato GIF no está permitido.');

            return ['failed' => true];
          }
          if (!$signature['webRenderable']) {
            $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
            $this->markFailedAction->executeById(
              $file->id,
              'UNSUPPORTED_IMAGE_ENCODING',
              "La imagen \"{$file->original_name}\" está en formato HEIC/RAW sin convertir y no es compatible con la web."
            );

            return ['failed' => true];
          }
          $overrideExt = $signature['ext'];
          $resolvedMime = $signature['mime'];
        }
      } elseif ($file->media_type === 'video' && $this->ffmpeg->isAvailable()) {
        $ffmpegOutcome = $this->runFfmpegOnLocalPath(
          stagingAbs: $tmpLocal,
          onConverted: static function (string $convertedPath) use (&$overrideExt, &$resolvedMime, &$assembledSize, &$localFinalPath): ?string {
            $overrideExt = 'mp4';
            $resolvedMime = 'video/mp4';
            $assembledSize = (int) (filesize($convertedPath) ?: $assembledSize);
            $localFinalPath = $convertedPath;

            return $convertedPath;
          },
          posterTargetFor: static fn (): string => (string) $tmpPoster,
          onPosterReady: function (string $posterRel) use ($targetDisk, $targetDiskName, $tmpPoster, &$posterPath): void {
            if (!is_string($tmpPoster) || !is_file($tmpPoster)) {
              return;
            }
            $posterStream = fopen($tmpPoster, 'rb');
            if ($posterStream !== false) {
              try {
                $this->helper->writeStreamToDisk($targetDisk, $targetDiskName, $posterRel, $posterStream, 'image/jpeg');
                $posterPath = $posterRel;
              } finally {
                fclose($posterStream);
              }
            }
          },
          convertedAbs: (string) $tmpConverted,
          event: $event,
          operation: $operation,
          file: $file,
        );

        if (!empty($ffmpegOutcome['failed'])) {
          $this->helper->deleteChunkDirectory($targetDiskName, $event, $operation, $file);
          $this->markFailedAction->executeById(
            $file->id,
            (string) ($ffmpegOutcome['errorCode'] ?: 'VIDEO_TRANSCODE_FAILED'),
            (string) ($ffmpegOutcome['errorMessage'] ?: "No se pudo procesar el video \"{$file->original_name}\".")
          );

          return ['failed' => true];
        }

        $videoProbe = $ffmpegOutcome['probe'] ?? [];
      }

      $finalPath = $this->helper->finalPathFor($event, $operation, $file, $overrideExt);
      if ($targetDisk->exists($finalPath)) {
        $targetDisk->delete($finalPath);
      }

      $readStream = fopen($localFinalPath, 'rb');
      if ($readStream === false) {
        throw new \RuntimeException("No se pudo leer el archivo ensamblado de \"{$file->original_name}\".");
      }
      $contentType = trim((string) ($resolvedMime ?: ($file->media_type === 'video' ? 'video/mp4' : 'application/octet-stream')));
      try {
        $this->helper->writeStreamToDisk($targetDisk, $targetDiskName, $finalPath, $readStream, $contentType);
      } finally {
        fclose($readStream);
      }

      return [
        'failed' => false,
        'byteSize' => $assembledSize,
        'resolvedMime' => $resolvedMime,
        'posterPath' => $posterPath,
        'finalPath' => $finalPath,
        'videoProbe' => $videoProbe,
      ];
    } finally {
      foreach ([$tmpLocal, $tmpConverted, $tmpPoster] as $tmpFile) {
        if (is_string($tmpFile) && is_file($tmpFile)) {
          @unlink($tmpFile);
        }
      }
    }
  }

  private function runFfmpegOnLocalPath(
    string $stagingAbs,
    callable $onConverted,
    callable $posterTargetFor,
    callable $onPosterReady,
    string $convertedAbs,
    Event $event,
    UploadOperation $operation,
    UploadOperationFile $file,
  ): array {
    $probe = $this->ffmpeg->probeMetadata($stagingAbs);
    $strategy = $this->ffmpeg->resolveVideoStrategy($file->original_name, $file->mime_type, $probe);

    $converted = false;
    if ($strategy === 'transcode') {
      $converted = $this->ffmpeg->transcodeToMp4($stagingAbs, $convertedAbs);
    } elseif ($strategy === 'remux') {
      $converted = $this->ffmpeg->remuxToMp4($stagingAbs, $convertedAbs);
      if (!$converted && !empty($probe['hasVideo'])) {
        $converted = $this->ffmpeg->transcodeToMp4($stagingAbs, $convertedAbs);
      }
    }

    if (
      $strategy === 'transcode'
      && !$converted
      && !empty($probe['hasVideo'])
      && (
        $this->ffmpeg->exceedsMaxResolution($probe['width'] ?? null, $probe['height'] ?? null)
        || strtolower((string) ($probe['videoCodec'] ?? '')) !== 'h264'
      )
    ) {
      return [
        'failed' => true,
        'errorCode' => 'VIDEO_TRANSCODE_FAILED',
        'errorMessage' => "El video \"{$file->original_name}\" requiere conversión a H.264 2K y no pudo convertirse en el servidor.",
        'probe' => $probe,
      ];
    }

    if ($converted && is_file($convertedAbs)) {
      $nextStaging = $onConverted($convertedAbs);
      if (is_string($nextStaging) && $nextStaging !== '') {
        $stagingAbs = $nextStaging;
        $probe = $this->ffmpeg->probeMetadata($stagingAbs);
      }
    }

    $currentPosterPath = UploadOperationFile::where('id', $file->id)->value('poster_path');
    if (!$currentPosterPath && !empty($probe['hasVideo'])) {
      $posterRel = "memories/{$event->code}/{$operation->memory_external_id}/posters/{$file->file_key}.jpg";
      $posterAbs = $posterTargetFor($posterRel);
      if ($this->ffmpeg->extractPosterJpg($stagingAbs, $posterAbs)) {
        $onPosterReady($posterRel);
      }
    }

    return [
      'failed' => false,
      'probe' => $probe,
    ];
  }

  private function concatenateChunkStreams(
    UploadOperationFile $file,
    Event $event,
    UploadOperation $operation,
    $targetDisk,
    $outHandle,
  ): void {
    for ($idx = 0; $idx < $file->total_chunks; $idx++) {
      $partPath = $this->helper->chunkPartPathFor($event, $operation, $file, $idx);
      if (!$targetDisk->exists($partPath)) {
        throw new \RuntimeException("Falta el fragmento #{$idx} para \"{$file->original_name}\".");
      }
      $inStream = $targetDisk->readStream($partPath);
      if ($inStream === false) {
        throw new \RuntimeException("No se pudo leer el fragmento #{$idx} de \"{$file->original_name}\".");
      }
      try {
        stream_copy_to_stream($inStream, $outHandle);
      } finally {
        if (is_resource($inStream)) {
          fclose($inStream);
        }
      }
    }
  }

  private function assembleFromChunkParts(
    UploadOperationFile $file,
    Event $event,
    UploadOperation $operation,
    $targetDisk,
    string $targetDiskName,
    string $stagingPath,
  ): int {
    $driver = $targetDisk->getConfig()['driver'] ?? 'local';
    if ($driver === 'local') {
      $absStaging = $targetDisk->path($stagingPath);
      $parentDir = dirname($absStaging);
      if (!is_dir($parentDir)) {
        @mkdir($parentDir, 0775, true);
      }

      $outHandle = fopen($absStaging, 'wb');
      if ($outHandle === false) {
        throw new \RuntimeException('No se pudo abrir archivo temporal para ensamblar fragmentos.');
      }

      try {
        $this->concatenateChunkStreams($file, $event, $operation, $targetDisk, $outHandle);
        fflush($outHandle);
      } finally {
        fclose($outHandle);
      }

      clearstatcache(true, $absStaging);

      return (int) (filesize($absStaging) ?: 0);
    }

    $tmpMerged = tempnam(sys_get_temp_dir(), 'xv_op_');
    if ($tmpMerged === false) {
      throw new \RuntimeException('No se pudo asignar archivo temporal para ensamblar la multimedia.');
    }

    try {
      $outHandle = fopen($tmpMerged, 'wb');
      if ($outHandle === false) {
        throw new \RuntimeException('No se pudo abrir flujo temporal de escritura.');
      }

      try {
        $this->concatenateChunkStreams($file, $event, $operation, $targetDisk, $outHandle);
      } finally {
        fclose($outHandle);
      }

      clearstatcache(true, $tmpMerged);
      $assembledSize = (int) (filesize($tmpMerged) ?: 0);
      $readMerged = fopen($tmpMerged, 'rb');
      if ($readMerged === false) {
        throw new \RuntimeException("No se pudo leer el archivo ensamblado de \"{$file->original_name}\".");
      }
      try {
        $this->helper->writeStreamToDisk(
          $targetDisk,
          $targetDiskName,
          $stagingPath,
          $readMerged,
          $file->mime_type ?: 'application/octet-stream',
        );
      } finally { fclose($readMerged); }

      return $assembledSize;
    } finally {
      if (is_file($tmpMerged)) @unlink($tmpMerged);
    }
  }

  private function assembleFromLegacyParts(UploadOperationFile $file, $targetDisk, string $targetDiskName, string $finalPath): int
  {
    $chunkDisk = Storage::disk(UploadOperationHelper::CHUNK_DISK);
    $tmpMerged = tempnam(sys_get_temp_dir(), 'xv_op_');
    if ($tmpMerged === false) {
      throw new \RuntimeException('No se pudo asignar archivo temporal para ensamblar la multimedia.');
    }

    try {
      $outHandle = fopen($tmpMerged, 'wb');
      if ($outHandle === false) {
        throw new \RuntimeException('No se pudo abrir flujo temporal de escritura.');
      }

      try {
        for ($idx = 0; $idx < $file->total_chunks; $idx++) {
          $chunkPath = "{$file->temp_dir}/chunks/{$idx}.part";
          if (!$chunkDisk->exists($chunkPath)) {
            throw new \RuntimeException("Falta el fragmento #{$idx} para \"{$file->original_name}\".");
          }
          $inStream = $chunkDisk->readStream($chunkPath);
          if ($inStream === false) {
            throw new \RuntimeException("No se pudo leer el fragmento #{$idx} de \"{$file->original_name}\".");
          }
          try {
            stream_copy_to_stream($inStream, $outHandle);
          } finally {
            if (is_resource($inStream)) fclose($inStream);
          }
        }
      } finally { fclose($outHandle); }

      clearstatcache(true, $tmpMerged);
      $assembledSize = (int) (filesize($tmpMerged) ?: 0);
      if ($assembledSize <= 0) {
        throw new \RuntimeException("El archivo ensamblado \"{$file->original_name}\" quedó vacío (0 bytes).");
      }

      $readMerged = fopen($tmpMerged, 'rb');
      if ($readMerged === false) {
        throw new \RuntimeException("No se pudo leer el archivo ensamblado de \"{$file->original_name}\".");
      }

      try {
        $this->helper->writeStreamToDisk(
          $targetDisk,
          $targetDiskName,
          $finalPath,
          $readMerged,
          $file->mime_type ?: 'application/octet-stream',
        );
      } finally {
        if (is_resource($readMerged)) fclose($readMerged);
      }

      return $assembledSize;
    } finally {
      if (is_file($tmpMerged)) @unlink($tmpMerged);
    }
  }
}
