<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion7Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceLockAuditLog extends Model
{
    use HasVersion7Uuids;

    public const UPDATED_AT = null; // Solo tiene occurred_at, no updated_at

    protected $fillable = [
        'event_code',
        'device_lock_id',
        'device_id',
        'actor_key',
        'guest_name',
        'event_table_id',
        'table_code',
        'action',
        'context',
        'ip_address',
        'user_agent',
        'performed_by',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function deviceLock(): BelongsTo
    {
        return $this->belongsTo(DeviceLock::class);
    }

    /**
     * Registra una entrada de auditoría para un DeviceLock.
     *
     * @param string $action  created|table_assigned|table_released|expelled|profile_updated|conflict_detected
     * @param array  $context Datos adicionales específicos de la acción
     */
    public static function record(
        DeviceLock $lock,
        string $action,
        array $context = [],
        string $performedBy = 'system'
    ): static {
        $request = app()->bound('request') ? app('request') : null;

        return static::create([
            'event_code'      => $lock->event?->code ?? config('xv.default_event_code', 'XV-NATALIA'),
            'device_lock_id'  => $lock->id,
            'device_id'       => $lock->device_id,
            'actor_key'       => $lock->actor_key,
            'guest_name'      => $lock->guest_name,
            'event_table_id'  => $lock->event_table_id,
            'table_code'      => $lock->table?->code,
            'action'          => $action,
            'context'         => $context,
            'ip_address'      => $request?->ip(),
            'user_agent'      => mb_strimwidth((string) ($request?->userAgent() ?? ''), 0, 500),
            'performed_by'    => $performedBy,
            'occurred_at'     => now(),
        ]);
    }
}
