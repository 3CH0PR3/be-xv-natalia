<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  /**
   * Agrega:
   *   published_at  — timestamp de primera publicación/aprobación (NULL = no publicada).
   *   hot_score     — score entero para ordenar el feed.
   *
   * hot_score combina recencia + engagement:
   *   - Foto nueva (publicada hace ≤ 30 min)  → arranca con 1000
   *   - Foto publicada hace ≤ 2 h             → arranca con 200
   *   - Al acumular interacciones, ManageMemoryReactionCountersAction
   *     recalcula hot_score = engagement_score + boost_por_recencia
   *
   * Al ser columna real, el cursor de Laravel puede serializarla
   * correctamente en cursorPaginate().
   */
  public function up(): void
  {
    Schema::table('memories', function (Blueprint $table): void {
      $table->timestamp('published_at')->nullable()->after('status');
      $table->unsignedInteger('hot_score')->default(0)->after('engagement_score');

      // Índice compuesto para ORDER BY hot_score DESC, published_at DESC, id DESC
      $table->index(['hot_score', 'published_at', 'id'], 'memories_hot_cursor_idx');
    });

    // Backfill: published_at = created_at para registros ya aprobados
    DB::statement("
      UPDATE memories
      SET published_at = created_at
      WHERE published_at IS NULL
        AND status = 'approved'
    ");

    // Backfill hot_score inicial:
    //   Si tiene published_at reciente (< 2h): engagement_score + 200
    //   Si tiene published_at antiguo: igual que engagement_score
    //   Sin published_at: 0
    $recentWindowCondition = DB::getDriverName() === 'sqlite'
      ? "(strftime('%s', 'now') - strftime('%s', published_at)) <= 7200"
      : 'TIMESTAMPDIFF(MINUTE, published_at, NOW()) <= 120';

    DB::statement("
      UPDATE memories
      SET hot_score = CASE
        WHEN published_at IS NOT NULL
          AND {$recentWindowCondition}
        THEN engagement_score + 200
        WHEN published_at IS NOT NULL
        THEN engagement_score
        ELSE 0
      END
    ");
  }

  public function down(): void
  {
    Schema::table('memories', function (Blueprint $table): void {
      $table->dropIndex('memories_hot_cursor_idx');
      $table->dropColumn(['published_at', 'hot_score']);
    });
  }
};
