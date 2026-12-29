<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['subject_id', 'session_id'] as $column) {
            if (! Schema::hasColumn('security_events', $column)) {
                Schema::table('security_events', function (Blueprint $table) use ($column) {
                    $table->unsignedBigInteger($column)->nullable()->index();
                });
            }
        }

        Schema::create('security_admin_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('session_hash', 64)->unique();
            $table->unsignedBigInteger('admin_id')->index();
            $table->char('account_hash', 64)->index();
            $table->string('source_ip', 45)->nullable()->index();
            $table->string('browser', 32)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_activity')->index();
            $table->dateTime('revoked_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Administrator session and security event history must be preserved; use a reviewed archival procedure before removing them.');
    }
};
