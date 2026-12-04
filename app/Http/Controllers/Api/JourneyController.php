<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Journey;
use App\Models\Seat;
use Illuminate\Http\Request;

class JourneyController extends Controller
{
    // GET /api/journeys
    public function index(Request $request)
    {
        $date = $request->query('date', now()->addDay()->toDateString());

        $journeys = Journey::with('train')
            ->whereDate('journey_date', $date)
            ->limit(50)
            ->get();

        return $journeys->map(function ($journey) {
            return [
                'journey_id' => $journey->id,
                'train' => $journey->train->train_no . ' ' . $journey->train->name,
                'tatkal_opens_at' => $journey->tatkal_opens_at->toIso8601String(),
            ];
        });
    }

    //  GET /api/journeys/{id}/availability
    
    public function availability(int $id)
    {
        $availableSeats = Seat::where('journey_id', $id)
            ->where('quota', 'TQ')
            ->where('status', 'AVAILABLE')
            ->count();

        return [
            'journey_id' => $id,
            'tatkal_available' => $availableSeats,
        ];
    }
}
