<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('memory_media_items', function (Blueprint $table): void {
      $table->string('optimized_path', 255)->nullable()->after('poster_path');
      $table->unsignedBigInteger('optimized_byte_size')->nullable()->after('byte_size');
      $table->unsignedInteger('video_width')->nullable()->after('optimized_byte_size');
      $table->unsignedInteger('video_height')->nullable()->after('video_width');
      $table->string('video_codec', 32)->nullable()->after('video_height');
    });
  }

  public function down(): void
  {
    Schema::table('memory_media_items', function (Blueprint $table): void {
      $table->dropColumn([
        'optimized_path',
        'optimized_byte_size',
        'video_width',
        'video_height',
        'video_codec',
      ]);
    });
  }
};
