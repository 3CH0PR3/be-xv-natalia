<?php

namespace App\Console\Commands;

use App\Models\GuestNotification;
use App\Models\Memory;
use Illuminate\Console\Command;

class PruneOrphanNotificationsCommand extends Command
{
  protected $signature = 'notifications:prune-orphans';
  protected $description = 'Elimina notificaciones cuyo memory fue borrado';

  public function handle(): int
  {
    $activeIds = Memory::pluck('external_id');

    $deleted = GuestNotification::whereNotNull('memory_external_id')
      ->whereNotIn('memory_external_id', $activeIds)
      ->delete();

    $this->info("Notificaciones huérfanas eliminadas: {$deleted}");

    return self::SUCCESS;
  }
}
