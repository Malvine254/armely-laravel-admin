<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 80);
            $table->string('outcome', 16);
            $table->string('application', 32)->default('corporate');
            $table->uuid('request_id')->index();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->char('account_hash', 64)->nullable()->index();
            $table->string('source_ip', 45)->nullable()->index();
            $table->string('browser', 32)->nullable();
            $table->string('form_name', 64)->nullable()->index();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security event records must be preserved; use a reviewed archival procedure before removing them.');
    }
};
