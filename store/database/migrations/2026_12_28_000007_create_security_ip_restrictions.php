<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_ip_restrictions', function (Blueprint $table) {
            $table->id();
            $table->string('network', 49);
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by');
            $table->uuid('created_request_id');
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->uuid('revoked_request_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Security IP restriction records must be preserved; use a reviewed archival procedure before removing them.');
    }
};
