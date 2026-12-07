<?php

namespace App\Http\Resources;

use App\Models\Passenger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Passenger
 */
class PassengerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $seat = $this->relationLoaded('seat') ? $this->seat : null;

        return [
            'name' => $this->name,
            'age' => $this->age,
            'berth' => $seat ? $seat->coach.'-'.$seat->berth : null, // "S3-17"
            'berth_type' => $seat?->berth_type,                    // LB, MB, UB, SL, SU
        ];
    }
}
