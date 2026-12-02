<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Seat extends Model
{
    public $timestamps = false;      // seats table has no created_at / updated_at
    protected $fillable = [
        'journey_id',
        'coach',
        'berth',
        'berth_type',
        'quota',
        'status',
        'booking_id',
        'held_until'
    ];
    protected $casts = ['held_until' => 'datetime'];

    public function journey()
    {
        return $this->belongsTo(Journey::class);
    }

    public function bookings()
    {
        return $this->belongsToMany(Booking::class,'booking_seats');
    }
}
