<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_domain_policies', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 253)->unique();
            $table->string('action', 10);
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
    }

    public function down(): void
    {
        throw new RuntimeException('Security domain policy records must be preserved; use a reviewed archival procedure before removing them.');
    }
};
