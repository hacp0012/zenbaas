<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'max_functions_per_app')) {
                $table->unsignedInteger('max_functions_per_app')->nullable()->default(2)->after('max_push_devices_per_app');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'max_functions_per_app')) {
                $table->dropColumn('max_functions_per_app');
            }
        });
    }
};
