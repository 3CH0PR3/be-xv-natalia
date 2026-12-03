<?php

namespace App\Support\Media;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

final readonly class FfmpegVideoProcessor
{
  public const MAX_VIDEO_LONG_EDGE = 2560;
  public const MAX_VIDEO_SHORT_EDGE = 1440;
  public const FEED_VIDEO_LONG_EDGE = 1280;
  public const FEED_VIDEO_SHORT_EDGE = 720;
  public const MAX_PASSTHROUGH_BITRATE = 25000000;
  public const FEED_VARIANT_THRESHOLD_BYTES = 8388608;
  public const FEED_VARIANT_THRESHOLD_BITRATE = 3500000;

  public const TRANSCODE_EXTENSIONS = [
    'avi',
    'ts',
    'mts',
    'm2ts',
    'mkv',
    'wmv',
    'flv',
    '3gp',
    '3g2',
    'ogv',
    'ogg',
  ];

  private const TRANSCODE_MIMES = [
    'video/x-msvideo',
    'video/avi',
    'video/msvideo',
    'video/mp2t',
    'video/x-matroska',
    'video/x-ms-wmv',
    'video/x-flv',
    'video/3gpp',
    'video/3gpp2',
    'video/ogg',
    'application/ogg',
  ];

  private const WEB_SAFE_AUDIO_CODECS = ['aac', 'mp3'];

  public function isEnabled(): bool
  {
    return (bool) config('xv.ffmpeg_enabled', true);
  }

  public function isAvailable(): bool
  {
    if (!$this->isEnabled()) {
      return false;
    }

    $ffmpeg = $this->resolveFfmpegBinary();

    try {
      return Process::timeout(10)->run([$ffmpeg, '-version'])->successful();
    } catch (\Throwable) {
      return false;
    }
  }

  public function exceedsMaxResolution(?int $width, ?int $height): bool
  {
    if (!$width || !$height || $width <= 0 || $height <= 0) {
      return false;
    }

    return max($width, $height) > self::MAX_VIDEO_LONG_EDGE
      || min($width, $height) > self::MAX_VIDEO_SHORT_EDGE;
  }

  /**
   * Determina la estrategia óptima para el video:
   * - 'transcode': supera 2K (2560x1440) o usa códec/contenedor no compatible universalmente.
   * - 'remux': ya es H.264 <= 2K pero viene en MOV/M4V; solo reempaqueta a MP4 sin recodificar píxeles.
   * - 'passthrough': ya es MP4 H.264 <= 2K; se conserva íntegro sin pérdida ni demora.
   */
  public function resolveVideoStrategy(string $originalName, ?string $mimeType, array $probe): string
  {
    $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
    $cleanMime = strtolower(trim(explode(';', (string) $mimeType)[0]));

    if (in_array($ext, self::TRANSCODE_EXTENSIONS, true) || in_array($cleanMime, self::TRANSCODE_MIMES, true)) {
      return 'transcode';
    }

    if (empty($probe['hasVideo'])) {
      return 'passthrough';
    }

    if ($this->exceedsMaxResolution($probe['width'] ?? null, $probe['height'] ?? null)) {
      return 'transcode';
    }

    $videoCodec = strtolower((string) ($probe['videoCodec'] ?? ''));
    $hasAudio = !empty($probe['hasAudio']);
    $audioCodec = strtolower((string) ($probe['audioCodec'] ?? ''));
    $pixFmt = strtolower((string) ($probe['pixFmt'] ?? ''));
    $bitRate = isset($probe['bitRate']) && is_numeric($probe['bitRate']) ? (int) $probe['bitRate'] : null;

    $isWebVideoCodec = $videoCodec === 'h264';
    $isWebAudioCodec = !$hasAudio || in_array($audioCodec, self::WEB_SAFE_AUDIO_CODECS, true);
    $isStandardPixFmt = $pixFmt === '' || in_array($pixFmt, ['yuv420p', 'yuvj420p'], true);
    $exceedsBitrateCap = $bitRate !== null && $bitRate > self::MAX_PASSTHROUGH_BITRATE;

    if (!$isWebVideoCodec || !$isWebAudioCodec || !$isStandardPixFmt || $exceedsBitrateCap) {
      return 'transcode';
    }

    if ($ext === 'mp4' || ($ext === '' && $cleanMime === 'video/mp4')) {
      if (array_key_exists('hasFastStart', $probe) && $probe['hasFastStart'] === false) {
        return 'remux';
      }

      return 'passthrough';
    }

    if (in_array($ext, ['mov', 'm4v'], true) || in_array($cleanMime, ['video/quicktime', 'video/x-m4v'], true)) {
      return 'remux';
    }

    return 'transcode';
  }

  public function needsFeedVariant(array $probe, int $byteSize = 0): bool
  {
    if (empty($probe['hasVideo'])) {
      return false;
    }

    $width = isset($probe['width']) && is_numeric($probe['width']) ? (int) $probe['width'] : 0;
    $height = isset($probe['height']) && is_numeric($probe['height']) ? (int) $probe['height'] : 0;
    $maxEdge = max($width, $height);
    $minEdge = min($width, $height);
    $bitRate = isset($probe['bitRate']) && is_numeric($probe['bitRate']) ? (int) $probe['bitRate'] : 0;

    // Todo video superior a 1080p (ej. 2K) siempre recibe variante 720p ligera para feed/móvil.
    if ($maxEdge > 1920 || $minEdge > 1080) {
      return true;
    }

    // Videos <= 1080p ya ligeros en bitrate (ej. grabaciones largas < 2 Mbps) no necesitan variante redundante.
    if ($bitRate > 0 && $bitRate <= 2000000) {
      return false;
    }

    if ($bitRate > self::FEED_VARIANT_THRESHOLD_BITRATE) {
      return true;
    }

    if ($maxEdge > self::FEED_VIDEO_LONG_EDGE || $minEdge > self::FEED_VIDEO_SHORT_EDGE) {
      return true;
    }

    return $bitRate === 0 && $byteSize > self::FEED_VARIANT_THRESHOLD_BYTES;
  }

  public function inspectMp4FastStart(string $inputAbsPath): ?bool
  {
    if (!is_file($inputAbsPath)) {
      return null;
    }

    $fileSize = @filesize($inputAbsPath);
    if (!is_int($fileSize) || $fileSize < 16) {
      return null;
    }

    $handle = @fopen($inputAbsPath, 'rb');
    if ($handle === false) {
      return null;
    }

    try {
      $header = fread($handle, 8);
      if ($header === false || strlen($header) < 8 || substr($header, 4, 4) !== 'ftyp') {
        return null;
      }

      rewind($handle);
      $offset = 0;
      $seenMoov = false;
      $seenMdat = false;

      for ($atomCount = 0; $atomCount < 64 && $offset + 8 <= $fileSize; $atomCount++) {
        if (fseek($handle, $offset) !== 0) {
          break;
        }
        $boxHeader = fread($handle, 8);
        if ($boxHeader === false || strlen($boxHeader) < 8) {
          break;
        }

        $unpacked = unpack('Nsize', substr($boxHeader, 0, 4));
        $size32 = (int) ($unpacked['size'] ?? 0);
        $type = substr($boxHeader, 4, 4);

        if ($type === 'moov') {
          if (!$seenMdat) {
            return true;
          }
          $seenMoov = true;
          break;
        }
        if ($type === 'mdat') {
          if (!$seenMoov) {
            $seenMdat = true;
          }
        }

        $boxSize = $size32;
        if ($size32 === 1) {
          $extBytes = fread($handle, 8);
          if ($extBytes === false || strlen($extBytes) < 8) {
            break;
          }
          $ext = unpack('Jsize64', $extBytes);
          $boxSize = (int) ($ext['size64'] ?? 0);
        } elseif ($size32 === 0) {
          break;
        }

        if ($boxSize < 8) {
          break;
        }
        $offset += $boxSize;
      }

      if ($seenMdat) {
        return false;
      }

      return $seenMoov ? true : null;
    } finally {
      fclose($handle);
    }
  }

  public function requiresTranscode(string $originalName, ?string $mimeType = null, ?array $probe = null): bool
  {
    if ($probe !== null) {
      return $this->resolveVideoStrategy($originalName, $mimeType, $probe) !== 'passthrough';
    }

    $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
    $cleanMime = strtolower(trim(explode(';', (string) $mimeType)[0]));

    return in_array($ext, self::TRANSCODE_EXTENSIONS, true)
      || in_array($cleanMime, self::TRANSCODE_MIMES, true);
  }

  public function probeMetadata(string $inputAbsPath): array
  {
    $empty = [
      'hasVideo' => false,
      'hasAudio' => false,
      'duration' => null,
      'width' => null,
      'height' => null,
      'videoCodec' => null,
      'audioCodec' => null,
      'pixFmt' => null,
      'bitRate' => null,
      'profile' => null,
      'hasFastStart' => null,
    ];

    if (!$this->isEnabled() || !is_file($inputAbsPath)) {
      return $empty;
    }

    $ffprobe = $this->resolveFfprobeBinary();

    try {
      $result = Process::timeout(30)->run([
        $ffprobe,
        '-v',
        'quiet',
        '-print_format',
        'json',
        '-show_format',
        '-show_streams',
        $inputAbsPath,
      ]);
      if (!$result->successful()) {
        return $empty;
      }

      $decoded = json_decode($result->output(), true);
      if (!is_array($decoded)) {
        return $empty;
      }

      $streams = is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
      $videoStream = null;
      $audioStream = null;

      foreach ($streams as $stream) {
        if (!is_array($stream)) {
          continue;
        }
        $codecType = $stream['codec_type'] ?? null;
        if ($codecType === 'video' && $videoStream === null) {
          $videoStream = $stream;
        } elseif ($codecType === 'audio' && $audioStream === null) {
          $audioStream = $stream;
        }
      }

      $durationRaw = $decoded['format']['duration'] ?? ($videoStream['duration'] ?? null);
      $bitRateRaw = $videoStream['bit_rate'] ?? ($decoded['format']['bit_rate'] ?? null);

      return [
        'hasVideo' => $videoStream !== null,
        'hasAudio' => $audioStream !== null,
        'duration' => is_numeric($durationRaw) ? (float) $durationRaw : null,
        'width' => isset($videoStream['width']) && is_numeric($videoStream['width']) ? (int) $videoStream['width'] : null,
        'height' => isset($videoStream['height']) && is_numeric($videoStream['height']) ? (int) $videoStream['height'] : null,
        'videoCodec' => isset($videoStream['codec_name']) ? (string) $videoStream['codec_name'] : null,
        'audioCodec' => isset($audioStream['codec_name']) ? (string) $audioStream['codec_name'] : null,
        'pixFmt' => isset($videoStream['pix_fmt']) ? (string) $videoStream['pix_fmt'] : null,
        'bitRate' => is_numeric($bitRateRaw) ? (int) $bitRateRaw : null,
        'profile' => isset($videoStream['profile']) ? (string) $videoStream['profile'] : null,
        'hasFastStart' => $this->inspectMp4FastStart($inputAbsPath),
      ];
    } catch (\Throwable) {
      return $empty;
    }
  }

  public function transcodeToMp4(string $inputAbsPath, string $outputAbsPath): bool
  {
    return $this->runTranscodeProcess(
      inputAbsPath: $inputAbsPath,
      outputAbsPath: $outputAbsPath,
      maxLongEdge: self::MAX_VIDEO_LONG_EDGE,
      maxShortEdge: self::MAX_VIDEO_SHORT_EDGE,
      crf: '18',
      maxRate: '14M',
      bufSize: '28M',
      profile: 'high',
      level: '4.2',
      gopSize: '60',
      keyintMin: '30',
      audioBitrate: '192k',
      timeout: 600,
    );
  }

  public function transcodeFeedVariant(string $inputAbsPath, string $outputAbsPath): bool
  {
    return $this->runTranscodeProcess(
      inputAbsPath: $inputAbsPath,
      outputAbsPath: $outputAbsPath,
      maxLongEdge: self::FEED_VIDEO_LONG_EDGE,
      maxShortEdge: self::FEED_VIDEO_SHORT_EDGE,
      crf: '23',
      maxRate: '2800k',
      bufSize: '5600k',
      profile: 'main',
      level: '4.0',
      gopSize: '48',
      keyintMin: '24',
      audioBitrate: '128k',
      timeout: 360,
    );
  }

  private function runTranscodeProcess(
    string $inputAbsPath,
    string $outputAbsPath,
    int $maxLongEdge,
    int $maxShortEdge,
    string $crf,
    string $maxRate,
    string $bufSize,
    string $profile,
    string $level,
    string $gopSize,
    string $keyintMin,
    string $audioBitrate,
    int $timeout,
  ): bool {
    if (!$this->isEnabled() || !is_file($inputAbsPath)) {
      return false;
    }

    $ffmpeg = $this->resolveFfmpegBinary();

    $outDir = dirname($outputAbsPath);
    if (!is_dir($outDir)) {
      @mkdir($outDir, 0775, true);
    }

    $scaleFilter = sprintf(
      "scale=w='if(gte(iw\\,ih)\\,min(iw\\,%d)\\,min(iw\\,%d))':h='if(gte(iw\\,ih)\\,min(ih\\,%d)\\,min(ih\\,%d))':force_original_aspect_ratio=decrease,pad=ceil(iw/2)*2:ceil(ih/2)*2",
      $maxLongEdge,
      $maxShortEdge,
      $maxShortEdge,
      $maxLongEdge,
    );

    try {
      $result = Process::timeout($timeout)->run([
        $ffmpeg,
        '-y',
        '-i',
        $inputAbsPath,
        '-map',
        '0:v:0',
        '-map',
        '0:a:0?',
        '-c:v',
        'libx264',
        '-preset',
        'veryfast',
        '-profile:v',
        $profile,
        '-level:v',
        $level,
        '-crf',
        $crf,
        '-maxrate',
        $maxRate,
        '-bufsize',
        $bufSize,
        '-g',
        $gopSize,
        '-keyint_min',
        $keyintMin,
        '-sc_threshold',
        '0',
        '-pix_fmt',
        'yuv420p',
        '-vf',
        $scaleFilter,
        '-c:a',
        'aac',
        '-b:a',
        $audioBitrate,
        '-movflags',
        '+faststart',
        $outputAbsPath,
      ]);

      clearstatcache(true, $outputAbsPath);
      if ($result->successful() && is_file($outputAbsPath) && filesize($outputAbsPath) > 0) {
        return true;
      }

      if (is_file($outputAbsPath)) {
        @unlink($outputAbsPath);
      }

      Log::warning('[FFmpeg] Video transcode to MP4 did not succeed', [
        'input' => basename($inputAbsPath),
        'exit_code' => $result->exitCode(),
        'error' => mb_substr($result->errorOutput(), -400),
      ]);

      return false;
    } catch (\Throwable $e) {
      if (is_file($outputAbsPath)) {
        @unlink($outputAbsPath);
      }
      Log::warning('[FFmpeg] Video transcode exception', [
        'input' => basename($inputAbsPath),
        'error' => $e->getMessage(),
      ]);

      return false;
    }
  }

  public function remuxToMp4(string $inputAbsPath, string $outputAbsPath): bool
  {
    if (!$this->isEnabled() || !is_file($inputAbsPath)) {
      return false;
    }

    $ffmpeg = $this->resolveFfmpegBinary();

    $outDir = dirname($outputAbsPath);
    if (!is_dir($outDir)) {
      @mkdir($outDir, 0775, true);
    }

    try {
      $result = Process::timeout(120)->run([
        $ffmpeg,
        '-y',
        '-i',
        $inputAbsPath,
        '-map',
        '0:v:0',
        '-map',
        '0:a:0?',
        '-c',
        'copy',
        '-movflags',
        '+faststart',
        $outputAbsPath,
      ]);

      clearstatcache(true, $outputAbsPath);
      if ($result->successful() && is_file($outputAbsPath) && filesize($outputAbsPath) > 0) {
        return true;
      }

      if (is_file($outputAbsPath)) {
        @unlink($outputAbsPath);
      }

      return false;
    } catch (\Throwable) {
      if (is_file($outputAbsPath)) {
        @unlink($outputAbsPath);
      }

      return false;
    }
  }

  public function extractPosterJpg(string $inputAbsPath, string $outputPosterAbsPath): bool
  {
    if (!$this->isEnabled() || !is_file($inputAbsPath)) {
      return false;
    }

    $ffmpeg = $this->resolveFfmpegBinary();

    $outDir = dirname($outputPosterAbsPath);
    if (!is_dir($outDir)) {
      @mkdir($outDir, 0775, true);
    }

    foreach (['00:00:00.500', '00:00:00.000'] as $seekPos) {
      try {
        $result = Process::timeout(60)->run([
          $ffmpeg,
          '-y',
          '-ss',
          $seekPos,
          '-i',
          $inputAbsPath,
          '-frames:v',
          '1',
          '-q:v',
          '3',
          $outputPosterAbsPath,
        ]);

        clearstatcache(true, $outputPosterAbsPath);
        if ($result->successful() && is_file($outputPosterAbsPath) && filesize($outputPosterAbsPath) > 0) {
          return true;
        }
      } catch (\Throwable) {
      }
    }

    if (is_file($outputPosterAbsPath)) {
      @unlink($outputPosterAbsPath);
    }

    return false;
  }

  public function resolveFfmpegBinary(): string
  {
    return $this->resolveBinary((string) config('xv.ffmpeg_bin', ''), 'ffmpeg');
  }

  public function resolveFfprobeBinary(): string
  {
    return $this->resolveBinary((string) config('xv.ffprobe_bin', ''), 'ffprobe');
  }

  private function resolveBinary(string $configured, string $name): string
  {
    $clean = trim($configured, " \t\n\r\0\x0B\"'");
    if ($clean !== '') {
      $isBareCommand = !str_contains($clean, '/') && !str_contains($clean, '\\');
      if ($isBareCommand || is_file($clean)) {
        return $clean;
      }
    }

    if (DIRECTORY_SEPARATOR === '\\') {
      $localAppData = getenv('LOCALAPPDATA') ?: '';
      if ($localAppData !== '') {
        $wingetPattern = $localAppData . '\\Microsoft\\WinGet\\Packages\\Gyan.FFmpeg*\\ffmpeg-*\\bin\\' . $name . '.exe';
        $matches = glob($wingetPattern);
        if (is_array($matches) && !empty($matches) && is_file($matches[0])) {
          return $matches[0];
        }
      }
    }

    return $name;
  }
}
