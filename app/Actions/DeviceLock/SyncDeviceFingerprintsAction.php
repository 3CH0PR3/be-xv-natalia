<?php

namespace App\Actions\DeviceLock;

use App\Models\DeviceFingerprintIndex;
use App\Models\DeviceLock;

class SyncDeviceFingerprintsAction
{
  /** @param  array<int, string>  $candidates */
  public function execute(DeviceLock $lock, array $candidates): void
  {
    $incoming = collect($candidates)
      ->filter(static fn ($fp): bool => is_string($fp) && strlen($fp) >= 10 && (
        str_starts_with($fp, 'fphw') ||
        str_starts_with($fp, 'v2_') ||
        str_starts_with($fp, 'dev_')
      ))
      ->unique()
      ->values();

    // Verificar cuáles de los fingerprints entrantes ya pertenecen a OTRO lock.
    // Un fingerprint reclamado por otro lock no se agrega ni al índice ni a
    // fingerprint_candidates — evita que dos teléfonos diferentes compartan perfil.
    $claimedByOthers = DeviceFingerprintIndex::where('event_id', $lock->event_id)
      ->whereIn('fingerprint', $incoming->all())
      ->where('device_lock_id', '!=', $lock->id)
      ->pluck('device_lock_id', 'fingerprint');

    // Solo aceptar fingerprints que no estén reclamados por otro lock,
    // más el device_id propio del lock (siempre aceptado).
    $safe = $incoming->filter(
      fn ($fp) => !$claimedByOthers->has($fp) || $fp === $lock->device_id
    );

    // Combinar con los candidates existentes del lock (ya validados en el pasado)
    $merged = collect(array_merge(
      $safe->all(),
      $lock->fingerprint_candidates ?? []
    ))
      ->unique()
      ->take(25)
      ->values();

    $lock->update(['fingerprint_candidates' => $merged->all()]);

    // Insertar en el índice solo los fingerprints seguros que aún no existen.
    $existingOwn = DeviceFingerprintIndex::where('event_id', $lock->event_id)
      ->whereIn('fingerprint', $safe->all())
      ->where('device_lock_id', $lock->id)
      ->pluck('fingerprint');

    $toInsert = $safe->diff($existingOwn);

    foreach ($toInsert as $fp) {
      // Reasignar dev_ propio si por algún motivo apuntaba a otro lock
      if (str_starts_with($fp, 'dev_') && $fp === $lock->device_id) {
        DeviceFingerprintIndex::where('event_id', $lock->event_id)
          ->where('fingerprint', $fp)
          ->update(['device_lock_id' => $lock->id]);
        continue;
      }
      DeviceFingerprintIndex::create([
        'event_id'       => $lock->event_id,
        'fingerprint'    => $fp,
        'device_lock_id' => $lock->id,
      ]);
    }
  }
}
