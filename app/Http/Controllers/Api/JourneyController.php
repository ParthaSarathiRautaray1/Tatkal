<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Journey;
use App\Models\Seat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JourneyController extends Controller
{
    // GET /api/v1/journeys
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
                'train' => $journey->train->train_no.' '.$journey->train->name,
                'tatkal_opens_at' => $journey->tatkal_opens_at->toIso8601String(),
            ];
        });
    }

    //  GET /api/v1/journeys/{id}/availability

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

    // GET /api/v1/journeys/{id}/audit

    public function audit(int $id): array
    {
        $journey = Journey::with('train')->findOrFail($id);

        $seats = Seat::where('journey_id', $id)
            ->where('quota', 'TQ')
            ->orderBy('id')
            ->get(['id', 'coach', 'berth', 'berth_type', 'status']);

        // Every (berth, booking) pair for confirmed bookings on this journey.
        // The same seat_id appearing in several rows = one berth sold several times.
        $sales = DB::table('booking_seats as bs')
            ->join('bookings as b', 'b.id', '=', 'bs.booking_id')
            ->leftJoin('users as u', 'u.id', '=', 'b.user_id')
            ->where('b.journey_id', $id)
            ->where('b.status', 'CONFIRMED')
            ->orderBy('b.id')
            ->get(['bs.seat_id', 'b.pnr', 'b.created_at', 'u.name as user_name'])
            ->groupBy('seat_id');

        $berths = $seats->map(function (Seat $seat) use ($sales) {
            $holders = $sales->get($seat->id, collect());

            return [
                'seat_id' => $seat->id,
                'berth' => $seat->coach.'-'.$seat->berth,
                'coach' => $seat->coach,
                'berth_type' => $seat->berth_type,
                'status' => $seat->status,
                'times_sold' => $holders->count(),
                'bookings' => $holders->map(fn ($row) => [
                    'pnr' => $row->pnr,
                    'user' => $row->user_name,
                    'booked_at' => $row->created_at,
                ])->values(),
            ];
        });

        $confirmedBookings = $sales->flatten(1)->pluck('pnr')->unique()->count();
        $berthsSold = $berths->where('times_sold', '>', 0)->count();

        return [
            'journey_id' => $journey->id,
            'train' => $journey->train->train_no.' '.$journey->train->name,
            'journey_date' => $journey->journey_date->toDateString(),
            'summary' => [
                'tq_berths' => $seats->count(),
                'available' => $seats->where('status', 'AVAILABLE')->count(),
                'confirmed_bookings' => $confirmedBookings,
                'berths_sold' => $berthsSold,
                'berths_sold_twice' => $berths->where('times_sold', '>', 1)->count(),
                'worst_times_sold' => (int) $berths->max('times_sold'),
                'passengers_without_own_berth' => $berths->sum('times_sold') - $berthsSold,
            ],
            'berths' => $berths->values(),
        ];
    }
}
