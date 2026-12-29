<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('rule', 64);
            $table->string('source_ip', 45);
            $table->timestamp('bucket_start')->useCurrent();
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('last_event_id');
            $table->timestamp('detected_at')->useCurrent();
            $table->timestamp('last_detected_at')->useCurrent();
            $table->timestamp('acknowledged_at')->nullable()->index();
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->unsignedBigInteger('acknowledged_event_id')->nullable();
            $table->uuid('acknowledged_request_id')->nullable();
            $table->unique(['rule', 'source_ip', 'bucket_start']);
        });
        Schema::create('security_alert_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_id')->constrained('security_alerts')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('last_event_id');
            $table->uuid('request_id')->index();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('security_alert_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('window_minutes');
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('updated_by');
            $table->timestamp('updated_at')->useCurrent();
        });
        Schema::create('security_alert_settings_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('window_minutes');
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('actor_id');
            $table->uuid('request_id')->index();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security alerts must be preserved; use a reviewed archival procedure before removing them.');
    }
};
