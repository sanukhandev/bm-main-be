<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PropertyRoomResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'room_number' => $this->room_number, 'unit_type' => $this->unit_type, 'details' => $this->details, 'utilities' => $this->utilities];
    }
}
