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
        Schema::dropIfExists('activity_gear');
        Schema::dropIfExists('gear_items');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('gear_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('model')->nullable();
            $table->string('type', 32)->index();
            $table->string('default_sport', 32)->nullable()->index();
            $table->string('sensor_serial', 64)->nullable()->index();
            $table->double('initial_distance_meters')->default(0);
            $table->double('max_distance_meters')->nullable();
            $table->string('purchased_at', 10)->nullable();
            $table->string('retired_at', 10)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('activity_gear', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('gear_item_id')->constrained('gear_items')->cascadeOnDelete();
            $table->string('assignment_source', 16)->default('manual');
            $table->timestamps();

            $table->unique(['activity_id', 'gear_item_id']);
            $table->index('gear_item_id');
        });
    }
};
