<?php

namespace App\Services;

use App\Support\Branch\BranchContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PropertyOccupancyService
{
    public function today(BranchContext $branch): string
    {
        return CarbonImmutable::today($branch->branch()->timezone ?: config('app.timezone'))->toDateString();
    }

    public function roomTotals(int $branchId): Builder
    {
        return DB::table('property_rooms')->where('branch_id', $branchId)
            ->select('property_id')->selectRaw('COUNT(*) as total_room_count')->groupBy('property_id');
    }

    public function currentByProperty(int $branchId, string $today): Builder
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

    public function status(int $totalRooms, int $occupiedRooms, int $wholeUnitAgreements): string
    {
        if ($wholeUnitAgreements > 0 || ($totalRooms > 0 && $occupiedRooms >= $totalRooms)) {
            return 'occupied';
        }

        if ($occupiedRooms > 0) {
            return 'partially_occupied';
        }

        return 'vacant';
    }

    public function occupiedRoomCount(int $totalRooms, int $occupiedRooms, int $wholeUnitAgreements): int
    {
        return $wholeUnitAgreements > 0 ? $totalRooms : min($occupiedRooms, $totalRooms);
    }
}
