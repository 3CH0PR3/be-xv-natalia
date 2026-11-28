<?php

namespace App\Actions\DeviceLock;

use App\DTOs\DeviceLock\ResolveDeviceLockData;
use App\Models\DeviceFingerprintIndex;
use App\Models\DeviceLock;
use App\Models\Event;

class ResolveDeviceLockAction
{
  public function __construct(
    private readonly SyncDeviceFingerprintsAction $syncFingerprints,
  ) {}

  /** @return array{lock: ?DeviceLock, restoredByFingerprint: bool} */
  public function execute(Event $event, ResolveDeviceLockData $data): array
  {
    // Un dispositivo sin deviceId es completamente nuevo en este evento.
    // No intentar restaurar sesión por fingerprint/hardware: podría colisionar
    // con otro invitado que comparta red Wi-Fi, modelo de teléfono o GPU.
    if ($data->deviceId === '' || $data->deviceId === null) {
      return ['lock' => null, 'restoredByFingerprint' => false];
    }

    $extraFps = array_filter([$data->deviceId, $data->hwFingerprint]);
    $candidates = array_values(array_unique(array_merge($data->candidateFingerprints, $extraFps)));

    [$lock, $restoredByFp] = $this->findExistingLock(
      $event,
      $data->deviceId,
      $candidates,
      $data->hardwareSummary
    );

    if (!$lock) {
      return ['lock' => null, 'restoredByFingerprint' => false];
    }

    $candidatesToSync = $data->deviceId !== '' && $data->deviceId !== $lock->device_id
      ? array_merge($candidates, [$data->deviceId])
      : $candidates;

    $this->syncFingerprints->execute($lock, $candidatesToSync);

    if (!empty($data->hardwareSummary)) {
      $lock->update(['hardware_summary' => $data->hardwareSummary]);
    }

    return [
      'lock' => $lock->fresh(['table']),
      'restoredByFingerprint' => $restoredByFp,
    ];
  }

  /** @return array{0: ?DeviceLock, 1: bool} */
  public function findExistingLock(
    Event $event,
    string $deviceId,
    array $candidates,
    ?array $hardwareSummary = null
  ): array {
    $byDevice = $deviceId !== ''
      ? DeviceLock::with('table')
        ->forEvent($event->id)
        ->byDeviceId($deviceId)
        ->first()
      : null;

    if ($byDevice) {
      return [$byDevice, false];
    }

    // Búsqueda por fingerprint index: solo aceptar si el lock encontrado ya tiene
    // registrado el device_id actual entre sus candidates — mismo requisito que
    // hardware. Sin esto, un fphwv2_ genérico compartido por varios modelos de
    // teléfono haría que un dispositivo nuevo herede el perfil de otro.
    $fpMatch = !empty($candidates)
      ? DeviceFingerprintIndex::with('deviceLock.table')
        ->forCandidates($event->id, $candidates)
        ->first()
      : null;

    if ($fpMatch?->deviceLock && $this->deviceIdKnownToLock($fpMatch->deviceLock, $deviceId, $candidates)) {
      return [$fpMatch->deviceLock, true];
    }

    // hw_fingerprint directo: token opaco generado por el propio dispositivo.
    // También requiere que el device_id sea conocido para el lock encontrado.
    $byHwFp = !empty($candidates)
      ? DeviceLock::with('table')
        ->forEvent($event->id)
        ->whereIn('hw_fingerprint', $candidates)
        ->first()
      : null;

    if ($byHwFp && $this->deviceIdKnownToLock($byHwFp, $deviceId, $candidates)) {
      return [$byHwFp, true];
    }

    // Los niveles de hardware (metrics+gpu y resilient) solo se usan si el lock
    // encontrado ya tiene registrado el device_id actual entre sus candidates.
    // Esto evita que dos teléfonos del mismo modelo (igual GPU/métricas) se confundan:
    // si el device_id nunca fue visto en ese lock, es un dispositivo diferente.
    $metrics = trim((string) ($hardwareSummary['metrics'] ?? ''));
    $gpu = trim((string) ($hardwareSummary['gpu'] ?? ''));
    $hasHardwareCriteria = $metrics !== '' && $gpu !== '';

    $byHardware = $hasHardwareCriteria
      ? DeviceLock::with('table')
        ->forEvent($event->id)
        ->where('hardware_summary->metrics', $metrics)
        ->where('hardware_summary->gpu', $gpu)
        ->first()
      : null;

    if ($byHardware && $this->deviceIdKnownToLock($byHardware, $deviceId, $candidates)) {
      return [$byHardware, true];
    }

    $byResilient = $this->findByResilientHardware($event, $hardwareSummary);
    if ($byResilient && $this->deviceIdKnownToLock($byResilient, $deviceId, $candidates)) {
      return [$byResilient, true];
    }

    return [null, false];
  }

  /**
   * Verifica que el device_id (o alguno de sus candidates) ya aparezca en
   * fingerprint_candidates del lock — confirma contacto previo con ese dispositivo.
   * Sin esta verificación, dos teléfonos del mismo modelo heredarían el mismo lock.
   */
  private function deviceIdKnownToLock(DeviceLock $lock, string $deviceId, array $candidates): bool
  {
    $known = array_filter((array) ($lock->fingerprint_candidates ?? []), 'is_string');
    if (empty($known)) {
      return false;
    }
    $lookFor = array_filter(array_merge([$deviceId], $candidates), static fn ($v) => $v !== '');

    return !empty(array_intersect($lookFor, $known));
  }

  private function findByResilientHardware(Event $event, ?array $summary): ?DeviceLock
  {
    if (empty($summary)) {
      return null;
    }

    $os = trim((string) ($summary['os'] ?? ''));
    $metrics = trim((string) ($summary['metrics'] ?? ''));
    if ($os === '' || $metrics === '') {
      return null;
    }

    $scrToken = preg_match('/scr:([^|]+)/', $metrics, $m) ? $m[1] : '';
    if ($scrToken === '') {
      return null;
    }

    return DeviceLock::with('table')
      ->forEvent($event->id)
      ->where('hardware_summary->os', $os)
      ->where('hardware_summary->metrics', 'like', "%scr:{$scrToken}%")
      ->latest('locked_at')
      ->first();
  }
}
