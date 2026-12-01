<?php

namespace Tests\Feature;

use App\Events\GuestNotificationCreated;
use App\Events\MemoryCreated;
use App\Events\MemoryUpdated;
use App\Events\UploadOperationUpdated;
use App\Models\GuestNotification;
use App\Models\Memory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GuestNotificationBroadcastTest extends TestCase
{
  use RefreshDatabase;

  private array $headers;

  protected function setUp(): void
  {
    parent::setUp();
    $this->seed();
    Storage::fake('public');
    Storage::fake('local');

    $this->postJson('/api/v1/checkin', [
      'eventCode' => 'XV-NATALIA',
      'tableCode' => 'Mesa 01 · Principal',
      'guestName' => 'Andres JH',
      'deviceId' => 'dev_notif_publisher',
      'actorKey' => 'mesa-01-principal__andres-jh',
    ])->assertStatus(201);

    $this->headers = [
      'X-Device-Id' => 'dev_notif_publisher',
      'X-Actor-Key' => 'mesa-01-principal__andres-jh',
    ];
  }

  public function test_upload_operation_emits_single_consolidated_broadcast_notification_for_album(): void
  {
    Event::fake([
      UploadOperationUpdated::class,
      MemoryCreated::class,
      MemoryUpdated::class,
      GuestNotificationCreated::class,
    ]);

    $img = UploadedFile::fake()->image('foto1.jpg', 400, 400);
    $vidContent = str_repeat('V', 1024);

    $this->postJson('/api/v1/upload-operations', [
      'operationKey' => 'uop-notif-album',
      'guestName' => 'Andres JH',
      'tableCode' => 'Mesa 01 · Principal',
      'momentTag' => 'Fiesta en Vivo',
      'caption' => 'Momento especial en familia',
      'files' => [
        [
          'fileKey' => 'img-1',
          'originalName' => 'foto1.jpg',
          'mimeType' => 'image/jpeg',
          'byteSize' => $img->getSize(),
          'chunkSize' => 4194304,
          'totalChunks' => 1,
          'sortOrder' => 0,
        ],
        [
          'fileKey' => 'vid-2',
          'originalName' => 'video2.mp4',
          'mimeType' => 'video/mp4',
          'byteSize' => strlen($vidContent),
          'chunkSize' => 4194304,
          'totalChunks' => 1,
          'sortOrder' => 1,
        ],
      ],
    ], $this->headers)->assertStatus(201);

    // Archivo 1 completa -> crea Memory, aun no notifica album completo
    $this->post('/api/v1/upload-operations/uop-notif-album/files/img-1/chunks', [
      'chunkIndex' => 0,
      'chunk' => $img,
    ], $this->headers)->assertStatus(200);

    $this->assertSame(
      0,
      GuestNotification::where('type', 'memory')->count(),
      'No debe emitir notificacion parcial antes de completar el album.'
    );

    // Archivo 2 completa -> opera completa y emite exactamente 1 notificacion broadcast
    $vidChunk = UploadedFile::fake()->createWithContent('clip.mp4', $vidContent);
    $this->post('/api/v1/upload-operations/uop-notif-album/files/vid-2/chunks', [
      'chunkIndex' => 0,
      'chunk' => $vidChunk,
    ], $this->headers)->assertStatus(200);

    $notifications = GuestNotification::where('type', 'memory')->get();
    $this->assertCount(1, $notifications);

    $notif = $notifications->first();
    $this->assertSame('broadcast', $notif->owner_device_id);
    $this->assertSame('Andres JH', $notif->actor_name);
    $this->assertSame('Momento especial en familia', $notif->memory_caption);

    $extra = json_decode((string) $notif->extra, true);
    $this->assertIsArray($extra);
    $this->assertSame('album', $extra['kind']);
    $this->assertSame(2, $extra['totalCount']);
    $this->assertSame(1, $extra['photoCount']);
    $this->assertSame(1, $extra['videoCount']);

    Event::assertDispatchedTimes(GuestNotificationCreated::class, 1);
    Event::assertDispatched(GuestNotificationCreated::class, function (GuestNotificationCreated $event) {
      return $event->ownerDeviceId === 'broadcast'
        && ($event->notification['type'] ?? '') === 'memory'
        && ($event->notification['actorDeviceId'] ?? '') === 'dev_notif_publisher';
    });
  }

  public function test_upload_operation_single_video_notification_sets_video_kind(): void
  {
    Event::fake([
      UploadOperationUpdated::class,
      MemoryCreated::class,
      MemoryUpdated::class,
      GuestNotificationCreated::class,
    ]);

    $vidContent = str_repeat('M', 1024);

    $this->postJson('/api/v1/upload-operations', [
      'operationKey' => 'uop-notif-video',
      'guestName' => 'Andres JH',
      'tableCode' => 'Mesa 01 · Principal',
      'caption' => 'Video del vals',
      'files' => [
        [
          'fileKey' => 'vid-1',
          'originalName' => 'vals.mp4',
          'mimeType' => 'video/mp4',
          'byteSize' => strlen($vidContent),
          'chunkSize' => 4194304,
          'totalChunks' => 1,
          'sortOrder' => 0,
        ],
      ],
    ], $this->headers)->assertStatus(201);

    $vidChunk = UploadedFile::fake()->createWithContent('vals.mp4', $vidContent);
    $this->post('/api/v1/upload-operations/uop-notif-video/files/vid-1/chunks', [
      'chunkIndex' => 0,
      'chunk' => $vidChunk,
    ], $this->headers)->assertStatus(200);

    $notif = GuestNotification::where('type', 'memory')->first();
    $this->assertNotNull($notif);
    $extra = json_decode((string) $notif->extra, true);
    $this->assertSame('video', $extra['kind']);
    $this->assertSame(0, $extra['photoCount']);
    $this->assertSame(1, $extra['videoCount']);
  }

  public function test_legacy_create_memory_with_two_files_reports_album_and_notifications_endpoint_allows_viewers(): void
  {
    Event::fake([
      MemoryCreated::class,
      GuestNotificationCreated::class,
    ]);

    $f1 = UploadedFile::fake()->image('a.jpg');
    $f2 = UploadedFile::fake()->image('b.jpg');

    $this->withHeaders($this->headers)->postJson('/api/v1/memories', [
      'eventCode' => 'XV-NATALIA',
      'guestName' => 'Andres JH',
      'tableCode' => 'Mesa 01 · Principal',
      'ownerDeviceId' => 'dev_notif_publisher',
      'ownerActorKey' => 'mesa-01-principal__andres-jh',
      'caption' => 'Album de dos fotos',
      'files' => [$f1, $f2],
    ])->assertStatus(201);

    $memoryNotif = GuestNotification::where('type', 'memory')->first();
    $this->assertNotNull($memoryNotif);
    $extra = json_decode((string) $memoryNotif->extra, true);
    $this->assertSame('album', $extra['kind']);
    $this->assertSame(2, $extra['photoCount']);

    // Crear notificacion privada para Andres que no debe filtrarse a visitantes sin sesion
    GuestNotification::create([
      'event_code' => 'XV-NATALIA',
      'owner_device_id' => 'dev_notif_publisher',
      'owner_actor_key' => 'mesa-01-principal__andres-jh',
      'type' => 'reaction',
      'actor_name' => 'Invitado Secreto',
      'actor_key' => 'mesa-02__secreto',
      'memory_external_id' => Memory::first()->external_id,
      'extra' => 'likes',
      'is_read' => false,
    ]);

    // Visitante de escritorio (sin X-Device-Id / X-Actor-Key) recibe globales sin error 403 ni crash $mapper
    $guestViewRes = $this->flushHeaders()->getJson('/api/v1/notifications');
    $guestViewRes->assertStatus(200);
    $types = collect($guestViewRes->json('data.notifications'))->pluck('type')->all();
    $this->assertContains('memory', $types);
    $this->assertNotContains('reaction', $types);

    // Invitado autenticado recibe globales + privadas
    $ownerRes = $this->withHeaders($this->headers)->getJson('/api/v1/notifications');
    $ownerRes->assertStatus(200);
    $ownerTypes = collect($ownerRes->json('data.notifications'))->pluck('type')->all();
    $this->assertContains('memory', $ownerTypes);
    $this->assertContains('reaction', $ownerTypes);
  }
}
