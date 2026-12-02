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
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->char('pnr', 10)->unique();          // 10-digit PNR, like IRCTC
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('journey_id');
            $table->string('status', 16);               // CONFIRMED for now; a full state machine in M03  // cancell will come later 
            $table->integer('fare_paise')->nullable();  // money in paise (integers), never floats
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
