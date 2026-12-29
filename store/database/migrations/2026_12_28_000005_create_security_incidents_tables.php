<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('security_events')->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->unsignedBigInteger('opened_by');
            $table->unsignedBigInteger('updated_by');
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('security_incident_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained('security_incidents')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('status', 20);
            $table->text('note');
            $table->uuid('request_id')->index();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security incident records must be preserved; use a reviewed archival procedure before removing them.');
    }
};
