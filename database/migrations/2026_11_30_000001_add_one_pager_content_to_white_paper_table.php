<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * White papers get the same structured "one-pager" preview source as case studies
 * (filled automatically from the uploaded PDF in the admin portal), kept separate
 * from `body` so listing-card summaries stay plain prose.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('white_paper') || Schema::hasColumn('white_paper', 'one_pager_content')) {
            return;
        }

        Schema::table('white_paper', function (Blueprint $table) {
            $table->longText('one_pager_content')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('white_paper') || !Schema::hasColumn('white_paper', 'one_pager_content')) {
            return;
        }

        Schema::table('white_paper', function (Blueprint $table) {
            $table->dropColumn('one_pager_content');
        });
    }
};
