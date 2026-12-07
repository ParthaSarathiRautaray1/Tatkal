<?php

namespace App\Http\Resources;

use App\Models\Journey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One train on one date. Used on its own (journey search) and inside a booking.
 *
 * @mixin Journey
 */
class JourneyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'date' => $this->journey_date->toDateString(),
            'tatkal_opens_at' => $this->tatkal_opens_at->toIso8601String(),
            'train' => TrainResource::make($this->whenLoaded('train')),
        ];
    }
}
