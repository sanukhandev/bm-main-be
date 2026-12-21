<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Agreements\DeleteAgreementRequest;
use App\Http\Requests\Api\V1\Agreements\IndexAgreementRequest;
use App\Http\Requests\Api\V1\Agreements\StoreTenantAgreementRequest;
use App\Http\Requests\Api\V1\Agreements\UpdateTenantAgreementRequest;
use App\Http\Resources\Api\V1\TenantAgreementResource;
use App\Models\CustomerRoleAssignment;
use App\Models\TenantAgreement;
use App\Services\AgreementLifecycleService;
use App\Services\AgreementScheduleService;
use App\Services\AuditService;
use App\Services\DocumentNumberGenerator;
use App\Services\PropertyAvailabilityService;
use App\Support\Branch\BranchContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class TenantAgreementController extends Controller
{
    public function index(IndexAgreementRequest $request, BranchContext $branchContext)
    {
        Gate::authorize('viewAny', TenantAgreement::class);
        $filters = $request->validated();
        $query = TenantAgreement::query()->forBranch($branchContext->id())->with(['tenant', 'properties.rooms', 'leasedRooms', 'submittedBy']);
        $this->applyFilters($query, $filters);

        return TenantAgreementResource::collection($query->paginate($filters['per_page'] ?? 25));
    }

    public function store(StoreTenantAgreementRequest $request, BranchContext $branchContext, DocumentNumberGenerator $numbers, AgreementScheduleService $schedules, PropertyAvailabilityService $availability): TenantAgreementResource
    {
        Gate::authorize('create', TenantAgreement::class);
        $data = $request->validated();
        $coverageOverride = (bool) ($data['coverage_override'] ?? false);
        $coverageOverrideReason = trim((string) ($data['coverage_override_reason'] ?? ''));
        if ($coverageOverride && ! $request->user()->hasPermission('agreements.override_coverage', $branchContext->id())) {
            abort(403, 'The user is not authorized to override owner agreement coverage.');
        }
        $this->ensureTenantRole($branchContext->id(), $data['tenant_customer_id']);
        $actorId = $request->user()->getAuthIdentifier();
        $ownerCoverages = [];
        $agreement = DB::transaction(function () use ($data, $branchContext, $numbers, $schedules, $availability, $coverageOverride, $coverageOverrideReason, $actorId, &$ownerCoverages) {
            $properties = $data['properties'];
            $installments = $data['installments'];
            $timezone = $branchContext->branch()->timezone ?: config('app.timezone');
            $startDate = CarbonImmutable::parse($data['start_date'], $timezone);
            $endDate = CarbonImmutable::parse($data['end_date'], $timezone);
            $lockedProperties = $availability->lockProperties($branchContext->id(), array_column($properties, 'property_id'));
            if (count($lockedProperties) !== count($properties)) {
                throw new ApiException('PROPERTY_NOT_FOUND', 'One or more selected properties are not available in the active branch.', 404);
            }
            $ownerCoverages = $availability->assertOwnerCoverage($branchContext->id(), $properties, $startDate, $endDate, $coverageOverride);
            $availability->assertAvailable($branchContext->id(), $properties, $startDate, $endDate, null, true);
            unset($data['properties']);
            unset($data['installments']);
            unset($data['coverage_override'], $data['coverage_override_reason']);
            $data['agreement_no'] ??= $numbers->next($branchContext->branch(), 'TENANT_AGREEMENT', (int) date('Y', strtotime($data['start_date'])));
            $agreement = new TenantAgreement($data);
            $agreement->forceFill([
                'branch_id' => $branchContext->id(),
                'status' => 'draft',
                'coverage_override' => $coverageOverride,
                'coverage_override_reason' => $coverageOverride ? $coverageOverrideReason : null,
            ])->save();
            foreach ($properties as $property) {
                $agreement->properties()->attach($property['property_id'], [
                    'branch_id' => $branchContext->id(),
                    'source_owner_agreement_id' => $property['source_owner_agreement_id'],
                ]);
                foreach ($property['room_ids'] ?? [] as $roomId) {
                    DB::table('tenant_agreement_property_rooms')->insert(['branch_id' => $branchContext->id(), 'tenant_agreement_id' => $agreement->id, 'property_id' => $property['property_id'], 'property_room_id' => $roomId, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $schedules->create('tenant', $agreement->id, $branchContext->id(), $agreement->start_date->format('Y-m-d'), $agreement->end_date->format('Y-m-d'), $agreement->payment_count, $agreement->total_amount, $agreement->payment_frequency ?: 'monthly', $agreement->payment_mode, $installments);
            app(AuditService::class)->record('tenant_agreement.created', $agreement, null, [
                'agreement_no' => $agreement->agreement_no,
                'file_no' => $agreement->file_no,
                'tenant_customer_id' => $agreement->tenant_customer_id,
                'start_date' => $agreement->start_date?->toDateString(),
                'end_date' => $agreement->end_date?->toDateString(),
                'status' => $agreement->status,
                'total_amount' => $agreement->total_amount,
                'utilities_paid_by' => $agreement->utilities_paid_by,
                'purpose' => $agreement->purpose,
                'furniture_provided' => $agreement->furniture_provided,
            ], ['installments' => collect($installments)->map(fn (array $line) => collect($line)->only(['installment_no', 'due_date', 'amount', 'category', 'particulars'])->all())->all()]);

            if ($coverageOverride) {
                app(AuditService::class)->record('tenant_agreement.coverage_overridden', $agreement, null, null, [
                    'reason' => $coverageOverrideReason,
                    'source_owner_agreement_ids' => array_values(array_unique(array_column($ownerCoverages, 'owner_agreement_id'))),
                    'tenant_start_date' => $startDate->toDateString(),
                    'tenant_end_date' => $endDate->toDateString(),
                    'owner_coverages' => $ownerCoverages,
                ], $branchContext->id(), $actorId);
            }

            return $agreement;
        });

        $resource = new TenantAgreementResource($agreement->load(['tenant', 'properties.rooms', 'leasedRooms', 'installments.allocations.transaction']));
        if ($coverageOverride) {
            $resource->additional(['warnings' => [[
                'code' => 'OWNER_AGREEMENT_COVERAGE_OVERRIDDEN',
                'message' => 'Tenant dates exceed the source owner agreement coverage by authorization.',
            ]]]);
        }

        return $resource;
    }

    public function show(TenantAgreement $tenantAgreement): TenantAgreementResource
    {
        Gate::authorize('view', $tenantAgreement);

        return new TenantAgreementResource($tenantAgreement->load(['tenant', 'properties.rooms', 'leasedRooms', 'installments.allocations.transaction', 'disputes.comments', 'additionalPayments.accountTransaction']));
    }

    public function update(UpdateTenantAgreementRequest $request, TenantAgreement $tenantAgreement, BranchContext $branchContext, PropertyAvailabilityService $availability, AgreementScheduleService $schedules): TenantAgreementResource
    {
        Gate::authorize('update', $tenantAgreement);
        $data = $request->validated();
        if (isset($data['tenant_customer_id'])) {
            $this->ensureTenantRole($branchContext->id(), $data['tenant_customer_id']);
        }
        $before = $tenantAgreement->only(['agreement_no', 'file_no', 'tenant_customer_id', 'start_date', 'end_date', 'status', 'total_amount', 'utilities_paid_by', 'purpose', 'furniture_provided']);
        $coverageOverride = (bool) ($data['coverage_override'] ?? $tenantAgreement->coverage_override);
        $coverageOverrideReason = trim((string) ($data['coverage_override_reason'] ?? $tenantAgreement->coverage_override_reason ?? ''));
        if ($coverageOverride && ! request()->user()->hasPermission('agreements.override_coverage', $branchContext->id())) {
            abort(403, 'The user is not authorized to override owner agreement coverage.');
        }
        DB::transaction(function () use ($data, $tenantAgreement, $branchContext, $availability, $before, $schedules, $coverageOverride, $coverageOverrideReason) {
            $properties = $data['properties'] ?? null;
            $installments = $data['installments'] ?? null;
            $timezone = $branchContext->branch()->timezone ?: config('app.timezone');
            $startDate = CarbonImmutable::parse($data['start_date'] ?? $tenantAgreement->start_date, $timezone);
            $endDate = CarbonImmutable::parse($data['end_date'] ?? $tenantAgreement->end_date, $timezone);
            if ($properties !== null || isset($data['start_date']) || isset($data['end_date'])) {
                $properties ??= $tenantAgreement->properties->map(fn ($property) => [
                    'property_id' => $property->id,
                    'source_owner_agreement_id' => $property->pivot->source_owner_agreement_id,
                    'room_ids' => DB::table('tenant_agreement_property_rooms')->where('tenant_agreement_id', $tenantAgreement->id)->where('property_id', $property->id)->pluck('property_room_id')->all(),
                ])->all();
                $propertyIds = array_merge(
                    $tenantAgreement->properties()->pluck('properties.id')->all(),
                    array_column($properties, 'property_id'),
                );
                $lockedProperties = $availability->lockProperties($branchContext->id(), $propertyIds);
                if (count($lockedProperties) !== count(array_unique(array_map('intval', $propertyIds)))) {
                    throw new ApiException('PROPERTY_NOT_FOUND', 'One or more selected properties are not available in the active branch.', 404);
                }
                $availability->assertOwnerCoverage($branchContext->id(), $properties, $startDate, $endDate, $coverageOverride);
                $availability->assertAvailable($branchContext->id(), $properties, $startDate, $endDate, $tenantAgreement->id, true);
            }
            unset($data['properties']);
            unset($data['installments']);
            unset($data['coverage_override'], $data['coverage_override_reason']);
            $data['coverage_override'] = $coverageOverride;
            $data['coverage_override_reason'] = $coverageOverride ? $coverageOverrideReason : null;
            if ($installments !== null && DB::table('account_transaction_allocations as a')->whereIn('tenant_agreement_installment_id', $tenantAgreement->installments()->pluck('id'))->exists()) {
                throw new ApiException('FINANCIAL_SCHEDULE_IMMUTABLE', 'Paid installments cannot be replaced.', 409);
            }
            $tenantAgreement->update($data);
            if ($properties !== null) {
                $tenantAgreement->properties()->detach();
                DB::table('tenant_agreement_property_rooms')->where('tenant_agreement_id', $tenantAgreement->id)->delete();
                foreach ($properties as $property) {
                    $tenantAgreement->properties()->attach($property['property_id'], [
                        'branch_id' => $branchContext->id(),
                        'source_owner_agreement_id' => $property['source_owner_agreement_id'],
                    ]);
                    foreach ($property['room_ids'] ?? [] as $roomId) {
                        DB::table('tenant_agreement_property_rooms')->insert(['branch_id' => $branchContext->id(), 'tenant_agreement_id' => $tenantAgreement->id, 'property_id' => $property['property_id'], 'property_room_id' => $roomId, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }
            if ($installments !== null) {
                $tenantAgreement->installments()->delete();
                $schedules->create('tenant', $tenantAgreement->id, $branchContext->id(), $tenantAgreement->start_date->format('Y-m-d'), $tenantAgreement->end_date->format('Y-m-d'), $tenantAgreement->payment_count, $tenantAgreement->total_amount, $tenantAgreement->payment_frequency ?: 'monthly', $tenantAgreement->payment_mode, $installments);
            }
            $tenantAgreement->increment('lock_version');
            app(AuditService::class)->record(
                'tenant_agreement.updated',
                $tenantAgreement,
                $before,
                $tenantAgreement->only(['agreement_no', 'file_no', 'tenant_customer_id', 'start_date', 'end_date', 'status', 'total_amount', 'utilities_paid_by', 'purpose', 'furniture_provided']),
                $installments === null ? [] : ['installments' => collect($installments)->map(fn (array $line) => collect($line)->only(['installment_no', 'due_date', 'amount', 'category', 'particulars', 'payment_mode'])->all())->all()],
            );
        });

        return new TenantAgreementResource($tenantAgreement->refresh()->load(['tenant', 'properties.rooms', 'leasedRooms', 'installments.allocations.transaction']));
    }

    public function destroy(DeleteAgreementRequest $request, TenantAgreement $tenantAgreement, BranchContext $branchContext, AgreementLifecycleService $lifecycle): TenantAgreementResource
    {
        Gate::authorize('delete', $tenantAgreement);
        $action = in_array($tenantAgreement->status, ['draft', 'pending_approval', 'approved'], true) ? 'cancelled' : 'terminated';
        $tenantAgreement = $lifecycle->transition('tenant', $tenantAgreement->id, $branchContext->id(), $action, $request->validated()['reason'] ?? null, $request->user()->getAuthIdentifier());

        return new TenantAgreementResource($tenantAgreement->refresh()->load(['tenant', 'properties.rooms', 'leasedRooms']));
    }

    private function applyFilters($query, array $filters): void
    {
        $query->when($filters['search'] ?? null, fn ($query, $value) => $query->where(fn ($search) => $search->where('agreement_no', 'like', "%{$value}%")->orWhere('file_no', 'like', "%{$value}%")));
        $query->when($filters['status'] ?? null, fn ($query, $value) => $query->where('status', $value));
        $query->when($filters['party_customer_id'] ?? null, fn ($query, $value) => $query->where('tenant_customer_id', $value));
        $sort = $filters['sort'] ?? '-created_at';
        $query->orderBy(ltrim($sort, '-'), Str::startsWith($sort, '-') ? 'desc' : 'asc');
    }

    private function ensureTenantRole(int $branchId, int $customerId): void
    {
        if (! CustomerRoleAssignment::query()->where('branch_id', $branchId)->where('customer_id', $customerId)->where('role', 'tenant')->exists()) {
            throw new ApiException('TENANT_ROLE_REQUIRED', 'The selected customer is not a tenant.', 422);
        }
    }
}
