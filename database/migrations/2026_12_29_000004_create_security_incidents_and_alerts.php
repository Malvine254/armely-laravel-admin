<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('rule', 64);
            $table->string('source_ip', 45);
            $table->dateTime('bucket_start');
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('last_event_id');
            $table->dateTime('detected_at');
            $table->dateTime('last_detected_at');
            $table->dateTime('acknowledged_at')->nullable()->index();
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
            $table->dateTime('created_at');
        });

        Schema::create('security_alert_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('window_minutes');
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('updated_by');
            $table->dateTime('updated_at');
        });

        Schema::create('security_alert_settings_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('window_minutes');
            $table->unsignedInteger('failed_logins');
            $table->unsignedInteger('blocked_events');
            $table->unsignedBigInteger('actor_id');
            $table->uuid('request_id')->index();
            $table->dateTime('created_at');
        });

        Schema::create('security_incidents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id')->unique();
            $table->string('status', 20)->index();
            $table->unsignedBigInteger('opened_by');
            $table->unsignedBigInteger('updated_by');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });

        Schema::create('security_incident_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained('security_incidents')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('status', 20);
            $table->string('note', 1000);
            $table->uuid('request_id')->index();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security alerts and incident history must be preserved; use a reviewed archival procedure before removing them.');
    }
};
