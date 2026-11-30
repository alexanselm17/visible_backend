<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['advert_submissions', 'advert_images'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'layout')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->string('layout', 40)->nullable());
            }
        }
    }

    public function down(): void
    {
        // Preserve approved design choices and published/reposted advert history.
    }
};
