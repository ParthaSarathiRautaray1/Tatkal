<?php

namespace App\Http\Resources;

use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One booking (a PNR), as every booking endpoint sends it.
 *
 * "journey" and "passengers" appear only when the controller loaded them,
 * and "passenger_count" only when it counted them, so a list stays light.
 *
 * @mixin Booking
 */
class BookingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'pnr' => $this->pnr,
            'status' => $this->status,
            // Money goes out as whole paise (an integer), never as a float in rupees.
            'fare_paise' => $this->fare_paise,
            'booked_at' => $this->created_at?->toIso8601String(),
            'journey' => JourneyResource::make($this->whenLoaded('journey')),
            'passenger_count' => $this->whenCounted('passengers'),
            'passengers' => PassengerResource::collection($this->whenLoaded('passengers')),
        ];
    }
}
