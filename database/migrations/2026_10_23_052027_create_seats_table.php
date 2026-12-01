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
        Schema::create('seats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('journey_id');
            $table->char('coach', 3);                                   // S1 .. S18
            $table->smallInteger('berth');                              // 1 .. 72
            $table->enum('berth_type', ['LB', 'MB', 'UB', 'SL', 'SU']); // lower, middle, upper, side lower, side upper
            $table->enum('quota', ['GN', 'TQ']);                        // general, Tatkal
            $table->enum('status', ['AVAILABLE', 'HELD', 'BOOKED'])->default('AVAILABLE');
            $table->unsignedBigInteger('booking_id')->nullable();       // who owns this berth
            $table->dateTime('held_until')->nullable();                 // used from M03 (5-minute hold)
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seats');
    }
};
