<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table) {
            $table->unsignedBigInteger('subject_id')->nullable()->index();
            $table->unsignedBigInteger('session_id')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security event records must be preserved; use a reviewed archival procedure before removing event details.');
    }
};
