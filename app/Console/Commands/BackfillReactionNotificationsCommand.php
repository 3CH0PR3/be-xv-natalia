<?php

namespace App\Console\Commands;

use App\Models\DeviceLock;
use App\Models\GuestNotification;
use App\Models\Memory;
use App\Models\MemoryReaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class BackfillReactionNotificationsCommand extends Command
{
    protected $signature = 'xv:backfill-reaction-notifications {--event=XV-NATALIA}';
    protected $description = 'Crea notificaciones de reaccion para reacciones existentes sin notificacion';

    public function handle(): int
    {
        $eventCode = $this->option('event');
        $created = 0;
        $skipped = 0;

        $reactions = MemoryReaction::query()
            ->whereHas('memory', fn ($q) => $q->where('status', Memory::STATUS_APPROVED))
            ->with(['memory.event', 'memory.mediaItems'])
            ->get();

        foreach ($reactions as $reaction) {
            $memory = $reaction->memory;
            if (!$memory) { $skipped++; continue; }

            $ownerActorKey = $memory->owner_actor_key ?? '';
            $ownerDeviceId = $memory->owner_device_id ?? '';

            if ($reaction->actor_key === $ownerActorKey && $ownerActorKey !== '') { $skipped++; continue; }
            if (!$ownerActorKey && !$ownerDeviceId) { $skipped++; continue; }

            $exists = GuestNotification::where('type', 'reaction')
                ->where('memory_external_id', $memory->external_id)
                ->where('actor_key', $reaction->actor_key ?? '')
                ->exists();
            if ($exists) { $skipped++; continue; }

            $actorLock = DeviceLock::where(function ($q) use ($reaction): void {
                if ($reaction->actor_key) $q->orWhere('actor_key', $reaction->actor_key);
                if ($reaction->device_id) $q->orWhere('device_id', $reaction->device_id);
            })->first(['guest_name', 'avatar_path']);

            $actorName = $actorLock?->guest_name ?? 'Alguien';
            $actorAvatarUrl = '';
            if ($actorLock?->avatar_path) {
                try {
                    $actorAvatarUrl = Storage::disk(config('xv.media_disk', 'public'))->url($actorLock->avatar_path);
                } catch (\Throwable) {}
            }

            $thumb = '';
            $item = $memory->mediaItems?->first();
            if ($item) {
                $p = $item->thumb_path ?: $item->poster_path ?: $item->file_path ?: '';
                if ($p) {
                    try { $thumb = Storage::disk($item->disk ?: 'public')->url($p); } catch (\Throwable) {}
                }
            }

            GuestNotification::create([
                'event_code'         => $eventCode,
                'owner_device_id'    => $ownerDeviceId,
                'owner_actor_key'    => $ownerActorKey,
                'type'               => 'reaction',
                'actor_name'         => $actorName,
                'actor_key'          => $reaction->actor_key ?? '',
                'actor_avatar_url'   => $actorAvatarUrl,
                'memory_external_id' => $memory->external_id,
                'memory_caption'     => mb_strimwidth((string) ($memory->caption ?? ''), 0, 120),
                'media_thumb_url'    => $thumb,
                'extra'              => $reaction->choice,
                'is_read'            => false,
                'created_at'         => $reaction->created_at,
                'updated_at'         => $reaction->created_at,
            ]);
            $created++;
        }

        $this->info("Backfill: {$created} creadas, {$skipped} omitidas.");
        return 0;
    }
}

