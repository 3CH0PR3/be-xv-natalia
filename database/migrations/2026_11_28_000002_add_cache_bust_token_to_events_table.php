<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
  public function up(): void
  {
    Schema::table('events', function (Blueprint $table): void {
      $table->string('cache_bust_token', 32)->nullable()->after('epoch');
    });

    // Poblar con un token inicial en todos los eventos existentes
    DB::table('events')->update([
      'cache_bust_token' => Str::random(12),
    ]);
  }

  public function down(): void
  {
    Schema::table('events', function (Blueprint $table): void {
      $table->dropColumn('cache_bust_token');
    });
  }
};
