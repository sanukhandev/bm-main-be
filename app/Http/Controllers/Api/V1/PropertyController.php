<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PropertyType;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Properties\AvailablePropertyRequest;
use App\Http\Requests\Api\V1\Properties\IndexPropertyRequest;
use App\Http\Requests\Api\V1\Properties\StorePropertyRequest;
use App\Http\Requests\Api\V1\Properties\UpdatePropertyRequest;
use App\Http\Resources\Api\V1\PropertyResource;
use App\Models\Branch;
use App\Models\CustomerRoleAssignment;
use App\Models\Property;
use App\Services\AuditService;
use App\Services\PropertyAvailabilityService;
use App\Services\PropertyProfileService;
use App\Support\Branch\BranchContext;
use App\Support\SqlLike;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertyController extends Controller
{
    public function index(IndexPropertyRequest $request, BranchContext $branchContext)
    {
        Gate::authorize('viewAny', Property::class);
        $filters = $request->validated();
        $today = CarbonImmutable::today($branchContext->branch()->timezone ?: config('app.timezone'))->toDateString();
        $occupancy = $this->currentOccupancyQuery($branchContext->id(), $today);
        $roomTotals = DB::table('property_rooms')->where('branch_id', $branchContext->id())
            ->select('property_id')->selectRaw('COUNT(*) as total_room_count')->groupBy('property_id');
        $query = Property::query()->forBranch($branchContext->id())->with('owner')->withCount('rooms')
            ->leftJoinSub($occupancy, 'current_occupancy', 'current_occupancy.property_id', '=', 'properties.id')
            ->leftJoinSub($roomTotals, 'room_totals', 'room_totals.property_id', '=', 'properties.id')
            ->addSelect('properties.*')
            ->addSelect(DB::raw('COALESCE(room_totals.total_room_count, 0) as occupancy_total_rooms'))
            ->addSelect(DB::raw('COALESCE(current_occupancy.whole_unit_count, 0) as occupancy_whole_unit_count'))
            ->addSelect(DB::raw('CASE WHEN COALESCE(current_occupancy.whole_unit_count, 0) > 0 THEN COALESCE(room_totals.total_room_count, 0) ELSE COALESCE(current_occupancy.occupied_room_count, 0) END as occupancy_occupied_rooms'));

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $pattern = SqlLike::contains($search);
            $query->where(fn ($query) => $query->whereRaw("properties.name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.property_code LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.unit_number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.plot_number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.building_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.landmark LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.address_line_1 LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.address_line_2 LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.city LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("properties.state_or_emirate LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('owner', fn ($owner) => $owner->whereRaw("display_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("customer_code LIKE ? ESCAPE '!'", [$pattern])));
        }

        $query->when($filters['status'] ?? null, fn ($query, $value) => $query->where('properties.status', $value));
        $query->when($filters['property_type'] ?? null, fn ($query, $value) => $query->where('properties.property_type', $value));
        $query->when($filters['usage'] ?? null, fn ($query, $value) => $query->where('properties.usage', $value));
        $query->when($filters['owner_customer_id'] ?? null, fn ($query, $value) => $query->where('properties.owner_customer_id', $value));
        foreach (['building_name', 'unit_number', 'plot_number', 'city', 'state_or_emirate', 'country_code', 'utilities_paid_by'] as $field) {
            $query->when($filters[$field] ?? null, fn ($query, $value) => $query->where('properties.'.$field, $value));
        }
        if (array_key_exists('area_min', $filters)) $query->where('properties.area', '>=', $filters['area_min']);
        if (array_key_exists('area_max', $filters)) $query->where('properties.area', '<=', $filters['area_max']);
        $query->when($filters['occupancy_status'] ?? null, function ($query, string $value): void {
            $rooms = 'COALESCE(room_totals.total_room_count, 0)';
            $whole = 'COALESCE(current_occupancy.whole_unit_count, 0)';
            $occupied = 'CASE WHEN '.$whole.' > 0 THEN '.$rooms.' ELSE COALESCE(current_occupancy.occupied_room_count, 0) END';
            match ($value) {
                'vacant' => $query->whereRaw($whole.' = 0 AND ('.$rooms.' = 0 OR '.$occupied.' = 0)'),
                'partially_occupied' => $query->whereRaw($rooms.' > 0 AND '.$whole.' = 0 AND '.$occupied.' > 0 AND '.$occupied.' < '.$rooms),
                'occupied' => $query->whereRaw($whole.' > 0 OR ('.$rooms.' > 0 AND '.$occupied.' >= '.$rooms),
            };
        });
        $sort = $filters['sort'] ?? '-created_at';
        $query->orderBy('properties.'.ltrim($sort, '-'), Str::startsWith($sort, '-') ? 'desc' : 'asc');

        $properties = $query->paginate($filters['per_page'] ?? 25);
        $agreementSummaries = $this->currentAgreementSummaries($branchContext->id(), $today, $properties->getCollection()->modelKeys());
        foreach ($properties as $property) {
            $totalRooms = (int) $property->occupancy_total_rooms;
            $occupiedRooms = (int) $property->occupancy_occupied_rooms;
            $property->setAttribute('occupancy_status', $totalRooms === 0
                ? ((int) $property->occupancy_whole_unit_count > 0 ? 'occupied' : 'vacant')
                : ($occupiedRooms === 0 ? 'vacant' : ($occupiedRooms >= $totalRooms ? 'occupied' : 'partially_occupied')));
            $property->setAttribute('occupied_rooms_count', $occupiedRooms);
            $property->setAttribute('active_tenant_agreements', $agreementSummaries[$property->id] ?? []);
        }

        return PropertyResource::collection($properties);
    }

    private function currentOccupancyQuery(int $branchId, string $today)
    {
        return DB::table('tenant_agreement_properties as links')
            ->join('tenant_agreements as agreements', function ($join) use ($branchId): void {
                $join->on('agreements.id', '=', 'links.tenant_agreement_id')->where('agreements.branch_id', $branchId);
            })
            ->leftJoin('tenant_agreement_property_rooms as assigned', function ($join) use ($branchId): void {
                $join->on('assigned.tenant_agreement_id', '=', 'links.tenant_agreement_id')
                    ->on('assigned.property_id', '=', 'links.property_id')->where('assigned.branch_id', $branchId);
            })
            ->where('links.branch_id', $branchId)->whereNull('agreements.deleted_at')
            ->whereIn('agreements.status', ['approved', 'commenced', 'on_hold'])
            ->where('agreements.start_date', '<=', $today)->where('agreements.end_date', '>=', $today)
            ->select('links.property_id')
            ->selectRaw('SUM(CASE WHEN assigned.property_room_id IS NULL THEN 1 ELSE 0 END) as whole_unit_count')
            ->selectRaw('COUNT(DISTINCT assigned.property_room_id) as occupied_room_count')
            ->groupBy('links.property_id');
    }

    private function currentAgreementSummaries(int $branchId, string $today, array $propertyIds): array
    {
        if ($propertyIds === []) return [];

        return DB::table('tenant_agreement_properties as links')
            ->join('tenant_agreements as agreements', function ($join) use ($branchId): void {
                $join->on('agreements.id', '=', 'links.tenant_agreement_id')->where('agreements.branch_id', $branchId);
            })
            ->join('customers as tenants', function ($join) use ($branchId): void {
                $join->on('tenants.id', '=', 'agreements.tenant_customer_id')->where('tenants.branch_id', $branchId);
            })
            ->leftJoin('tenant_agreement_property_rooms as assigned', function ($join) use ($branchId): void {
                $join->on('assigned.tenant_agreement_id', '=', 'links.tenant_agreement_id')
                    ->on('assigned.property_id', '=', 'links.property_id')->where('assigned.branch_id', $branchId);
            })
            ->where('links.branch_id', $branchId)->whereIn('links.property_id', $propertyIds)
            ->whereNull('agreements.deleted_at')->whereIn('agreements.status', ['approved', 'commenced', 'on_hold'])
            ->where('agreements.start_date', '<=', $today)->where('agreements.end_date', '>=', $today)
            ->groupBy('links.property_id', 'agreements.id', 'agreements.agreement_no', 'tenants.display_name', 'agreements.start_date', 'agreements.end_date')
            ->select('links.property_id', 'agreements.id', 'agreements.agreement_no', 'tenants.display_name as tenant_name', 'agreements.start_date', 'agreements.end_date')
            ->selectRaw('COUNT(DISTINCT assigned.property_room_id) as room_count')
            ->get()->groupBy('property_id')->map(fn ($rows) => $rows->map(fn ($row) => [
                'id' => (int) $row->id,
                'agreement_no' => $row->agreement_no,
                'tenant_name' => $row->tenant_name,
                'start_date' => $row->start_date,
                'end_date' => $row->end_date,
                'room_count' => (int) $row->room_count,
            ])->values()->all())->all();
    }

    public function available(AvailablePropertyRequest $request, BranchContext $branchContext, PropertyAvailabilityService $availability)
    {
        Gate::authorize('viewAny', Property::class);
        $filters = $request->validated();
        $query = $availability->availablePropertiesQuery(
            $branchContext->id(),
            CarbonImmutable::parse($filters['start_date']),
            CarbonImmutable::parse($filters['end_date']),
            $filters['source_owner_agreement_id'] ?? null,
            $filters['exclude_tenant_agreement_id'] ?? null,
        )->with(['owner', 'rooms'])->withCount('rooms');

        $query->when($filters['property_type'] ?? null, fn ($query, $value) => $query->where('property_type', $value));
        $query->when($filters['owner_customer_id'] ?? null, fn ($query, $value) => $query->where('owner_customer_id', $value));
        $query->when($filters['search'] ?? null, fn ($query, $value) => $query->where(fn ($query) => $query
            ->whereRaw("name LIKE ? ESCAPE '!'", [SqlLike::contains($value)])
            ->orWhereRaw("property_code LIKE ? ESCAPE '!'", [SqlLike::contains($value)])
            ->orWhereRaw("unit_number LIKE ? ESCAPE '!'", [SqlLike::contains($value)])));

        $properties = $query->orderBy('name')->paginate($filters['per_page'] ?? 25);
        foreach ($properties as $property) {
            $property->setAttribute('available_room_ids', $availability->availableRoomIds(
                $branchContext->id(), $property->id, CarbonImmutable::parse($filters['start_date']), CarbonImmutable::parse($filters['end_date']), $filters['exclude_tenant_agreement_id'] ?? null,
            ));
        }
        return PropertyResource::collection($properties);
    }

    public function store(StorePropertyRequest $request, BranchContext $branchContext): PropertyResource
    {
        Gate::authorize('create', Property::class);
        $data = $request->validated();
        $rooms = $data['rooms'] ?? [];
        unset($data['rooms']);
        $this->ensureOwnerRole($branchContext->id(), $data['owner_customer_id']);
        $data['property_code'] ??= $this->propertyCode($branchContext->branch(), $data);
        $data['name'] = ($data['name'] ?? null) ?: $this->propertyName($data);
        $property = DB::transaction(function () use ($data, $rooms, $branchContext): Property {
            $property = new Property($data);
            $property->forceFill(['branch_id' => $branchContext->id(), 'status' => 'active'])->save();
            $property->rooms()->createMany(array_map(fn (array $room): array => $room + ['branch_id' => $property->branch_id], $rooms));
            $after = $property->only($this->auditFields());
            $after['rooms'] = $this->roomAuditState($property);
            app(AuditService::class)->record('property.created', $property, null, $after, [], $branchContext->id());
            return $property;
        });

        return new PropertyResource($property->load(['owner', 'rooms']));
    }

    private function propertyCode(Branch $branch, array $data): string
    {
        $type = $data['property_type'] instanceof PropertyType ? $data['property_type']->value : (string) $data['property_type'];
        $typeCode = [
            'apartment' => 'APT', 'villa' => 'VIL', 'shop' => 'SHP', 'office' => 'OFF',
            'space' => 'SPC', 'labor_camp' => 'LC', 'warehouse' => 'WH', 'land' => 'LND', 'garage' => 'GAR',
        ][$type] ?? strtoupper(substr($type, 0, 3));
        $emirate = strtoupper(trim((string) ($data['state_or_emirate'] ?? '')));
        $emirateCode = [
            'DUBAI' => 'DXB', 'ABU DHABI' => 'AUH', 'SHARJAH' => 'SHJ', 'AJMAN' => 'AJM',
            'UMM AL QUWAIN' => 'UAQ', 'RAS AL KHAIMAH' => 'RAK', 'FUJAIRAH' => 'FUJ',
        ][$emirate] ?? strtoupper(substr(preg_replace('/[^A-Z0-9]/', '', $emirate) ?: 'UAE', 0, 3));
        $parts = [$branch->code, $emirateCode, $data['building_name'] ?? null, $data['unit_number'] ?? null, $typeCode];

        return implode('-', array_values(array_filter(array_map(function ($part): string {
            return strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $part), '-'));
        }, $parts))));
    }

    private function propertyName(array $data, ?Property $property = null): string
    {
        $building = $data['building_name'] ?? $property?->building_name;
        $unit = array_key_exists('unit_number', $data) ? $data['unit_number'] : $property?->unit_number;

        $parts = array_filter([$building, $unit], fn ($value): bool => $value !== null && trim((string) $value) !== '');

        return implode(' - ', $parts) ?: ($property?->property_code ?? $data['property_code']);
    }

    public function show(Property $property): PropertyResource
    {
        Gate::authorize('view', $property);

        return new PropertyResource($property->load(['owner', 'rooms']));
    }

    public function profile(Property $property, Request $request, PropertyProfileService $profileService): array
    {
        Gate::authorize('view', $property);

        return [
            'data' => [
                'property' => (new PropertyResource($property->load(['owner', 'rooms'])))->resolve(),
                'profile' => $profileService->build($property, $request->user()->hasPermission('accounts.view', $property->branch_id)),
            ],
        ];
    }

    public function update(UpdatePropertyRequest $request, Property $property, BranchContext $branchContext): PropertyResource
    {
        Gate::authorize('update', $property);
        $data = $request->validated();
        $rooms = $data['rooms'] ?? null;
        unset($data['rooms']);
        if (! ($data['name'] ?? null) && (array_key_exists('name', $data) || isset($data['building_name']) || isset($data['unit_number']))) {
            $data['name'] = $this->propertyName($data, $property);
        }
        $before = $property->only($this->auditFields());
        $before['rooms'] = $this->roomAuditState($property);
        DB::transaction(function () use ($data, $rooms, $property, $before): void {
            $property->newQuery()->whereKey($property->getKey())->lockForUpdate()->firstOrFail();
            $existingRooms = $rooms === null ? collect() : $property->rooms()->lockForUpdate()->get();
            $incomingRoomNumbers = collect($rooms ?? [])->map(fn (array $room) => mb_strtolower(trim($room['room_number'])));
            $removedRoomIds = $existingRooms
                ->filter(fn ($room) => ! $incomingRoomNumbers->contains(mb_strtolower(trim($room->room_number))))
                ->pluck('id');
            if ($removedRoomIds->isNotEmpty() && DB::table('tenant_agreement_property_rooms')->whereIn('property_room_id', $removedRoomIds)->exists()) {
                throw new ApiException('PROPERTY_ROOM_IN_USE', 'A room linked to a tenant agreement cannot be removed. You can still update its details.', 409);
            }

            $property->update($data);
            if ($rooms !== null) {
                $existingByNumber = $existingRooms->keyBy(fn ($room) => mb_strtolower(trim($room->room_number)));
                foreach ($rooms as $room) {
                    $existing = $existingByNumber->get(mb_strtolower(trim($room['room_number'])));
                    if ($existing) {
                        $existing->update(['details' => $room['details'] ?? null, 'utilities' => $room['utilities'] ?? null]);
                    } else {
                        $property->rooms()->create($room + ['branch_id' => $property->branch_id]);
                    }
                }
                if ($removedRoomIds->isNotEmpty()) {
                    $property->rooms()->whereIn('id', $removedRoomIds)->delete();
                }
            }
            $after = $property->only($this->auditFields());
            $after['rooms'] = $this->roomAuditState($property);
            app(AuditService::class)->record('property.updated', $property, $before, $after, [], $property->branch_id);
        });

        return new PropertyResource($property->refresh()->load(['owner', 'rooms']));
    }

    public function destroy(Property $property, AuditService $audit): Response
    {
        Gate::authorize('delete', $property);
        $before = $property->only(['property_code', 'name', 'status']);
        $property->forceFill(['status' => 'archived'])->save();
        $property->delete();
        $audit->record('property.deleted', $property, $before, [...$before, 'status' => 'archived'], [], $property->branch_id);

        return response()->noContent();
    }

    private function ensureOwnerRole(int $branchId, int $customerId): void
    {
        if (! CustomerRoleAssignment::query()->where('branch_id', $branchId)->where('customer_id', $customerId)->where('role', 'owner')->exists()) {
            throw new ApiException('OWNER_ROLE_REQUIRED', 'The selected customer is not an owner.', 422);
        }
    }

    private function auditFields(): array
    {
        return ['owner_customer_id', 'property_code', 'unit_number', 'plot_number', 'usage', 'property_type', 'name', 'building_name', 'landmark', 'state_or_emirate', 'area', 'utilities_paid_by', 'status'];
    }

    private function roomAuditState(Property $property): array
    {
        return $property->rooms()->orderBy('room_number')->get(['room_number', 'details', 'utilities'])->toArray();
    }

}
