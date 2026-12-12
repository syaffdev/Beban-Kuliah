<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (
            Schema::hasTable('table_availability_exceptions') &&
            ! Schema::hasTable('availability_exceptions')
        ) {
            Schema::rename(
                'table_availability_exceptions',
                'availability_exceptions'
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (
            Schema::hasTable('availability_exceptions') &&
            ! Schema::hasTable('table_availability_exceptions')
        ) {
            Schema::rename(
                'availability_exceptions',
                'table_availability_exceptions'
            );
        }
    }
};
