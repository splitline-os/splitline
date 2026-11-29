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
            $table->json('workout_intervals')->nullable()->after('jumps');
            $table->json('surface_segments')->nullable()->after('workout_intervals');
            $table->json('trail_sections')->nullable()->after('surface_segments');
            $table->json('events')->nullable()->after('trail_sections');
            $table->json('devices')->nullable()->after('events');
            $table->json('weather_snapshots')->nullable()->after('devices');
        });

        Schema::table('activity_derived_metrics', function (Blueprint $table): void {
            $table->json('sensor_analytics')->nullable()->after('pace_cv_pct');
        });

        Schema::table('activities', function (Blueprint $table): void {
            $table->integer('water_consumed_ml')->nullable()->after('sweat_loss_ml');
            $table->integer('calories_consumed')->nullable()->after('water_consumed_ml');
            $table->float('recovery_time_hours')->nullable()->after('calories_consumed');
        });

        Schema::table('gear_items', function (Blueprint $table): void {
            $table->string('sensor_serial', 64)->nullable()->index()->after('default_sport');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gear_items', function (Blueprint $table): void {
            $table->dropIndex(['sensor_serial']);
            $table->dropColumn('sensor_serial');
        });

        Schema::table('activities', function (Blueprint $table): void {
            $table->dropColumn([
                'water_consumed_ml',
                'calories_consumed',
                'recovery_time_hours',
            ]);
        });

        Schema::table('activity_derived_metrics', function (Blueprint $table): void {
            $table->dropColumn('sensor_analytics');
        });

        Schema::table('activity_streams', function (Blueprint $table): void {
            $table->dropColumn([
                'workout_intervals',
                'surface_segments',
                'trail_sections',
                'events',
                'devices',
                'weather_snapshots',
            ]);
        });
    }
};
