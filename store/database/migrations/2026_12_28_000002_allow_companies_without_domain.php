<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('domain')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('companies')->whereNull('domain')->exists()) {
            throw new RuntimeException('Cannot require company domains while companies without domains exist.');
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->string('domain')->nullable(false)->change();
        });
    }
};
