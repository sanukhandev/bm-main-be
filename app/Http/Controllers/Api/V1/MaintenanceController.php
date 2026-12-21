<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CreateWorkOrder;
use App\Actions\PostWorkOrderPayment;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Maintenance\StoreInventoryItemRequest;
use App\Http\Requests\Api\V1\Maintenance\StoreVendorRequest;
use App\Http\Requests\Api\V1\Maintenance\StoreWorkOrderPaymentRequest;
use App\Http\Requests\Api\V1\Maintenance\StoreWorkOrderRequest;
use App\Http\Requests\Api\V1\Maintenance\UpdateMaintenanceStatusRequest;
use App\Http\Requests\Api\V1\Maintenance\UpdateWorkOrderPaymentStatusRequest;
use App\Http\Requests\Api\V1\Maintenance\UpdateWorkOrderRequest;
use App\Http\Resources\Api\V1\InventoryItemResource;
use App\Http\Resources\Api\V1\VendorResource;
use App\Http\Resources\Api\V1\WorkOrderPaymentResource;
use App\Http\Resources\Api\V1\WorkOrderResource;
use App\Models\Customer;
use App\Models\CustomerRoleAssignment;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\WorkOrder;
use App\Models\WorkOrderPayment;
use App\Services\AuditService;
use App\Services\DocumentNumberGenerator;
use App\Services\PaymentModeDetails;
use App\Support\Branch\BranchContext;
use App\Support\SqlLike;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MaintenanceController extends Controller
{
    public function vendors(Request $request, BranchContext $context)
    {
        $request->validate(['search' => 'nullable|string|max:100']);
        $query = Customer::query()->forBranch($context->id())->with('businessRoles')->whereHas('businessRoles', fn ($roles) => $roles->where('role', 'vendor'))
            ->when($request->query('search'), function ($q, $value) {
                $phoneSearch = preg_replace('/\D+/', '', $value) ?? '';
                $q->where(function ($search) use ($value, $phoneSearch) {
                    $search->whereRaw("display_name LIKE ? ESCAPE '!'", [SqlLike::contains($value)])
                        ->orWhereRaw("phone LIKE ? ESCAPE '!'", [SqlLike::contains($value)])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [SqlLike::contains($value)]);
                    if ($phoneSearch !== '') {
                        $search->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone_numbers_json, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') LIKE ?", ["%{$phoneSearch}%"]);
                    }
                });
            })
            ->latest();

        return VendorResource::collection($query->paginate(25));
    }

    public function storeVendor(StoreVendorRequest $request, BranchContext $context, DocumentNumberGenerator $numbers, AuditService $audit)
    {
        $data = $request->validated();
        $vendor = DB::transaction(function () use ($data, $context, $numbers, $audit, $request) {
            $phone = trim((string) ($data['phone'] ?? ''));
            $customer = new Customer(['customer_code' => $numbers->next($context->branch(), 'VENDOR_CUSTOMER', (int) now()->format('Y')), 'customer_type' => $data['customer_type'] ?? 'organization', 'display_name' => $data['name'], 'phone' => $phone !== '' ? $phone : null, 'phone_numbers_json' => $phone !== '' ? [['type' => 'contact', 'number' => $phone]] : null, 'email' => $data['email'] ?? null]);
            $customer->forceFill(['branch_id' => $context->id(), 'status' => $data['status'] ?? 'active'])->save();
            CustomerRoleAssignment::query()->create(['branch_id' => $context->id(), 'customer_id' => $customer->id, 'role' => 'vendor']);
            $audit->record('customer.created', $customer, null, ['customer_code' => $customer->customer_code, 'display_name' => $customer->display_name, 'roles' => ['vendor']], [], $context->id(), $request->user()->getAuthIdentifier());

            return $customer->load('businessRoles');
        });

        return new VendorResource($vendor);
    }

    public function updateVendor(StoreVendorRequest $request, int $vendor, BranchContext $context, AuditService $audit)
    {
        $record = Customer::query()->forBranch($context->id())->whereHas('businessRoles', fn ($roles) => $roles->where('role', 'vendor'))->findOrFail($vendor);
        $data = $request->validated();
        $before = $record->only(['display_name', 'phone', 'email', 'status']);
        $phone = trim((string) ($data['phone'] ?? ''));
        $phoneNumbers = null;
        if ($phone !== '') {
            $phoneNumbers = is_array($record->phone_numbers_json) && is_array($record->phone_numbers_json[0] ?? null)
                ? array_values($record->phone_numbers_json)
                : [['type' => 'contact', 'number' => $phone]];
            $phoneNumbers[0]['number'] = $phone;
        }
        $record->update(['display_name' => $data['name'], 'phone' => $phone !== '' ? $phone : null, 'phone_numbers_json' => $phoneNumbers, 'email' => $data['email'] ?? null, 'status' => $data['status'] ?? $record->status]);
        $audit->record('customer.updated', $record, [...$before, 'role' => 'vendor'], [...$record->only(['display_name', 'phone', 'email', 'status']), 'role' => 'vendor'], [], $context->id(), request()->user()->getAuthIdentifier());

        return new VendorResource($record->refresh());
    }

    public function deleteVendor(int $vendor, BranchContext $context)
    {
        Customer::query()->forBranch($context->id())->whereHas('businessRoles', fn ($roles) => $roles->where('role', 'vendor'))->findOrFail($vendor)->update(['status' => 'inactive']);

        return response()->noContent();
    }

    public function inventory(Request $request, BranchContext $context)
    {
        $request->validate(['search' => 'nullable|string|max:100']);
        $query = InventoryItem::query()->forBranch($context->id())->select('inventory_items.*')->selectSub(DB::table('stock_movements')->selectRaw('COALESCE(SUM(quantity), 0)')->whereColumn('inventory_item_id', 'inventory_items.id')->where('branch_id', $context->id()), 'stock_on_hand')->when($request->query('search'), fn ($q, $v) => $q->where(fn ($x) => $x->whereRaw("name LIKE ? ESCAPE '!'", [SqlLike::contains($v)])->orWhereRaw("sku LIKE ? ESCAPE '!'", [SqlLike::contains($v)])))->latest();

        return InventoryItemResource::collection($query->paginate(25));
    }

    public function storeInventory(StoreInventoryItemRequest $request, BranchContext $context)
    {
        $data = $request->validated();
        $opening = (float) ($data['opening_quantity'] ?? 0);
        unset($data['opening_quantity']);
        $item = DB::transaction(function () use ($context, $data, $opening, $request) {
            $item = InventoryItem::query()->create(['branch_id' => $context->id(), ...$data]);
            if ($opening > 0) {
                StockMovement::query()->create(['branch_id' => $context->id(), 'inventory_item_id' => $item->id, 'movement_type' => 'opening_balance', 'quantity' => $opening, 'unit_cost' => 0, 'occurred_at' => now(), 'created_by' => $request->user()->getAuthIdentifier(), 'notes' => 'Opening inventory']);
            }

            return $item;
        });

        return new InventoryItemResource($item);
    }

    public function updateInventory(StoreInventoryItemRequest $request, int $item, BranchContext $context)
    {
        $record = InventoryItem::query()->forBranch($context->id())->findOrFail($item);
        $record->update($request->validated());

        return new InventoryItemResource($record->refresh());
    }

    public function deleteInventory(int $item, BranchContext $context)
    {
        InventoryItem::query()->forBranch($context->id())->findOrFail($item)->update(['status' => 'inactive']);

        return response()->noContent();
    }

    public function workOrders(Request $request, BranchContext $context)
    {
        $request->validate(['status' => 'nullable|string|max:30', 'search' => 'nullable|string|max:100']);
        $query = WorkOrder::query()->forBranch($context->id())->with(['property', 'vendor'])->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))->when($request->query('search'), fn ($q, $v) => $q->where(fn ($x) => $x->whereRaw("work_order_no LIKE ? ESCAPE '!'", [SqlLike::contains($v)])->orWhereRaw("title LIKE ? ESCAPE '!'", [SqlLike::contains($v)])))->latest();

        return WorkOrderResource::collection($query->paginate(25));
    }

    public function showWorkOrder(int $workOrder, BranchContext $context)
    {
        return new WorkOrderResource(WorkOrder::query()->forBranch($context->id())->with(['property', 'vendor', 'lines.inventoryItem', 'payments.workOrder.vendor', 'payments.accountTransaction'])->findOrFail($workOrder));
    }

    public function storeWorkOrderPayment(StoreWorkOrderPaymentRequest $request, int $workOrder, BranchContext $context)
    {
        WorkOrder::query()->forBranch($context->id())->findOrFail($workOrder);
        $payment = WorkOrderPayment::query()->create(['branch_id' => $context->id(), 'work_order_id' => $workOrder, 'created_by' => $request->user()->getAuthIdentifier(), ...PaymentModeDetails::normalize($request->validated())]);

        return new WorkOrderPaymentResource($payment->load('workOrder.vendor'));
    }

    public function updateWorkOrderPaymentStatus(UpdateWorkOrderPaymentStatusRequest $request, int $workOrder, int $payment, BranchContext $context, PostWorkOrderPayment $action)
    {
        WorkOrder::query()->forBranch($context->id())->findOrFail($workOrder);
        $line = WorkOrderPayment::query()->where('branch_id', $context->id())->where('work_order_id', $workOrder)->findOrFail($payment);
        if ($line->status === 'paid' && $request->validated('status') !== 'paid') {
            throw new ApiException('FINANCIAL_RECORD_IMMUTABLE', 'Posted payment lines must be voided through their financial transaction.', 409);
        }
        if ($request->validated('status') === 'paid') {
            return ['data' => $action->execute($line, $context->branch(), $request->user()->getAuthIdentifier(), $request->header('Idempotency-Key'))];
        }
        $line->update(['status' => $request->validated('status')]);

        return new WorkOrderPaymentResource($line->refresh());
    }

    public function updateWorkOrder(UpdateWorkOrderRequest $request, int $workOrder, BranchContext $context)
    {
        $record = WorkOrder::query()->forBranch($context->id())->findOrFail($workOrder);
        $data = $request->validated();
        $data['completed_at'] = $data['status'] === 'completed' ? ($record->completed_at ?: now()) : null;
        $record->update($data);

        return new WorkOrderResource($record->refresh()->load(['property', 'vendor', 'lines.inventoryItem']));
    }

    public function storeWorkOrder(StoreWorkOrderRequest $request, BranchContext $context, CreateWorkOrder $action)
    {
        return new WorkOrderResource($action->execute($context->branch(), $request->validated(), $request->user()->getAuthIdentifier()));
    }

    public function status(UpdateMaintenanceStatusRequest $request, int $workOrder, BranchContext $context)
    {
        $record = WorkOrder::query()->forBranch($context->id())->findOrFail($workOrder);
        $status = $request->validated('status');
        $allowed = [
            'open' => ['assigned', 'cancelled'],
            'assigned' => ['in_progress', 'cancelled'],
            'in_progress' => ['completed', 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
        if (! in_array($status, $allowed[$record->status] ?? [], true)) {
            throw new \App\Exceptions\ApiException('INVALID_WORK_ORDER_TRANSITION', "Cannot move work order from {$record->status} to {$status}.", 409);
        }
        $before = ['status' => $record->status, 'completed_at' => $record->completed_at?->toIso8601String()];
        $record->update(['status' => $status, 'completed_at' => $status === 'completed' ? now() : null]);
        app(\App\Services\AuditService::class)->record('work_order.status_changed', $record, $before, ['status' => $record->status, 'completed_at' => $record->completed_at?->toIso8601String()], [], $context->id(), $request->user()->getAuthIdentifier());

        return new WorkOrderResource($record->refresh()->load(['property', 'vendor', 'lines.inventoryItem']));
    }
}
