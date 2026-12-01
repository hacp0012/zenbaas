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
        Schema::table('app_functions', function (Blueprint $table): void {
            $table->string('runtime', 16)->default('php')->index()->after('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('app_functions', function (Blueprint $table): void {
            $table->dropIndex(['runtime']);
            $table->dropColumn('runtime');
        });
    }
};
