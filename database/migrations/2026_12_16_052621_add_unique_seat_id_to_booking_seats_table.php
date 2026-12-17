<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database's own "no berth is sold twice" rule (M03 step 03.3).
 *
 * booking_seats now means "who holds this berth right now", so a seat_id may appear once.
 * The history of cancelled tickets stays in passengers (booking_id + seat_id).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Fails with "Duplicate entry" if confirmed bookings still share a berth (old Run B data):
     * those rows are not removed here, because choosing who loses the berth is not a migration's job.
     */
    public function up(): void
    {
        // Until now cancelling left these rows behind; they would block the berth from being sold again.
        DB::table('booking_seats')
            ->whereIn('booking_id', DB::table('bookings')->select('id')->where('status', 'CANCELLED'))
            ->delete();

        Schema::table('booking_seats', function (Blueprint $table) {
            $table->unique('seat_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_seats', function (Blueprint $table) {
            $table->dropUnique(['seat_id']);
        });
    }
};
