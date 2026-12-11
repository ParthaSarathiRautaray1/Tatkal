<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the two paged lists (M02 step 02.8).
 *
 * - bookings(user_id, id): GET /bookings reads "WHERE user_id = ? ORDER BY id DESC"
 *   and the cursor adds "AND id < ?", so this one index serves the filter, the sort
 *   and the cursor without a scan of every user's bookings.
 * - journeys(journey_date, train_id): GET /journeys reads one date ordered by train.
 *   The existing unique(train_id, journey_date) starts with train_id, so it cannot
 *   be used to find a date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->index(['user_id', 'id']);
        });

        Schema::table('journeys', function (Blueprint $table) {
            $table->index(['journey_date', 'train_id']);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'id']);
        });

        Schema::table('journeys', function (Blueprint $table) {
            $table->dropIndex(['journey_date', 'train_id']);
        });
    }
};
