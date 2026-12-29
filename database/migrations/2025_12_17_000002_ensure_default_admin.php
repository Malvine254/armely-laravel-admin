<?php

namespace Database\Migrations;

use Illuminate\Database\Migrations\Migration;
return new class extends Migration
{
    public function up(): void
    {
        // Administrator provisioning is an explicit operational step.
    }

    public function down(): void
    {
        // No rollback needed for data insertion
    }
};
