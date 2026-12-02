<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Journey extends Model
{
    public $timestamps = false;
    protected $fillable = ['train_id', 'journey_date', 'tatkal_opens_at'];
    protected $casts = ['journey_date' => 'date', 'tatkal_opens_at' => 'datetime'];

    public function train()
    {
        return $this->belongsTo(Train::class);
    }

    public function bookings()
    {
        return $this->belongsToMany(Booking::class,'booking_seats');
    }
}
