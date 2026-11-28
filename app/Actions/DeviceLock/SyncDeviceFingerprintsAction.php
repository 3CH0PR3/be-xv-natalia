<?php

namespace App\Actions\DeviceLock;

use App\Models\DeviceFingerprintIndex;
use App\Models\DeviceLock;

class SyncDeviceFingerprintsAction
{
  /** @param  array<int, string>  $candidates */
  public function execute(DeviceLock $lock, array $candidates): void
  {
    $clean = collect(array_merge($candidates, $lock->fingerprint_candidates ?? []))
      ->filter(static fn ($fp): bool => is_string($fp) && strlen($fp) >= 10 && (
        str_starts_with($fp, 'fphw') ||
        str_starts_with($fp, 'v2_') ||
        str_starts_with($fp, 'dev_')
      ))
      ->unique()
      ->take(25)
      ->values();

    $lock->update(['fingerprint_candidates' => $clean->all()]);

    // Solo insertar entradas nuevas en el índice.
    // Si un fingerprint ya existe apuntando a OTRO lock, no tocarlo —
    // reasignarlo causaría que un dispositivo diferente herede el perfil equivocado.
    $existing = DeviceFingerprintIndex::where('event_id', $lock->event_id)
      ->whereIn('fingerprint', $clean->all())
      ->pluck('device_lock_id', 'fingerprint');

    foreach ($clean as $fp) {
      $currentLockId = $existing->get($fp);

      if ($currentLockId === null) {
        // Fingerprint nuevo — insertar
        DeviceFingerprintIndex::create([
          'event_id'       => $lock->event_id,
          'fingerprint'    => $fp,
          'device_lock_id' => $lock->id,
        ]);
        continue;
      }

      if ((string) $currentLockId === (string) $lock->id) {
        // Ya apunta a este mismo lock — nada que hacer
        continue;
      }

      // Fingerprint ya pertenece a otro lock — no robar.
      // Solo reasignar si es un dev_ del lock actual (device_id canónico propio).
      if (str_starts_with($fp, 'dev_') && $fp === $lock->device_id) {
        DeviceFingerprintIndex::where('event_id', $lock->event_id)
          ->where('fingerprint', $fp)
          ->update(['device_lock_id' => $lock->id]);
      }
    }
  }
}
