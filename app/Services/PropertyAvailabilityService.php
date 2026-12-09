<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\OwnerAgreement;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PropertyAvailabilityService
{
    public const BLOCKING_TENANT_STATUSES = ['draft', 'pending_approval', 'approved', 'commenced', 'on_hold'];

    public const NON_BLOCKING_TENANT_STATUSES = ['cancelled', 'terminated', 'expired'];

    public const NON_USABLE_OWNER_STATUSES = ['cancelled', 'terminated', 'expired'];

    public function lockProperties(int $branchId, array $propertyIds): array
    {
        $ids = collect($propertyIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        return Property::query()->forBranch($branchId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->all();
    }

    public function assertAvailable(int $branchId, array $properties, CarbonImmutable $startDate, CarbonImmutable $endDate, ?int $excludeAgreementId = null, bool $requireRoomSelection = false): void
    {
        $conflicts = [];
        foreach ($properties as $property) {
            $propertyId = (int) (is_array($property) ? $property['property_id'] : $property);
            $roomIds = array_values(array_unique(array_map('intval', is_array($property) ? ($property['room_ids'] ?? []) : [])));
            if ($roomIds !== []) {
                $valid = DB::table('property_rooms')->where('branch_id', $branchId)->where('property_id', $propertyId)->whereIn('id', $roomIds)->count();
                if ($valid !== count($roomIds)) {
                    throw new ApiException('INVALID_PROPERTY_ROOMS', 'Selected rooms must belong to their selected property.', 422);
                }
            } elseif ($requireRoomSelection && DB::table('property_rooms')->where('branch_id', $branchId)->where('property_id', $propertyId)->exists()) {
                throw new ApiException('PROPERTY_ROOM_REQUIRED', 'Select at least one available room for each property that has rooms.', 422);
            }

            $conflict = DB::table('tenant_agreement_properties as occupancy')
                ->join('tenant_agreements as tenants', 'tenants.id', '=', 'occupancy.tenant_agreement_id')
                ->where('occupancy.branch_id', $branchId)->where('occupancy.property_id', $propertyId)
                ->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')
                ->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)
                ->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                ->when($excludeAgreementId, fn ($query) => $query->where('tenants.id', '!=', $excludeAgreementId))
                ->where(function ($query) use ($branchId, $roomIds): void {
                    if ($roomIds === []) return;
                    $query->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('tenant_agreement_property_rooms as assigned')
                        ->whereColumn('assigned.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('assigned.property_id', 'occupancy.property_id')->where('assigned.branch_id', $branchId));
                    if ($roomIds !== []) {
                        $query->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('tenant_agreement_property_rooms as assigned')
                            ->whereColumn('assigned.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('assigned.property_id', 'occupancy.property_id')
                            ->where('assigned.branch_id', $branchId)->whereIn('assigned.property_room_id', $roomIds));
                    }
                })->exists();
            if ($conflict) $conflicts[] = ['property_id' => $propertyId, 'message' => 'One or more selected rooms overlap an existing tenant agreement.'];
        }

        if ($conflicts !== []) {
            throw new ApiException('PROPERTY_NOT_AVAILABLE', 'One or more selected properties or rooms are not available for the requested period.', 409, ['properties' => $conflicts]);
        }
    }

    public function assertOwnerCoverage(int $branchId, array $properties, CarbonImmutable $startDate, CarbonImmutable $endDate, bool $allowOutsideCoverage = false): array
    {
        $coverages = [];
        foreach ($properties as $property) {
            $ownerAgreement = OwnerAgreement::query()->forBranch($branchId)->whereKey($property['source_owner_agreement_id'])->first();
            if (! $ownerAgreement || in_array($ownerAgreement->status, self::NON_USABLE_OWNER_STATUSES, true)) {
                throw new ApiException('PROPERTY_COVERAGE_REQUIRED', 'Each tenant property must be covered by a valid source owner agreement.', 422);
            }
            $covered = DB::table('owner_agreement_properties')->where('branch_id', $branchId)->where('property_id', $property['property_id'])->where('owner_agreement_id', $ownerAgreement->id)->exists();
            if (! $covered) throw new ApiException('PROPERTY_COVERAGE_REQUIRED', 'Each tenant property must be covered by its source owner agreement.', 422);
            $ownerStartDate = CarbonImmutable::parse($ownerAgreement->start_date);
            $ownerEndDate = CarbonImmutable::parse($ownerAgreement->end_date);
            if (! $allowOutsideCoverage && ($startDate->lt($ownerStartDate) || $endDate->gt($ownerEndDate))) {
                throw new ApiException('OWNER_AGREEMENT_DATE_COVERAGE_REQUIRED', 'Tenant agreement dates must be within the source owner agreement period.', 422);
            }
            $coverages[] = ['property_id' => (int) $property['property_id'], 'owner_agreement_id' => (int) $ownerAgreement->id, 'start_date' => $ownerStartDate->toDateString(), 'end_date' => $ownerEndDate->toDateString()];
        }
        return $coverages;
    }

    public function availablePropertiesQuery(int $branchId, CarbonImmutable $startDate, CarbonImmutable $endDate, ?int $sourceOwnerAgreementId = null, ?int $excludeTenantAgreementId = null): Builder
    {
        $query = Property::query()->forBranch($branchId)->where('properties.status', 'active');
        $query->whereExists(function ($subquery) use ($branchId, $startDate, $endDate, $sourceOwnerAgreementId) {
            $subquery->selectRaw('1')->from('owner_agreement_properties as coverage')->join('owner_agreements as owners', function ($join) use ($branchId) {
                $join->on('owners.id', '=', 'coverage.owner_agreement_id')->where('owners.branch_id', $branchId);
            })->whereColumn('coverage.property_id', 'properties.id')->where('coverage.branch_id', $branchId)->whereNull('owners.deleted_at')
                ->when(! $sourceOwnerAgreementId, fn ($q) => $q->where('owners.start_date', '<=', $startDate->toDateString())->where('owners.end_date', '>=', $endDate->toDateString()))
                ->whereNotIn('owners.status', self::NON_USABLE_OWNER_STATUSES)->when($sourceOwnerAgreementId, fn ($q) => $q->where('coverage.owner_agreement_id', $sourceOwnerAgreementId));
        });
        $query->where(function ($available) use ($branchId, $startDate, $endDate, $excludeTenantAgreementId): void {
            $available->where(function ($wholeUnit) use ($branchId, $startDate, $endDate, $excludeTenantAgreementId): void {
                $wholeUnit->whereNotExists(fn ($rooms) => $rooms->selectRaw('1')->from('property_rooms')->whereColumn('property_rooms.property_id', 'properties.id'))
                    ->whereNotExists(fn ($busy) => $busy->selectRaw('1')->from('tenant_agreement_properties as occupancy')
                ->join('tenant_agreements as tenants', 'tenants.id', '=', 'occupancy.tenant_agreement_id')->whereColumn('occupancy.property_id', 'properties.id')
                ->where('occupancy.branch_id', $branchId)->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)
                ->when($excludeTenantAgreementId, fn ($q) => $q->where('tenants.id', '!=', $excludeTenantAgreementId))
                ->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                ->whereNotExists(fn ($assigned) => $assigned->selectRaw('1')->from('tenant_agreement_property_rooms as rooms')->whereColumn('rooms.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('rooms.property_id', 'occupancy.property_id')));
            })->orWhere(function ($roomsAvailable) use ($branchId, $startDate, $endDate, $excludeTenantAgreementId): void {
                    $roomsAvailable->whereExists(fn ($rooms) => $rooms->selectRaw('1')->from('property_rooms')->whereColumn('property_rooms.property_id', 'properties.id'))
                        ->whereNotExists(fn ($whole) => $whole->selectRaw('1')->from('tenant_agreement_properties as occupancy')->join('tenant_agreements as tenants', 'tenants.id', '=', 'occupancy.tenant_agreement_id')
                            ->whereColumn('occupancy.property_id', 'properties.id')->where('occupancy.branch_id', $branchId)->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')
                            ->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)->when($excludeTenantAgreementId, fn ($q) => $q->where('tenants.id', '!=', $excludeTenantAgreementId))
                            ->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                            ->whereNotExists(fn ($assigned) => $assigned->selectRaw('1')->from('tenant_agreement_property_rooms as any_room')->whereColumn('any_room.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('any_room.property_id', 'occupancy.property_id')))
                        ->whereExists(fn ($rooms) => $rooms->selectRaw('1')->from('property_rooms as free_room')->whereColumn('free_room.property_id', 'properties.id')
                            ->whereNotExists(fn ($busy) => $busy->selectRaw('1')->from('tenant_agreement_property_rooms as assigned')->join('tenant_agreements as tenants', 'tenants.id', '=', 'assigned.tenant_agreement_id')
                                ->whereColumn('assigned.property_room_id', 'free_room.id')->where('assigned.branch_id', $branchId)->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')
                                ->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)->when($excludeTenantAgreementId, fn ($q) => $q->where('tenants.id', '!=', $excludeTenantAgreementId))
                                ->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                                ->whereNotExists(fn ($whole) => $whole->selectRaw('1')->from('tenant_agreement_properties as occupancy')->whereColumn('occupancy.tenant_agreement_id', 'assigned.tenant_agreement_id')->whereColumn('occupancy.property_id', 'assigned.property_id')
                                    ->whereNotExists(fn ($none) => $none->selectRaw('1')->from('tenant_agreement_property_rooms as all_rooms')->whereColumn('all_rooms.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('all_rooms.property_id', 'occupancy.property_id')))));
                });
        });
        return $query;
    }

    public function availableRoomIds(int $branchId, int $propertyId, CarbonImmutable $startDate, CarbonImmutable $endDate, ?int $excludeTenantAgreementId = null): array
    {
        return DB::table('property_rooms as rooms')->where('rooms.branch_id', $branchId)->where('rooms.property_id', $propertyId)
            ->whereNotExists(fn ($whole) => $whole->selectRaw('1')->from('tenant_agreement_properties as occupancy')->join('tenant_agreements as tenants', 'tenants.id', '=', 'occupancy.tenant_agreement_id')
                ->whereColumn('occupancy.property_id', 'rooms.property_id')->where('occupancy.branch_id', $branchId)->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')
                ->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)->when($excludeTenantAgreementId, fn ($q) => $q->where('tenants.id', '!=', $excludeTenantAgreementId))
                ->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                ->whereNotExists(fn ($assigned) => $assigned->selectRaw('1')->from('tenant_agreement_property_rooms as any_room')->whereColumn('any_room.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('any_room.property_id', 'occupancy.property_id')))
            ->whereNotExists(fn ($busy) => $busy->selectRaw('1')->from('tenant_agreement_property_rooms as assigned')->join('tenant_agreements as tenants', 'tenants.id', '=', 'assigned.tenant_agreement_id')
                ->whereColumn('assigned.property_room_id', 'rooms.id')->where('assigned.branch_id', $branchId)->where('tenants.branch_id', $branchId)->whereNull('tenants.deleted_at')->whereIn('tenants.status', self::BLOCKING_TENANT_STATUSES)
                ->when($excludeTenantAgreementId, fn ($q) => $q->where('tenants.id', '!=', $excludeTenantAgreementId))->where('tenants.start_date', '<=', $endDate->toDateString())->where('tenants.end_date', '>=', $startDate->toDateString())
                ->whereNotExists(fn ($whole) => $whole->selectRaw('1')->from('tenant_agreement_properties as occupancy')->whereColumn('occupancy.tenant_agreement_id', 'assigned.tenant_agreement_id')->whereColumn('occupancy.property_id', 'assigned.property_id')
                    ->whereNotExists(fn ($none) => $none->selectRaw('1')->from('tenant_agreement_property_rooms as all_rooms')->whereColumn('all_rooms.tenant_agreement_id', 'occupancy.tenant_agreement_id')->whereColumn('all_rooms.property_id', 'occupancy.property_id'))))
            ->orderBy('rooms.id')->pluck('rooms.id')->map(fn ($id) => (int) $id)->all();
    }
}
