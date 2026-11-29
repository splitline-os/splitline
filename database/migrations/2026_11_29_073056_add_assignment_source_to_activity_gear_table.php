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
        Schema::table('activity_gear', function (Blueprint $table): void {
            $table->string('assignment_source', 16)->default('manual')->after('gear_item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_gear', function (Blueprint $table): void {
            $table->dropColumn('assignment_source');
        });
    }
};
