<?php

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class Utf8EncodingTest extends TestCase
{
  private const SKIP_EXTENSIONS = [
    'png', 'jpg', 'jpeg', 'webp', 'weba', 'gif', 'ico',
    'woff', 'woff2', 'ttf', 'eot', 'mp4', 'mp3', 'wav',
    'pdf', 'sqlite', 'db', 'svg',
  ];

  public function test_source_files_use_utf8_without_bom_or_mojibake(): void
  {
    $base = base_path();
    $dirs = ['app', 'config', 'database', 'resources', 'routes', 'tests'];
    $violations = [];
    $mojibakePattern = '/\x{00C3}[\x{0080}-\x{00FF}]|\x{00C2}[\x{0080}-\x{00BF}]|\x{FFFD}/u';

    $checkFile = function (string $absPath, string $relPath) use (&$violations, $mojibakePattern): void {
      $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
      if (in_array($ext, self::SKIP_EXTENSIONS, true)) {
        return;
      }

      $bytes = file_get_contents($absPath);
      if ($bytes === false) {
        return;
      }

      if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
        $violations[] = "{$relPath}: contains UTF-8 BOM";
      }

      if (!mb_check_encoding($bytes, 'UTF-8')) {
        $violations[] = "{$relPath}: invalid UTF-8 encoding";
        return;
      }

      if ($relPath !== 'tests/Unit/Utf8EncodingTest.php' && preg_match($mojibakePattern, $bytes) === 1) {
        $violations[] = "{$relPath}: contains mojibake sequence";
      }
    };

    if (is_file($base . DIRECTORY_SEPARATOR . 'dev-start.ps1')) {
      $checkFile($base . DIRECTORY_SEPARATOR . 'dev-start.ps1', 'dev-start.ps1');
    }

    foreach ($dirs as $dir) {
      $absDir = $base . DIRECTORY_SEPARATOR . $dir;
      if (!is_dir($absDir)) {
        continue;
      }

      $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absDir));
      foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile()) {
          continue;
        }
        $absPath = $fileInfo->getPathname();
        $relPath = str_replace('\\', '/', ltrim(substr($absPath, strlen($base)), '\\/'));
        $checkFile($absPath, $relPath);
      }
    }

    $this->assertSame([], $violations, implode("\n", $violations));
  }
}
