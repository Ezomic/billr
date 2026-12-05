<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->dropUnique(['external_source', 'external_ref']);
            $table->unique(['user_id', 'external_source', 'external_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'external_source', 'external_ref']);
            $table->unique(['external_source', 'external_ref']);
        });
    }
};
