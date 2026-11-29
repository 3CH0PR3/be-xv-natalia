<?php

namespace App\Console\Commands;

use App\Models\Memory;
use Illuminate\Console\Command;

class RecalculateHotScoresCommand extends Command
{
  protected $signature = 'xv:recalculate-hot-scores';
  protected $description = 'Recalcula engagement_score y hot_score con boost de recencia relativa (últimas 72h).';

  public function handle(): int
  {
    $memories = Memory::where('status', Memory::STATUS_APPROVED)->get();
    $count = 0;

    foreach ($memories as $memory) {
      $engagement = $memory->likes_count
        + ($memory->fires_count * 2)
        + ($memory->cheers_count * 2)
        + ($memory->comments_count * 3);

      $boost = 0;
      if ($memory->published_at !== null) {
        $minutesOld = (int) now()->diffInMinutes($memory->published_at, false) * -1;

        if ($minutesOld <= 30) {
          $boost = 1000;
        } elseif ($minutesOld <= 120) {
          $boost = 200;
        }

        // Boost por recencia relativa (últimas 72h)
        $hoursOld = $minutesOld / 60;
        if ($hoursOld <= 72 && $minutesOld > 120) {
          $boost += (int) max(0, 150 - ($hoursOld / 72 * 100));
        }
      }

      $memory->timestamps = false;
      $memory->update([
        'engagement_score' => $engagement,
        'hot_score' => $engagement + $boost,
      ]);
      $count++;
    }

    $this->info("Recalculadas {$count} memorias.");
    return Command::SUCCESS;
  }
}
