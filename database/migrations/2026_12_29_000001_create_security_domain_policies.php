<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_domain_policies', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 253)->unique();
            $table->string('action', 10);
            $table->string('source', 10)->default('manual');
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
        });
        Schema::create('security_domain_policy_history', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 253);
            $table->string('action', 10);
            $table->unsignedBigInteger('actor_id');
            $table->uuid('request_id')->index();
            $table->timestamp('created_at')->useCurrent();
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
        throw new RuntimeException('Security domain policies and feed state must be preserved; use a reviewed archival procedure before removing them.');
    }
};
