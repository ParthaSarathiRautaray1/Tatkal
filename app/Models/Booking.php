<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    protected $fillable = ['pnr',
                           'user_id',
                           'journey_id',
                           'status',
                           'fare_paise'
                        ];

    // booking_seats is the pivot
    public function seats()
    {
        return $this->belongsToMany(Seat::class, 'booking_seats');
    }

    public function passengers()
    {
        return $this->hasMany(Passenger::class);
    }

    public function journey()
    {
        return $this->belongsTo(Journey::class);
    }
}
