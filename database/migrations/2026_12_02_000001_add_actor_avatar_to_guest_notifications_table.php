<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_notifications', function (Blueprint $table): void {
            $table->string('actor_avatar_url', 500)->nullable()->after('actor_key');
        });
    }

    public function down(): void
    {
        Schema::table('guest_notifications', function (Blueprint $table): void {
            $table->dropColumn('actor_avatar_url');
        });
    }
};
