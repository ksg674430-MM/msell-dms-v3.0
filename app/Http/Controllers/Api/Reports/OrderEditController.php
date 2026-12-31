<?php

namespace App\Http\Controllers\Api\Reports;

use App\Services\OrderEditService;
use Illuminate\Http\Request;

class OrderEditController extends VanReportController
{
    public function editData(Request $request, string $orderId, OrderEditService $service)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        return $this->ok($service->editData($orderId, (int) $dealer, (int) $company));
    }

    public function updateVanSale(Request $request, string $orderId, OrderEditService $service)
    {
        $data = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.quantity' => 'required|integer|min:0',
            'lines.*.case_quantity' => 'required|numeric|min:0',
            'lines.*.scheme_qty' => 'required|integer|min:0',
            'retailer_id' => ['nullable', 'regex:/^\d+$/'],
            'order_by' => ['nullable', 'regex:/^\d+$/'],
            'driver_name' => 'nullable|string|max:255',
            'discount' => 'nullable|numeric|min:0',
            'payment' => 'nullable|array',
            'payment.*' => 'numeric|min:0',
        ]);
        $context = $this->context($request) + $data + ['order_id' => $orderId];

        $rateFor = function (int $pid) use ($context) {
            $result = $this->getDealerProductRate($context['dealer_id'], $context['company_id'], $pid);
            abort_if(!$result['found'], 422, "No rate found for product {$pid}.");
            return [$result['rate']->retailer_pcs_rate ?? 0, $result['rate']->retailer_rate ?? 0];
        };

        return response()->json($service->vanSaleUpdate($context, $rateFor));
    }

    public function orderByRetailers(Request $request, OrderEditService $service)
    {
        $data = $request->validate(['user_id' => ['required', 'regex:/^\d+$/']]);
        $context = $this->context($request);

        return $this->ok($service->userRetailers($context['dealer_id'], $context['company_id'], (string) $data['user_id']));
    }

    public function updateVanLoad(Request $request, string $loadId, OrderEditService $service)
    {
$data = $request->validate([
            'lines' => 'nullable|array',
            'lines.*.product_id' => 'required_with:lines|integer',
            'lines.*.expected_remaining' => 'required_with:lines|numeric',
            'lines.*.change' => 'required_with:lines|numeric',
            'driver_name' => 'nullable|string|max:255',
        ]);

        return response()->json($service->vanLoadUpdate($this->context($request) + $data + ['load_id' => $loadId]));
    }

    public function revertEdit(Request $request, string $orderId, OrderEditService $service)
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return response()->json($service->revert($this->context($request) + $data + ['order_id' => $orderId]));
    }

    private function context(Request $request): array
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        return [
            'dealer_id' => (int) $dealer,
            'company_id' => (int) $company,
            'user_id' => (int) ($request->user()->id ?? 0),
            'ip' => (string) $request->ip(),
        ];
    }
}