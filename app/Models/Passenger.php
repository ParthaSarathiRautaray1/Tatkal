<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Passenger extends Model
{
    public $timestamps = false;
    protected $fillable = ['booking_id', 'name', 'age', 'seat_id'];

    public function seat()
    {
        return $this->belongsTo(Seat::class);
    }
}
