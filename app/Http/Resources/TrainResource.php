<?php

namespace App\Http\Resources;

use App\Models\Train;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Train
 */
class TrainResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->train_no,
            'name' => $this->name,
        ];
    }
}
