<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registro de auditoría de operaciones sobre device_locks.
     *
     * Permite investigar:
     *   - Qué UUID corresponde a cada dispositivo.
     *   - Qué perfil está asociado.
     *   - Cuándo se registró por primera vez.
     *   - Qué mesas ha tenido asignadas.
     *   - Cuándo se liberó una asignación.
     *   - Qué operaciones realizó.
     *   - Qué cambios se hicieron sobre sus asociaciones.
     *   - Qué proceso realizó cada modificación.
     */
    public function up(): void
    {
        Schema::create('device_lock_audit_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('event_code', 48);
            $table->uuid('device_lock_id');
            // Snapshot del estado del lock en el momento de la operación
            $table->string('device_id', 128);
            $table->string('actor_key', 128)->nullable();
            $table->string('guest_name', 80)->nullable();
            $table->uuid('event_table_id')->nullable();
            $table->string('table_code', 80)->nullable();
            // Tipo de operación
            $table->string('action', 32); // created | table_assigned | table_released | expelled | profile_updated | conflict_detected
            // Contexto adicional (JSON libre para datos específicos de la acción)
            $table->json('context')->nullable();
            // IP y user-agent para trazabilidad de accesos
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent', 500)->nullable();
            // Quién realizó la operación (sistema, moderador, etc.)
            $table->string('performed_by', 128)->default('system');
            $table->timestamp('occurred_at')->useCurrent();

            $table->index(['device_lock_id', 'occurred_at'], 'audit_lock_time_idx');
            $table->index(['device_id', 'occurred_at'], 'audit_device_time_idx');
            $table->index(['event_code', 'action', 'occurred_at'], 'audit_event_action_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_lock_audit_log');
    }
};
