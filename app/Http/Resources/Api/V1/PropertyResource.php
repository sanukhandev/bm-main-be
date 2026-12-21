<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PropertyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'owner_customer_id' => $this->owner_customer_id,
            'owner' => new CustomerResource($this->whenLoaded('owner')),
            'property_code' => $this->property_code,
            'unit_number' => $this->unit_number,
            'unit_number_type' => $this->unit_number_type,
            'plot_number' => $this->plot_number,
            'usage' => $this->usage,
            'property_type' => $this->property_type,
            'name' => $this->name,
            'building_name' => $this->building_name,
            'landmark' => $this->landmark,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'city' => $this->city,
            'state_or_emirate' => $this->state_or_emirate,
            'country_code' => $this->country_code,
            'area' => $this->area,
            'area_unit' => $this->area_unit,
            'utilities_paid_by' => $this->utilities_paid_by,
            'rooms' => PropertyRoomResource::collection($this->whenLoaded('rooms')),
            'available_room_ids' => $this->when(array_key_exists('available_room_ids', $this->resource->getAttributes()), $this->available_room_ids),
            'rooms_count' => $this->whenCounted('rooms'),
            'occupancy_status' => $this->when(array_key_exists('occupancy_status', $this->resource->getAttributes()), $this->occupancy_status),
            'occupied_rooms_count' => $this->when(array_key_exists('occupied_rooms_count', $this->resource->getAttributes()), $this->occupied_rooms_count),
            'active_tenant_agreements' => $this->when(array_key_exists('active_tenant_agreements', $this->resource->getAttributes()), $this->active_tenant_agreements),
            'status' => $this->status,
            'notes' => $this->notes,
            'metadata_json' => $this->metadata_json,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
