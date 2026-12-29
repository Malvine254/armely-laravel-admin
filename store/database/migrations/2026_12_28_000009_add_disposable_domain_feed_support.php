<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('security_domain_policies', function (Blueprint $table) {
            $table->string('source', 10)->default('manual');
        });

        Schema::create('security_domain_feed_status', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('content_hash', 64);
            $table->unsignedInteger('domain_count');
            $table->timestamp('refreshed_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Disposable domain feed state must be preserved; use a reviewed archival procedure before removing it.');
    }
};
