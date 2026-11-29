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
        Schema::table('activity_streams', function (Blueprint $table): void {
            $table->unsignedSmallInteger('parser_version')
                ->default(1)
                ->index()
                ->after('weather_snapshots');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_streams', function (Blueprint $table): void {
            $table->dropIndex(['parser_version']);
            $table->dropColumn('parser_version');
        });
    }
};
