<?php

namespace Tests\Feature;

use App\Actions\UploadOperation\ProcessUploadOperationFileAction;
use App\Events\MemoryCreated;
use App\Events\MemoryDeleted;
use App\Events\MemoryUpdated;
use App\Events\UploadOperationUpdated;
use App\Http\Resources\Api\V1\MemoryResource;
use App\Jobs\GenerateVideoPlaybackVariantJob;
use App\Models\Event;
use App\Models\EventTable;
use App\Models\Memory;
use App\Models\MemoryMediaItem;
use App\Support\Media\FfmpegVideoProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Process\PendingProcess;
use Tests\TestCase;

class VideoOptimizationPipelineTest extends TestCase
{
  use RefreshDatabase;

  private function makeSyntheticMp4(bool $moovFirst): string
  {
    $ftyp = pack('N', 20) . 'ftyp' . 'isom' . pack('N', 512) . 'isom';
    $moov = pack('N', 16) . 'moov' . str_repeat("\x00", 8);
    $mdat = pack('N', 64) . 'mdat' . str_repeat("\x01", 56);

    return $moovFirst ? ($ftyp . $moov . $mdat) : ($ftyp . $mdat . $moov);
  }

  public function test_inspects_mp4_faststart_atom_order_and_resolves_remux_strategy(): void
  {
    $processor = app(FfmpegVideoProcessor::class);
    $fastPath = tempnam(sys_get_temp_dir(), 'xv_fs_yes_');
    $latePath = tempnam(sys_get_temp_dir(), 'xv_fs_no_');
    $dummyPath = tempnam(sys_get_temp_dir(), 'xv_fs_raw_');

    file_put_contents($fastPath, $this->makeSyntheticMp4(true));
    file_put_contents($latePath, $this->makeSyntheticMp4(false));
    file_put_contents($dummyPath, str_repeat('V', 512));

    try {
      $this->assertTrue($processor->inspectMp4FastStart($fastPath));
      $this->assertFalse($processor->inspectMp4FastStart($latePath));
      $this->assertNull($processor->inspectMp4FastStart($dummyPath));

      $this->assertSame('remux', $processor->resolveVideoStrategy('phone.mp4', 'video/mp4', [
        'hasVideo' => true,
        'hasAudio' => true,
        'videoCodec' => 'h264',
        'audioCodec' => 'aac',
        'width' => 1920,
        'height' => 1080,
        'pixFmt' => 'yuv420p',
        'bitRate' => 6000000,
        'hasFastStart' => false,
      ]));

      $this->assertSame('passthrough', $processor->resolveVideoStrategy('fast.mp4', 'video/mp4', [
        'hasVideo' => true,
        'hasAudio' => true,
        'videoCodec' => 'h264',
        'audioCodec' => 'aac',
        'width' => 1920,
        'height' => 1080,
        'pixFmt' => 'yuv420p',
        'bitRate' => 6000000,
        'hasFastStart' => true,
      ]));

      $this->assertSame('transcode', $processor->resolveVideoStrategy('hdr10.mp4', 'video/mp4', [
        'hasVideo' => true,
        'hasAudio' => true,
        'videoCodec' => 'h264',
        'audioCodec' => 'aac',
        'width' => 1920,
        'height' => 1080,
        'pixFmt' => 'yuv420p10le',
      ]));

      $this->assertSame('transcode', $processor->resolveVideoStrategy('highbitrate.mp4', 'video/mp4', [
        'hasVideo' => true,
        'hasAudio' => true,
        'videoCodec' => 'h264',
        'audioCodec' => 'aac',
        'width' => 1920,
        'height' => 1080,
        'pixFmt' => 'yuv420p',
        'bitRate' => 45000000,
      ]));
    } finally {
      @unlink($fastPath);
      @unlink($latePath);
      @unlink($dummyPath);
    }
  }

  public function test_needs_feed_variant_thresholds_and_generates_720p_playback_url(): void
  {
    Storage::fake('public');
    EventFacade::fake([UploadOperationUpdated::class, MemoryCreated::class, MemoryUpdated::class, MemoryDeleted::class]);

    config()->set('xv.ffmpeg_enabled', true);
    config()->set('xv.ffmpeg_bin', 'ffmpeg');
    config()->set('xv.ffprobe_bin', 'ffprobe');

    $processor = app(FfmpegVideoProcessor::class);
    $this->assertTrue($processor->needsFeedVariant(['hasVideo' => true, 'width' => 2560, 'height' => 1440], 10_000_000));
    $this->assertTrue($processor->needsFeedVariant(['hasVideo' => true, 'width' => 1440, 'height' => 2560], 10_000_000));
    $this->assertFalse($processor->needsFeedVariant(['hasVideo' => true, 'width' => 1280, 'height' => 720, 'bitRate' => 2_200_000], 3_000_000));

    $this->seed();
    $event = Event::firstOrFail();
    $table = EventTable::firstOrFail();
    $memory = Memory::create([
      'external_id' => 'mem-variant-test',
      'event_id' => $event->id,
      'event_table_id' => $table->id,
      'guest_name' => 'Andres',
      'table_code' => 'M1',
      'owner_device_id' => 'dev-1',
      'owner_actor_key' => 'act-1',
      'moment_tag' => 'Brindis',
      'caption' => 'Video 2K',
      'media_type' => 'video',
      'status' => Memory::STATUS_APPROVED,
      'timestamp_ms' => 1796250000000,
    ]);

    $masterPath = 'memories/XV-NATALIA/mem-variant-test/master.mp4';
    Storage::disk('public')->put($masterPath, str_repeat('M', 120_000));

    $item = MemoryMediaItem::create([
      'memory_id' => $memory->id,
      'external_id' => 'm-variant-1',
      'media_type' => 'video',
      'disk' => 'public',
      'file_path' => $masterPath,
      'mime_type' => 'video/mp4',
      'byte_size' => 120_000,
      'sort_order' => 0,
    ]);

    Process::fake(function (PendingProcess $process) {
      $cmd = is_array($process->command) ? $process->command : [$process->command];
      $bin = (string) ($cmd[0] ?? '');

      if (in_array('-version', $cmd, true)) {
        return Process::result(output: 'ffmpeg version 9.1');
      }
      if (str_contains($bin, 'ffprobe') || in_array('-show_streams', $cmd, true)) {
        return Process::result(output: json_encode([
          'streams' => [
            ['codec_type' => 'video', 'codec_name' => 'h264', 'pix_fmt' => 'yuv420p', 'width' => 2560, 'height' => 1440, 'bit_rate' => '12000000'],
            ['codec_type' => 'audio', 'codec_name' => 'aac'],
          ],
          'format' => ['duration' => '12.5', 'bit_rate' => '12200000'],
        ]));
      }

      $out = (string) end($cmd);
      @mkdir(dirname($out), 0775, true);
      file_put_contents($out, str_repeat('F', 18_000));

      return Process::result(output: 'ok');
    });

    GenerateVideoPlaybackVariantJob::dispatchSync($item->id);

    $item->refresh();
    $this->assertNotEmpty($item->optimized_path);
    $this->assertStringEndsWith('-720p.mp4', (string) $item->optimized_path);
    Storage::disk('public')->assertExists($item->optimized_path);
    $this->assertSame(18_000, $item->optimized_byte_size);
    $this->assertSame(2560, $item->video_width);
    $this->assertSame(1440, $item->video_height);
    $this->assertSame('h264', $item->video_codec);

    $resolved = (new MemoryResource($memory->fresh(['mediaItems', 'deviceLock'])))->resolve(Request::create('https://xv.test/api/v1/events/XV-NATALIA/memories'));
    $this->assertStringContainsString('-720p.mp4', $resolved['playbackUrl']);
    $this->assertStringContainsString('master.mp4', $resolved['imageUrl']);
    $this->assertTrue($resolved['videoMeta']['hasOptimizedVariant']);
    $this->assertSame(2560, $resolved['videoMeta']['width']);

    // Deletion must clean both master & 720p variant paths
    $variantPath = $item->optimized_path;
    $item->delete();
    Storage::disk('public')->assertMissing($variantPath);
    Storage::disk('public')->assertMissing($masterPath);
  }

  public function test_unconvertible_8k_hevc_fails_upload_instead_of_publishing_raw_file(): void
  {
    Storage::fake('public');
    Queue::fake();
    EventFacade::fake([UploadOperationUpdated::class, MemoryCreated::class, MemoryUpdated::class, MemoryDeleted::class]);

    config()->set('xv.ffmpeg_enabled', true);
    config()->set('xv.ffmpeg_bin', 'ffmpeg');
    config()->set('xv.ffprobe_bin', 'ffprobe');

    $this->seed();
    $headers = [
      'X-Device-Id' => 'dev-8k-fail',
      'X-Actor-Key' => 'mesa-01-principal__andres-lopez',
    ];
    $this->postJson('/api/v1/checkin', [
      'eventCode' => 'XV-NATALIA',
      'tableCode' => 'Mesa 01 · Principal',
      'guestName' => 'Andres Lopez',
      'deviceId' => 'dev-8k-fail',
      'actorKey' => 'mesa-01-principal__andres-lopez',
    ])->assertStatus(201);

    $this->postJson('/api/v1/upload-operations', [
      'operationKey' => 'uop-8k-fail',
      'caption' => 'Video 8K fallido',
      'files' => [
        [
          'fileKey' => 'vid-8k',
          'originalName' => 'raw_8k_hevc.mp4',
          'mimeType' => 'video/mp4',
          'byteSize' => 2048,
          'chunkSize' => 16777216,
          'totalChunks' => 1,
          'sortOrder' => 0,
        ],
      ],
    ], $headers)->assertStatus(201);

    Process::fake(function (PendingProcess $process) {
      $cmd = is_array($process->command) ? $process->command : [$process->command];
      $bin = (string) ($cmd[0] ?? '');

      if (in_array('-version', $cmd, true)) {
        return Process::result(output: 'ffmpeg version 9.1');
      }
      if (str_contains($bin, 'ffprobe') || in_array('-show_streams', $cmd, true)) {
        return Process::result(output: json_encode([
          'streams' => [
            ['codec_type' => 'video', 'codec_name' => 'hevc', 'pix_fmt' => 'yuv420p10le', 'width' => 7680, 'height' => 4320],
          ],
          'format' => ['duration' => '19.7'],
        ]));
      }

      return Process::result(exitCode: 1, errorOutput: 'libx264 simulated transcode failure');
    });

    $this->call(
      'POST',
      '/api/v1/upload-operations/uop-8k-fail/files/vid-8k/chunk-stream',
      [],
      [],
      [],
      [
        'HTTP_X_DEVICE_ID' => $headers['X-Device-Id'],
        'HTTP_X_ACTOR_KEY' => $headers['X-Actor-Key'],
        'HTTP_X_CHUNK_INDEX' => '0',
        'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_ACCEPT' => 'application/json',
      ],
      str_repeat('H', 2048)
    )->assertStatus(200);

    $opFile = \App\Models\UploadOperationFile::where('file_key', 'vid-8k')->firstOrFail();
    app(ProcessUploadOperationFileAction::class)->execute($opFile->id);

    $opFile->refresh();
    $this->assertSame(\App\Models\UploadOperationFile::STATUS_FAILED, $opFile->status);
    $this->assertSame('VIDEO_TRANSCODE_FAILED', $opFile->error_code);
    $this->assertNull($opFile->memory_media_item_id);
  }
}
