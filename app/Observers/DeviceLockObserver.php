<?php

namespace App\Observers;

use App\Models\DeviceLock;
use App\Models\DeviceLockAuditLog;
use App\Support\Cache\Keys\EventKeys;
use App\Traits\Cache\InvalidatesCache;

class DeviceLockObserver
{
    use InvalidatesCache;

    public function saving(DeviceLock $lock): void
    {
        $lock->guest_name = trim((string) $lock->guest_name);
        $lock->guest_name_slug = DeviceLock::normalizeSlug($lock->guest_name);

        if (!$lock->locked_at) {
            $lock->locked_at = now();
        }
    }

    public function created(DeviceLock $lock): void
    {
        $this->invalidateCaches($lock);

        try {
            DeviceLockAuditLog::record($lock, 'created', [
                'hw_fingerprint' => $lock->hw_fingerprint,
            ]);
        } catch (\Throwable) {}
    }

    public function saved(DeviceLock $lock): void
    {
        $this->invalidateCaches($lock);

        try {
            if ($lock->wasRecentlyCreated) {
                return; // Ya registrado en created()
            }

            if ($lock->wasChanged('event_table_id')) {
                $prevTableId = $lock->getOriginal('event_table_id');
                $action = $lock->event_table_id ? 'table_assigned' : 'table_released';
                DeviceLockAuditLog::record($lock, $action, [
                    'previous_table_id' => $prevTableId,
                    'new_table_id'      => $lock->event_table_id,
                ]);
            } elseif ($lock->wasChanged('guest_name') || $lock->wasChanged('avatar_path') || $lock->wasChanged('bio') || $lock->wasChanged('location')) {
                DeviceLockAuditLog::record($lock, 'profile_updated', [
                    'changed_fields' => array_keys($lock->getChanges()),
                ]);
            }
        } catch (\Throwable) {}
    }

    public function deleted(DeviceLock $lock): void
    {
        $this->invalidateCaches($lock);

        try {
            DeviceLockAuditLog::record($lock, 'expelled', [
                'reason' => 'lock_deleted',
            ]);
        } catch (\Throwable) {}
    }

    private function invalidateCaches(DeviceLock $lock): void
    {
        $this->forgetItem(EventKeys::tables($lock->event_id));
        $this->forgetItem(EventKeys::deviceLock($lock->device_id));
        $this->scanAndDelete(EventKeys::profilePattern($lock->event_id, $lock->id));

        if ($lock->wasChanged('guest_name') || $lock->wasChanged('avatar_path')) {
            $this->scanAndDelete(EventKeys::feedPattern($lock->event_id));
            $this->scanAndDelete(EventKeys::commentsPattern());
        }
    }
}
