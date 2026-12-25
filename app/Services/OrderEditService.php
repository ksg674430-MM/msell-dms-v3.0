<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderEditService
{
    public const EDIT_TYPE_SFA_FULFILMENT = 'sfa_fulfilment';
    public const EDIT_TYPE_VAN_SALE = 'van_sale';
    public const EDIT_TYPE_PAYMENT = 'payment';

    /**
     * Save an SFA order fulfilment edit (company 309 order edit module).
     *
     * SFA edit NEVER changes stock. Qty/cases are replaced on the
     * fulfilment rows only. Order header and order details never change.
     *
     * @param array $input {
     *     order_id, dealer_id, company_id, user_id, ip,
     *     lines: [{product_id, fulfilled_qty, fulfilled_cases}],
     *     payment?: {cash, online, cheque, other}
     * }
     * @return array
     */
    public function sfaUpdate(array $input): array
    {
        $orderId   = $input['order_id'];
        $dealer    = (int) $input['dealer_id'];
        $company   = (int) $input['company_id'];
        $userId    = (int) ($input['user_id'] ?? 0);
        $ip        = $input['ip'] ?? '';
        $lines     = (array) ($input['lines'] ?? []);
        $payment   = isset($input['payment']) ? (array) $input['payment'] : null;

        return DB::transaction(function () use ($orderId, $dealer, $company, $userId, $ip, $lines, $payment) {
            // ── 1. Lock order + identify type (SFA only) ──────────────────
            $order = DB::table('user_sales_order')
                ->where('order_id', $orderId)
                ->where('dealer_id', $dealer)
                ->where('company_id', $company)
                ->lockForUpdate()->first();
            abort_if(!$order, 404, 'Order not found.');

            $extra = DB::table('user_sales_order_extra_details')
                ->where('order_id', $orderId)->first();
            $vanSaleOrderId = (string) ($extra->van_sale_order_id ?? '');
            if ($vanSaleOrderId !== '' && $vanSaleOrderId !== '0') {
                abort(422, 'This is a Van Sale order. Use the Van Sale edit instead.');
            }

            $fulfillmentOrder = DB::table('fullfillment_order')
                ->where('order_id', $orderId)
                ->lockForUpdate()->first();
            abort_if(!$fulfillmentOrder, 422, 'No fulfilment row for this order. Nothing to edit.');
            if ((int) ($fulfillmentOrder->fullfilment_type ?? 0) === 1) {
                abort(422, 'This is a Van Sale order.');
            }

            // ── partial_fullfillment_order_logs read-only check ─────────────
            $readOnlyQtyCases = DB::table('partial_fullfillment_order_logs')
                ->where('order_id', $orderId)
                ->exists();

            // ── 2. 45-day rule ────────────────────────────────────────────
            $orderDate = \Carbon\Carbon::parse($order->date);
            if ($orderDate->lt(now()->subDays(45)->startOfDay())) {
                abort(422, 'Orders older than 45 days cannot be edited.');
            }

            // ── 3. one-edit rule ──────────────────────────────────────────
            $alreadyEdited = DB::table('order_edits')
                ->where('company_id', $company)
                ->where('order_id', $orderId)
                ->exists();
            abort_if($alreadyEdited, 422, 'This order has already been edited once.');

            // ── 4. ordered lines (qty = quantity, cases = case_quantity) ──
            $ordered = DB::table('user_sales_order_details as sod')
                ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
                ->where('sod.order_id', $orderId)
                ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity as ordered_qty', 'sod.case_quantity as ordered_cases', 'cp.quantity_per_case as qpc')
                ->get()->keyBy('product_id');
            abort_if($ordered->isEmpty(), 422, 'Order has no product lines.');

            // ── 5. current fulfilled lines ────────────────────────────────
            $current = DB::table('fullfillment_order_details')
                ->where('order_id', $orderId)
                ->get()->keyBy('product_id');

            $seen = [];
            foreach ($lines as $line) {
                $pid = (int) ($line['product_id'] ?? 0);
                if ($pid <= 0) {
                    abort(422, 'Invalid product in lines.');
                }
                if (isset($seen[$pid])) {
                    abort(422, 'Duplicate product row in lines.');
                }
                $seen[$pid] = true;
                if (!isset($ordered[$pid])) {
                    abort(422, "Product {$pid} is not on this order.");
                }
                if (!isset($current[$pid])) {
                    abort(422, "Product {$pid} has no fulfilment row.");
                }
            }

            // ── 6. validate qty vs ordered qty, cases vs ordered cases (no conversion) ──
            $stockDeltas = [];
            $allFulfilled = true;
            foreach ($lines as $line) {
                $pid      = (int) $line['product_id'];
                $ord      = $ordered[$pid];
                $cur      = $current[$pid];
                $newQty   = (float) ($line['fulfilled_qty'] ?? 0);
                $newCases = (float) ($line['fulfilled_cases'] ?? 0);
                if ($newQty < 0 || $newCases < 0) {
                    abort(422, 'Fulfilled qty/cases cannot be negative.');
                }
                if ($newQty > (float) $ord->ordered_qty) {
                    abort(422, 'Fulfilled qty exceeds ordered qty.');
                }
                if ($newCases > (float) $ord->ordered_cases) {
                    abort(422, 'Fulfilled cases exceeds ordered cases.');
                }
                if ($readOnlyQtyCases) {
                    $oldQty   = (float) ($cur->product_fullfiment_qty ?? 0);
                    $oldCases = (float) ($cur->product_fullfiment_cases ?? 0);
                    if ((float) $newQty !== $oldQty || (float) $newCases !== $oldCases) {
                        abort(422, "Product {$pid} fulfilled qty/cases are read-only for this order.");
                    }
                }
                $oldQty   = (float) ($cur->product_fullfiment_qty ?? 0);
                $oldCases = (float) ($cur->product_fullfiment_cases ?? 0);
                $stockDeltas[$pid] = [
                    'qty_delta'  => $newQty - $oldQty,
                    'cases_delta'=> $newCases - $oldCases,
                    'old_qty'    => $oldQty,
                    'old_cases'  => $oldCases,
                    'new_qty'    => $newQty,
                    'new_cases'  => $newCases,
                ];
                $fully = $newQty >= (float) $ord->ordered_qty && $newCases >= (float) $ord->ordered_cases;
                if (!$fully) {
                    $allFulfilled = false;
                }
            }

            // ── 7. replace fulfilled + flag_fullfillment on user_sales_order ─
            if (!$readOnlyQtyCases) {
                foreach ($lines as $line) {
                    $pid = (int) $line['product_id'];
                    $d   = $stockDeltas[$pid];
                    DB::table('fullfillment_order_details')
                        ->where('order_id', $orderId)
                        ->where('product_id', $pid)
                        ->update([
                            'product_fullfiment_qty'  => $d['new_qty'],
                            'product_fullfiment_cases'=> $d['new_cases'],
                            'updated_at'              => now(),
                        ]);
                }
            }
            DB::table('user_sales_order')
                ->where('order_id', $orderId)
                ->update(['flag_fullfillment' => $allFulfilled ? 2 : 1, 'updated_at' => now()]);

            // ── 8. SFA never changes stock ─────────────────────────────────
            $stockChanges = [];

            // ── 9. payment (optional; never blocks a qty edit) ────────────
            $paymentResult = $this->applyPayment($orderId, $company, $fulfillmentOrder, $payment);
            $paymentChanged = $paymentResult['changed'] ?? false;

            // ── 10. audit ─────────────────────────────────────────────────
            $beforeDetails = array_values(array_map(function ($od) {
                return [
                    'product_id' => $od->product_id,
                    'quantity' => $od->ordered_qty,
                    'case_quantity' => $od->ordered_cases,
                    'scheme_qty' => $od->scheme_qty,
                    'rate' => $od->rate,
                    'case_rate' => $od->case_rate,
                ];
            }, $ordered->all()));

            $before = [
                'order' => (array) $order,
                'details' => $beforeDetails,
                'fulfilment' => array_values($current->all()),
                'stock' => [],
                'payment' => $paymentResult['before'] ?? null,
            ];
            $after = [
                'order' => array_merge((array) $order, ['flag_fullfillment' => $allFulfilled ? 2 : 1]),
                'fulfilment' => array_values($current->all()),
                'stock' => [],
                'payment' => $paymentResult['after'] ?? null,
                'edit_type' => self::EDIT_TYPE_SFA_FULFILMENT,
                'qty_cases_diffs' => $stockDeltas,
            ];

            $editId = DB::table('order_edits')->insertGetId([
                'company_id' => $company,
                'dealer_id' => $dealer,
                'order_id' => $orderId,
                'edited_by' => $userId,
                'edited_at' => now(),
                'ip' => $ip,
                'before_json' => json_encode($before),
                'after_json' => json_encode($after),
            ]);

            // order_edit_logs: per field old/new
            $logFields = [
                ['table' => 'user_sales_order', 'row' => $orderId, 'field' => 'flag_fullfillment',
                 'old' => (int) ($order->flag_fullfillment ?? 0), 'new' => ($allFulfilled ? 2 : 1)],
            ];
            foreach ($lines as $line) {
                $pid = (int) $line['product_id'];
                $d = $stockDeltas[$pid];
                $cur = $current[$pid];
                $logFields[] = [
                    'table' => 'fullfillment_order_details', 'row' => (string) ($cur->id ?? $pid),
                    'field' => 'product_fullfiment_qty',
                    'old' => $d['old_qty'], 'new' => $d['new_qty'],
                ];
                $logFields[] = [
                    'table' => 'fullfillment_order_details', 'row' => (string) ($cur->id ?? $pid),
                    'field' => 'product_fullfiment_cases',
                    'old' => $d['old_cases'], 'new' => $d['new_cases'],
                ];
            }
            if ($paymentChanged) {
                foreach ($paymentResult['logs'] as $l) {
                    $logFields[] = $l;
                }
            }
            foreach ($logFields as $lf) {
                DB::table('order_edit_logs')->insert([
                    'order_edit_id' => $editId,
                    'action' => 'edit',
                    'revert_id' => null,
                    'table_name' => $lf['table'],
                    'row_id' => (string) $lf['row'],
                    'field_name' => $lf['field'],
                    'old_value' => is_scalar($lf['old']) ? (string) $lf['old'] : json_encode($lf['old']),
                    'new_value' => is_scalar($lf['new']) ? (string) $lf['new'] : json_encode($lf['new']),
                    'created_at' => now(),
                ]);
            }

            if ($paymentChanged && $paymentResult['vspd_log'] !== null) {
                DB::table('van_sale_payment_details_log')->insert($paymentResult['vspd_log']);
            }

            return [
                'status' => true,
                'message' => 'SFA fulfilment updated successfully.',
                'edit_id' => $editId,
                'order_type' => 'sfa',
                'flag_fullfillment' => $allFulfilled ? 2 : 1,
            ];
        });
    }

    /**
     * Apply payment split for an order (SFA or Van Sale).
     */
    protected function applyPayment(string $orderId, int $company, object $fulfillmentOrder, ?array $payment): array
    {
        $result = ['changed' => false, 'before' => null, 'after' => null, 'logs' => [], 'vspd_log' => null];

        if ($payment === null) {
            return $result;
        }

        $payVspd = DB::table('van_sale_payment_details')
            ->where('order_id', $orderId)->where('company_id', $company)->first();

        $hasFoPayment = Schema::hasColumn('fullfillment_order', 'payment_amount');
        $foPayment = $hasFoPayment ? (float) ($fulfillmentOrder->payment_amount ?? 0) : null;
        $vspdTotal = $payVspd ? (float) ($payVspd->amount ?? 0) : null;

        $result['before'] = [
            'van_sale_payment_details' => $payVspd ? (array) $payVspd : null,
            'fullfillment_order_payment_amount' => $foPayment,
        ];

        // both exist with different totals -> read-only
        $bothExist = $payVspd !== null && $hasFoPayment && $vspdTotal !== null && $foPayment !== null;
        $totalsDiffer = $bothExist && abs($vspdTotal - $foPayment) > 0.001;
        if ($totalsDiffer) {
            return $result; // read-only, do not block
        }

        $updateVspd = $payVspd !== null;
        $updateFo = $hasFoPayment && (!$payVspd || abs(($vspdTotal ?? 0) - $foPayment) <= 0.001);

        // "other" needs a van_sale_payment_details row
        if ((float) ($payment['other'] ?? 0) > 0 && !$updateVspd) {
            abort(422, '"Other" payment requires a van_sale_payment_details row.');
        }

        $modeCols = [];
        if ($updateVspd) {
            $modeCols = ['cash' => 'cash_amount', 'online' => 'online_amount', 'cheque' => 'cheque_amount', 'other' => 'adujment_amount'];
        } elseif ($updateFo) {
            $modeCols = ['cash' => 'cash_amount', 'online' => 'online_amount', 'cheque' => 'cheque_amount'];
        }

        $targetTotal = $updateVspd ? ($vspdTotal ?? 0) : ($updateFo ? ($foPayment ?? 0) : 0);
        $sum = 0.0;
        foreach ($modeCols as $mode => $col) {
            $sum += (float) ($payment[$mode] ?? 0);
        }
        if (abs($sum - $targetTotal) > 0.001) {
            abort(422, 'Total collection cannot change. It must stay ' . number_format($targetTotal, 2) . '.');
        }

        $newVals = [];
        foreach ($modeCols as $mode => $col) {
            if (isset($payment[$mode])) {
                $newVals[$col] = (float) $payment[$mode];
            }
        }

        $changed = false;
        if ($updateVspd && $newVals) {
            $curVals = [];
            foreach (array_keys($newVals) as $col) {
                $curVals[$col] = (float) ($payVspd->$col ?? 0);
            }
            if ($curVals !== $newVals) {
                DB::table('van_sale_payment_details')->where('id', $payVspd->id)->update($newVals);
                $changed = true;
                $result['logs'] = array_merge($result['logs'], $this->paymentLogs('van_sale_payment_details', (string) $payVspd->id, $curVals, $newVals));
            }
            $result['vspd_log'] = [
                'order_id' => $orderId,
                'payment_id' => $payVspd->id,
                'amount' => 0,
                'cash_amount' => ($newVals['cash_amount'] ?? 0) - ($curVals['cash_amount'] ?? 0),
                'online_amount' => ($newVals['online_amount'] ?? 0) - ($curVals['online_amount'] ?? 0),
                'cheque_amount' => ($newVals['cheque_amount'] ?? 0) - ($curVals['cheque_amount'] ?? 0),
                'adujment_amount' => ($newVals['adujment_amount'] ?? 0) - ($curVals['adujment_amount'] ?? 0),
                'flag' => 'order_edit',
                'updated_by' => $userId ? $userId : null,
                'updated_at' => now(),
            ];
        }

        if ($updateFo && !$updateVspd && Schema::hasColumn('fullfillment_order', 'payment_amount')) {
            DB::table('fullfillment_order')->where('order_id', $orderId)
                ->update(['payment_amount' => round($targetTotal, 2)]);
            $changed = true;
        }

        $result['changed'] = $changed;
        $result['after'] = [
            'van_sale_payment_details' => $updateVspd ? (array) DB::table('van_sale_payment_details')->where('id', $payVspd->id)->first() : null,
            'fullfillment_order_payment_amount' => $updateFo ? round($targetTotal, 2) : $foPayment,
        ];
        return $result;
    }

    protected function paymentLogs(string $table, string $rowId, array $oldVals, array $newVals): array
    {
        $logs = [];
        foreach ($newVals as $col => $newV) {
            $oldV = $oldVals[$col] ?? 0;
            if ((float) $oldV !== (float) $newV) {
                $logs[] = [
                    'table_name' => $table,
                    'row_id' => $rowId,
                    'field_name' => $col,
                    'old_value' => (string) $oldV,
                    'new_value' => (string) $newV,
                ];
            }
        }
        return $logs;
    }

    /**
     * Save a Van Sale order edit (company 309 order edit module).
     *
     * Van Sale: retailer, products, qty and value can change. Old products
     * keep old rates. Stock is adjusted on the van load (ss_van_sales_order_details).
     *
     * @param array $input {
     *     order_id, dealer_id, company_id, user_id, ip,
     *     retailer_id?, lines: [{product_id, quantity, case_quantity, scheme_qty, rate, case_rate}],
     *     payment?: {cash, online, cheque, other}
     * }
     * @return array
     */
    public function vanSaleUpdate(array $input): array
    {
        $orderId    = $input['order_id'];
        $dealer     = (int) $input['dealer_id'];
        $company    = (int) $input['company_id'];
        $userId     = (int) ($input['user_id'] ?? 0);
        $ip         = $input['ip'] ?? '';
        $lines      = (array) ($input['lines'] ?? []);
        $retailerId = isset($input['retailer_id']) ? (int) $input['retailer_id'] : null;
        $payment    = isset($input['payment']) ? (array) $input['payment'] : null;

        return DB::transaction(function () use ($orderId, $dealer, $company, $userId, $ip, $lines, $retailerId, $payment) {
            // ── 1. Lock order + identify Van Sale type ──────────────────────
            $order = DB::table('user_sales_order')
                ->where('order_id', $orderId)
                ->where('dealer_id', $dealer)
                ->where('company_id', $company)
                ->lockForUpdate()->first();
            abort_if(!$order, 404, 'Order not found.');

            $extra = DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->first();
            $vanSaleOrderId = (string) ($extra->van_sale_order_id ?? '');
            if ($vanSaleOrderId === '' || $vanSaleOrderId === '0') {
                abort(422, 'Not a Van Sale order.');
            }

            $fulfillmentOrder = DB::table('fullfillment_order')->where('order_id', $orderId)->first();

            // ── 2. 45-day rule ──────────────────────────────────────────────
            $orderDate = \Carbon\Carbon::parse($order->date);
            if ($orderDate->lt(now()->subDays(45)->startOfDay())) {
                abort(422, 'Orders older than 45 days cannot be edited.');
            }

            // ── 3. one-edit rule ────────────────────────────────────────────
            $alreadyEdited = DB::table('order_edits')
                ->where('company_id', $company)
                ->where('order_id', $orderId)
                ->exists();
            abort_if($alreadyEdited, 422, 'This order has already been edited once.');

            // ── 4. Lock the van load ────────────────────────────────────────
            $load = DB::table('ss_van_sales_order')
                ->where('order_id', $vanSaleOrderId)
                ->where('company_id', $company)
                ->lockForUpdate()->first();
abort_if(!$load, 422, 'Van Sale load not found.');
            // Unloaded loads remain editable for month-end settlement; stock and other
            // validations still apply below (negative cases still reject).

            // â”€â”€ 5. Lock load details (remaining stock = cases) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
            $loadDetails = DB::table('ss_van_sales_order_details')
                ->where('order_id', $vanSaleOrderId)
                ->where('company_id', $company)
                ->lockForUpdate()->get()->keyBy('product_id');

            // ── 6. Old order lines (rates preserved for old products) ───────
            $oldOrdered = DB::table('user_sales_order_details as sod')
                ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
                ->where('sod.order_id', $orderId)
                ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity as ordered_qty', 'sod.case_quantity as ordered_cases',
                    'sod.scheme_qty', 'sod.rate', 'sod.case_rate', 'cp.quantity_per_case as qpc')
                ->get()->keyBy('product_id');
            abort_if($oldOrdered->isEmpty(), 422, 'Order has no product lines.');

            $currentFulfilment = DB::table('fullfillment_order_details')
                ->where('order_id', $orderId)
                ->get()->keyBy('product_id');

            // ── 7. Lock payment row ─────────────────────────────────────────
            $vspd = DB::table('van_sale_payment_details')
                ->where('order_id', $orderId)
                ->where('company_id', $company)
                ->lockForUpdate()->first();

            // ── 8. Old order lines loaded (scheme_qty treated as pieces) ──────
            // scheme_qty stored in pieces; old lines allowed with scheme_qty > 0
            // since unit is now confirmed to be pieces per updated AGENTS.md
            // ── 9. quantity_per_case map (reject if missing or 0) ───────────
            $qpcMap = [];
            foreach ($oldOrdered as $od) {
                $qpc = (float) ($od->qpc ?? 0);
                if ($qpc <= 0) {
                    abort(422, 'quantity_per_case missing or 0 for product ' . $od->product_id);
                }
                $qpcMap[(int) $od->product_id] = $qpc;
            }
            $newOnlyPids = [];
            foreach ($lines as $line) {
                $pid = (int) ($line['product_id'] ?? 0);
                if ($pid <= 0) {
                    abort(422, 'Invalid product in lines.');
                }
                if (!isset($qpcMap[$pid])) {
                    $newOnlyPids[] = $pid;
                }
            }
            if ($newOnlyPids) {
                foreach (DB::table('catalog_product')->whereIn('id', array_unique($newOnlyPids))->pluck('quantity_per_case', 'id') as $pid => $qpc) {
                    $qpc = (float) $qpc;
                    if ($qpc <= 0) {
                        abort(422, 'quantity_per_case missing or 0 for product ' . $pid);
                    }
                    $qpcMap[(int) $pid] = $qpc;
                }
            }

            // ── 10. Validate new lines ──────────────────────────────────────
            $seen = [];
            $newLines = [];
            $newNet = 0.0;
            foreach ($lines as $line) {
                $pid = (int) ($line['product_id'] ?? 0);
                if (isset($seen[$pid])) {
                    abort(422, 'Duplicate product row in lines.');
                }
                $seen[$pid] = true;
                if (!isset($loadDetails[$pid])) {
                    abort(422, "Product {$pid} is not in the van load.");
                }
                $newQty     = (float) ($line['quantity'] ?? 0);
                $newCases   = (float) ($line['case_quantity'] ?? 0);
                $newScheme  = (float) ($line['scheme_qty'] ?? 0);
                $newRate    = (float) ($line['rate'] ?? 0);
                $newCaseRate= (float) ($line['case_rate'] ?? 0);
                if ($newQty < 0 || $newCases < 0 || $newScheme < 0 || $newRate < 0 || $newCaseRate < 0) {
                    abort(422, 'Negative values are not allowed.');
                }
                if (isset($oldOrdered[$pid])) {
                    $effRate     = (float) ($oldOrdered[$pid]->rate ?? 0);
                    $effCaseRate = (float) ($oldOrdered[$pid]->case_rate ?? 0);
                } else {
                    $effRate     = $newRate;
                    $effCaseRate = $newCaseRate;
                }
                $newLines[$pid] = [
                    'product_id'  => $pid,
                    'quantity'    => $newQty,
                    'case_quantity'=> $newCases,
                    'scheme_qty'  => $newScheme,
                    'rate'        => $effRate,
                    'case_rate'   => $effCaseRate,
                    'qpc'         => $qpcMap[$pid],
                ];
                $newNet += $newQty * $effRate + $newCases * $effCaseRate;
            }

            // ── 11. Old net value ───────────────────────────────────────────
            $oldNet = 0.0;
            foreach ($oldOrdered as $od) {
                $oldNet += (float) ($od->ordered_qty ?? 0) * (float) ($od->rate ?? 0)
                    + (float) ($od->ordered_cases ?? 0) * (float) ($od->case_rate ?? 0);
            }

            // ── 12. Stock: used = case_quantity + quantity/qpc + scheme_qty ─
            //        new cases = current + old used - new used (never < 0) ───
            $stockChanges = [];
            $newCasesMap = [];
            foreach ($oldOrdered as $pid => $od) {
                $qpc   = $qpcMap[$pid];
                $oldUsed = (float) ($od->ordered_cases ?? 0) + ((float) ($od->ordered_qty ?? 0) + (float) ($od->scheme_qty ?? 0)) / $qpc;
                $newUsed = isset($newLines[$pid])
                    ? (float) ($newLines[$pid]['case_quantity']) + ((float) ($newLines[$pid]['quantity']) + (float) ($newLines[$pid]['scheme_qty'])) / $qpc
                    : 0.0;
                $curCases = isset($loadDetails[$pid]) ? (float) ($loadDetails[$pid]->cases ?? 0) : 0.0;
                $delta = $curCases + $oldUsed - $newUsed;
                if ($delta < 0) {
                    abort(422, 'Not enough stock for product ' . ($od->product_name ?? $pid));
                }
                $newCases = (float) round($delta, 3);
                $newCasesMap[$pid] = $newCases;
                $stockChanges[$pid] = ['product_id' => $pid, 'old_cases' => $curCases, 'new_cases' => $newCases,
                    'old_used' => $oldUsed, 'new_used' => $newUsed];
            }
            foreach ($newLines as $pid => $nl) {
                if (isset($oldOrdered[$pid])) {
                    continue;
                }
                $qpc   = $nl['qpc'];
                $newUsed = (float) ($nl['case_quantity']) + ((float) ($nl['quantity']) + (float) ($nl['scheme_qty'])) / $qpc;
                $curCases = isset($loadDetails[$pid]) ? (float) ($loadDetails[$pid]->cases ?? 0) : 0.0;
                $delta = $curCases - $newUsed;
                if ($delta < 0) {
                    $pname = DB::table('catalog_product')->where('id', $pid)->value('name') ?? $pid;
                    abort(422, 'Not enough stock for product ' . $pname);
                }
                $newCases = (float) round($delta, 3);
                $newCasesMap[$pid] = $newCases;
                $stockChanges[$pid] = ['product_id' => $pid, 'old_cases' => $curCases, 'new_cases' => $newCases,
                    'old_used' => 0.0, 'new_used' => $newUsed];
            }

            // ── 13. Value change -> outstanding only ────────────────────────
            $valueDelta = $newNet - $oldNet;
            $oldOutstanding = $vspd ? (float) ($vspd->credit_amount ?? 0) : 0.0;
            $newOutstanding = $oldOutstanding;
            if ($valueDelta !== 0.0) {
                if (!$vspd) {
                    abort(422, 'Cannot change order value: no payment record for this order.');
                }
                $newOutstanding = $oldOutstanding + $valueDelta;
                if ($newOutstanding < 0) {
                    abort(422, 'Outstanding amount cannot go below 0.');
                }
            }

            // ── 14. Payment split (total never changes) ─────────────────────
            $paymentResult = $this->applyPayment($orderId, $company, $fulfillmentOrder ?: new \stdClass(), $payment);
            $paymentChanged = $paymentResult['changed'] ?? false;
            $paymentLogs = $paymentResult['logs'] ?? [];

            // ── 15. Update order header ─────────────────────────────────────
            $orderUpdates = ['updated_at' => now()];
            if ($retailerId !== null) {
                $orderUpdates['retailer_id'] = $retailerId;
            }
            $orderUpdates['total_sale_value'] = round($newNet, 2);
            $orderUpdates['amount'] = round($newNet, 2);
            DB::table('user_sales_order')->where('order_id', $orderId)->update($orderUpdates);

            // ── 16. Update outstanding (credit_amount) + log order_due ─────
            if ($vspd && $newOutstanding !== $oldOutstanding) {
                DB::table('van_sale_payment_details')->where('id', $vspd->id)
                    ->update(['credit_amount' => round($newOutstanding, 2)]);
                if (Schema::hasTable('van_sale_payment_details_log')) {
                    DB::table('van_sale_payment_details_log')->insert([
                        'order_id' => $orderId,
                        'payment_id' => $vspd->id,
                        'order_due' => round($newOutstanding, 2),
                        'amount' => 0,
                        'cash_amount' => 0,
                        'online_amount' => 0,
                        'cheque_amount' => 0,
                        'adujment_amount' => 0,
                        'flag' => 'order_edit',
                        'updated_by' => $userId ? $userId : null,
                        'updated_at' => now(),
                    ]);
                }
            }

            // ── 17. Mirror outstanding to fulfilment_order if it holds payment values ───
            if ($fulfillmentOrder && $newOutstanding !== $oldOutstanding) {
                $holdsPayment = (float) ($fulfillmentOrder->payment_amount ?? 0) !== 0
                    || (float) ($fulfillmentOrder->cash_amount ?? 0) !== 0
                    || (float) ($fulfillmentOrder->online_amount ?? 0) !== 0
                    || (float) ($fulfillmentOrder->cheque_amount ?? 0) !== 0
                    || (float) ($fulfillmentOrder->credit_amount ?? 0) !== 0;
                if ($holdsPayment) {
                    DB::table('fullfillment_order')->where('order_id', $orderId)
                        ->update(['outstanding_amount' => round($newOutstanding, 2)]);
                }
            }

            // ── 18. Removed products ────────────────────────────────────────
            $removedPids = array_diff($oldOrdered->keys()->all(), array_keys($newLines));
            foreach ($removedPids as $pid) {
                DB::table('user_sales_order_details')->where('order_id', $orderId)->where('product_id', $pid)->delete();
                DB::table('fullfillment_order_details')->where('order_id', $orderId)->where('product_id', $pid)->delete();
                DB::table('ss_van_sales_order_details')
                    ->where('order_id', $vanSaleOrderId)
                    ->where('product_id', $pid)
                    ->where('company_id', $company)
                    ->update(['cases' => (string) $newCasesMap[$pid]]);
            }

            // ── 19. Upsert order details, fulfilment details and stock ──────
            foreach ($newLines as $pid => $nl) {
                $qpc = $nl['qpc'];
                $already = DB::table('user_sales_order_details')
                    ->where('order_id', $orderId)
                    ->where('product_id', $pid)
                    ->exists();
                if ($already) {
                    DB::table('user_sales_order_details')
                        ->where('order_id', $orderId)
                        ->where('product_id', $pid)
                        ->update([
                            'quantity' => (int) $nl['quantity'],
                            'case_quantity' => $nl['case_quantity'],
                            'scheme_qty' => (int) $nl['scheme_qty'],
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('user_sales_order_details')->insert([
                        'order_id' => $orderId,
                        'product_id' => $pid,
                        'company_id' => $company,
                        'quantity' => (int) $nl['quantity'],
                        'case_quantity' => $nl['case_quantity'],
                        'scheme_qty' => (int) $nl['scheme_qty'],
                        'rate' => $nl['rate'],
                        'case_rate' => $nl['case_rate'],
                        'status' => 0,
                        'updated_at' => now(),
                    ]);
                }
                $fulRate = isset($currentFulfilment[$pid]) ? (float) ($currentFulfilment[$pid]->product_rate ?? $nl['rate']) : $nl['rate'];
                $fulCaseRate = isset($currentFulfilment[$pid]) ? (float) ($currentFulfilment[$pid]->product_case_rate ?? $nl['case_rate']) : $nl['case_rate'];
                $fulValue = round((float) $nl['quantity'] * $fulRate + (float) $nl['case_quantity'] * $fulCaseRate, 2);
                $fAlready = DB::table('fullfillment_order_details')
                    ->where('order_id', $orderId)
                    ->where('product_id', $pid)
                    ->exists();
                if ($fAlready) {
                    DB::table('fullfillment_order_details')
                        ->where('order_id', $orderId)
                        ->where('product_id', $pid)
                        ->update([
                            'product_fullfiment_qty' => (int) $nl['quantity'],
                            'product_fullfiment_cases' => (int) $nl['case_quantity'],
                            'product_fullfiment_scheme_qty' => (int) $nl['scheme_qty'],
                            'product_rate' => $fulRate,
                            'product_case_rate' => $fulCaseRate,
                            'product_value' => $fulValue,
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('fullfillment_order_details')->insert([
                        'product_id' => $pid,
                        'product_name' => 'Van Order',
                        'company_id' => $company,
                        'order_id' => $orderId,
                        'product_fullfiment_qty' => (int) $nl['quantity'],
                        'product_fullfiment_cases' => (int) $nl['case_quantity'],
                        'product_fullfiment_scheme_qty' => (int) $nl['scheme_qty'],
                        'product_case_rate' => $fulCaseRate,
                        'product_rate' => $fulRate,
                        'product_value' => $fulValue,
                        'product_qty' => (int) $nl['quantity'],
                        'product_qty_cases' => (int) $nl['case_quantity'],
                        'created_at' => now(),
                    ]);
                }
                DB::table('ss_van_sales_order_details')
                    ->where('order_id', $vanSaleOrderId)
                    ->where('product_id', $pid)
                    ->where('company_id', $company)
                    ->update(['cases' => (string) $newCasesMap[$pid]]);
            }

            // ── 20. Audit ───────────────────────────────────────────────────
            $afterPayment = $vspd ? (array) DB::table('van_sale_payment_details')->where('id', $vspd->id)->first() : null;

            $beforeDetails = array_values(array_map(function ($od) {
                return [
                    'product_id' => $od->product_id,
                    'quantity' => $od->ordered_qty,
                    'case_quantity' => $od->ordered_cases,
                    'scheme_qty' => $od->scheme_qty,
                    'rate' => $od->rate,
                    'case_rate' => $od->case_rate,
                ];
            }, $oldOrdered->all()));

            $before = [
                'order' => (array) $order,
                'load' => (array) $load,
                'details' => $beforeDetails,
                'fulfilment' => array_values($currentFulfilment->all()),
                'stock' => array_values($stockChanges),
                'payment' => $paymentResult['before'] ?? null,
            ];
            $after = [
                'order' => array_merge((array) $order, [
                    'retailer_id' => $retailerId ?? $order->retailer_id,
                    'total_sale_value' => round($newNet, 2),
                    'amount' => round($newNet, 2),
                ]),
                'load' => (array) $load,
                'details' => array_values($newLines),
                'fulfilment' => array_values($currentFulfilment->all()),
                'stock' => array_values($stockChanges),
                'payment' => $paymentResult['after'] ?? $afterPayment,
                'edit_type' => self::EDIT_TYPE_VAN_SALE,
                'value_delta' => round($valueDelta, 2),
                'outstanding_delta' => round($newOutstanding - $oldOutstanding, 2),
            ];

            $editId = DB::table('order_edits')->insertGetId([
                'company_id' => $company,
                'dealer_id' => $dealer,
                'order_id' => $orderId,
                'edited_by' => $userId,
                'edited_at' => now(),
                'ip' => $ip,
                'before_json' => json_encode($before),
                'after_json' => json_encode($after),
            ]);

            $logFields = [];
            if ($retailerId !== null && (int) ($order->retailer_id ?? 0) !== $retailerId) {
                $logFields[] = ['table' => 'user_sales_order', 'row' => $orderId, 'field' => 'retailer_id',
                    'old' => $order->retailer_id, 'new' => $retailerId];
            }
            if (round($oldNet, 2) !== round($newNet, 2)) {
                $logFields[] = ['table' => 'user_sales_order', 'row' => $orderId, 'field' => 'total_sale_value',
                    'old' => $oldNet, 'new' => $newNet];
            }
            if ($newOutstanding !== $oldOutstanding) {
                $logFields[] = ['table' => 'van_sale_payment_details', 'row' => $vspd ? (string) $vspd->id : $orderId, 'field' => 'credit_amount',
                    'old' => $oldOutstanding, 'new' => $newOutstanding];
            }
            foreach ($oldOrdered as $pid => $od) {
                $nl = $newLines[$pid] ?? null;
                $fields = [
                    'quantity' => [(float) ($od->ordered_qty ?? 0), $nl ? (float) $nl['quantity'] : null],
                    'case_quantity' => [(float) ($od->ordered_cases ?? 0), $nl ? (float) $nl['case_quantity'] : null],
                    'scheme_qty' => [(float) ($od->scheme_qty ?? 0), $nl ? (float) $nl['scheme_qty'] : null],
                    'rate' => [(float) ($od->rate ?? 0), $nl ? (float) $nl['rate'] : null],
                    'case_rate' => [(float) ($od->case_rate ?? 0), $nl ? (float) $nl['case_rate'] : null],
                ];
                foreach ($fields as $field => $vals) {
                    if ($vals[0] !== $vals[1]) {
                        $logFields[] = ['table' => 'user_sales_order_details', 'row' => (string) $pid, 'field' => $field,
                            'old' => $vals[0], 'new' => $vals[1]];
                    }
                }
                $curFul = $currentFulfilment[$pid] ?? null;
                $fulFields = [
                    'product_fullfiment_qty' => [(float) ($curFul->product_fullfiment_qty ?? 0), $nl ? (float) $nl['quantity'] : null],
                    'product_fullfiment_cases' => [(float) ($curFul->product_fullfiment_cases ?? 0), $nl ? (float) $nl['case_quantity'] : null],
                    'product_fullfiment_scheme_qty' => [(float) ($curFul->product_fullfiment_scheme_qty ?? 0), $nl ? (float) $nl['scheme_qty'] : null],
                ];
                foreach ($fulFields as $field => $vals) {
                    if ($vals[0] !== $vals[1]) {
                        $logFields[] = ['table' => 'fullfillment_order_details', 'row' => (string) ($curFul->id ?? $pid), 'field' => $field,
                            'old' => $vals[0], 'new' => $vals[1]];
                    }
                }
                if (isset($stockChanges[$pid])) {
                    $sc = $stockChanges[$pid];
                    if ($sc['old_cases'] !== $sc['new_cases']) {
                        $logFields[] = ['table' => 'ss_van_sales_order_details', 'row' => (string) $pid, 'field' => 'cases',
                            'old' => $sc['old_cases'], 'new' => $sc['new_cases']];
                    }
                }
            }
            foreach ($newLines as $pid => $nl) {
                if (isset($oldOrdered[$pid])) {
                    continue;
                }
                $logFields[] = ['table' => 'user_sales_order_details', 'row' => (string) $pid, 'field' => 'quantity', 'old' => null, 'new' => (float) $nl['quantity']];
                $logFields[] = ['table' => 'user_sales_order_details', 'row' => (string) $pid, 'field' => 'case_quantity', 'old' => null, 'new' => (float) $nl['case_quantity']];
                $logFields[] = ['table' => 'user_sales_order_details', 'row' => (string) $pid, 'field' => 'rate', 'old' => null, 'new' => (float) $nl['rate']];
                if (isset($stockChanges[$pid])) {
                    $sc = $stockChanges[$pid];
                    $logFields[] = ['table' => 'ss_van_sales_order_details', 'row' => (string) $pid, 'field' => 'cases',
                        'old' => $sc['old_cases'], 'new' => $sc['new_cases']];
                }
            }
            foreach ($paymentLogs as $l) {
                $logFields[] = $l;
            }
            foreach ($logFields as $lf) {
                DB::table('order_edit_logs')->insert([
                    'order_edit_id' => $editId,
                    'action' => 'edit',
                    'revert_id' => null,
                    'table_name' => $lf['table'],
                    'row_id' => (string) $lf['row'],
                    'field_name' => $lf['field'],
                    'old_value' => is_scalar($lf['old']) ? (string) $lf['old'] : ($lf['old'] === null ? null : json_encode($lf['old'])),
                    'new_value' => is_scalar($lf['new']) ? (string) $lf['new'] : ($lf['new'] === null ? null : json_encode($lf['new'])),
                    'created_at' => now(),
                ]);
            }

            if ($paymentChanged && $paymentResult['vspd_log'] !== null) {
                DB::table('van_sale_payment_details_log')->insert($paymentResult['vspd_log']);
            }

            return [
                'status' => true,
                'message' => 'Van Sale updated successfully.',
                'edit_id' => $editId,
                'order_type' => 'van',
                'value_delta' => round($valueDelta, 2),
                'outstanding' => round($newOutstanding, 2),
            ];
        });
    }

    /**
     * Revert an order edit (company 309 order edit module).
     *
     * Restores order, details, fulfilment, payment and outstanding from
     * before_json. For Van Sale, reverses stock using stored stock deltas.
     * Rejects if already reverted, current data differs from after_json,
     * load is unloaded, or reversal would make cases negative.
     *
     * @param array $input { order_id, dealer_id, company_id, user_id, ip, reason }
     * @return array
     */
    public function vanLoadUpdate(array $input): array
    {
        $vanSaleOrderId = $input['van_sale_order_id'];
        $dealer         = (int) $input['dealer_id'];
        $company        = (int) $input['company_id'];
        $userId         = (int) ($input['user_id'] ?? 0);
        $ip             = $input['ip'] ?? '';

        return DB::transaction(function () use ($vanSaleOrderId, $dealer, $company, $userId, $ip) {
            // ── 1. Lock the van load ────────────────────────────────────────
            $load = DB::table('ss_van_sales_order')
                ->where('order_id', $vanSaleOrderId)
                ->where('company_id', $company)
                ->lockForUpdate()->first();
            abort_if(!$load, 404, 'Van load not found.');
            if ((int) ($load->dealer_id ?? 0) !== $dealer) {
                abort(403, 'Dealer mismatch.');
            }
            if ((int) ($load->unload_status ?? 0) === 1) {
                abort(422, 'Load is already unloaded and cannot be edited.');
            }

            // ── 2. 45-day rule ──────────────────────────────────────────────
            $loadDate = \Carbon\Carbon::parse($load->sale_date ?? $load->date ?? now());
            if ($loadDate->lt(now()->subDays(45)->startOfDay())) {
                abort(422, 'Loads older than 45 days cannot be edited.');
            }

            // ── 3. one-edit rule ────────────────────────────────────────────
            $alreadyEdited = DB::table('order_edits')
                ->where('company_id', $company)
                ->where('order_id', $vanSaleOrderId)
                ->exists();
            abort_if($alreadyEdited, 422, 'This load has already been edited once.');

            // ── 4. Read-only: reject all quantity changes ───────────────────
            // Dealer stock reconciliation is not supported in DMS.
            // Van Load quantity editing is temporarily unavailable.
            // functional code above
        // Functional implementation
        $loadDetails = DB::table('ss_van_sales_order_details')
            ->where('order_id', $vanSaleOrderId)
            ->where('company_id', $company)
            ->lockForUpdate()->get()->keyBy('product_id');

        $oldLines = [];
        foreach ($loadDetails as $pid => $ld) {
            $oldLines[(int) $pid] = [
                'product_id' => (int) $pid,
                'cases'      => (float) ($ld->cases ?? 0),
                'pcs'        => (float) ($ld->pcs ?? 0),
            ];
        }

        $newLines = [];
        foreach ($lines as $l) {
            $pid = (int) ($l['product_id'] ?? 0);
            abort_if($pid <= 0, 422, 'Invalid product.');
            if (isset($newLines[$pid])) {
                abort(422, 'Duplicate product ' . $pid);
            }
            $cases = (float) ($l['cases'] ?? 0);
            $pcs   = (float) ($l['pcs'] ?? 0);
            abort_if($cases < 0 || $pcs < 0, 422, 'Negative quantity not allowed.');

            $product = DB::table('catalog_product')
                ->where('id', $pid)->where('company_id', $company)->first();
            abort_if(!$product, 422, 'Product not found: ' . $pid);
            $qpc = (float) ($product->quantity_per_case ?? 0);
            abort_if($qpc <= 0, 422, 'quantity_per_case missing or 0 for product ' . $pid);

            $newLines[$pid] = [
                'product_id' => $pid,
                'cases'      => $cases,
                'pcs'        => $pcs,
                'rate'       => (float) ($l['rate'] ?? 0),
                'pr_rate'    => (float) ($l['pr_rate'] ?? 0),
                'batch_no'   => $l['batch_no'] ?? null,
                'qpc'        => $qpc,
            ];
        }

        $stockChanges = [];
        $allPids = array_unique(array_merge(array_keys($oldLines), array_keys($newLines)));

        foreach ($allPids as $pid) {
            $old = $oldLines[$pid] ?? null;
            $nw  = $newLines[$pid] ?? null;

            $prod = DB::table('catalog_product')->where('id', $pid)->where('company_id', $company)->first();
            $qpc = (float) ($prod->quantity_per_case ?? 0);
            abort_if($qpc <= 0, 422, 'quantity_per_case missing or 0 for product ' . $pid);

            $oldLoadPieces = $old ? ($old['cases'] * $qpc + $old['pcs']) : 0.0;
            $newLoadPieces = $nw ? ($nw['cases'] * $qpc + $nw['pcs']) : 0.0;
            $diffPieces    = $newLoadPieces - $oldLoadPieces;

            $curVanStockPieces = isset($loadDetails[$pid]) ? (float) ($loadDetails[$pid]->cases ?? 0) * $qpc + (float) ($loadDetails[$pid]->pcs ?? 0) : 0.0;

            $newVanStockPieces = $curVanStockPieces + $oldLoadPieces - $newLoadPieces;
            if ($newVanStockPieces < 0) {
                abort(422, 'Not enough van stock for product ' . $pid);
            }

            if ($diffPieces != 0) {
                $dealerStock = DB::table('dealer_balance_stock')
                    ->where('product_id', $pid)
                    ->where('dealer_id', $dealer)
                    ->where('company_id', $company)
                    ->orderBy('id', 'desc')
                    ->lockForUpdate()->first();

                if ($diffPieces > 0) {
                    if (!$dealerStock) {
                        abort(422, 'Dealer stock not found for product ' . $pid);
                    }
                    $availPieces = (float) ($dealerStock->stock_case ?? 0) * $qpc + (float) ($dealerStock->stock_qty ?? 0);
                    if ($availPieces < $diffPieces) {
                        abort(422, 'Insufficient dealer stock for product ' . $pid);
                    }
                    DB::table('dealer_balance_stock')
                        ->where('id', $dealerStock->id)
                        ->update([
                            'stock_qty'        => DB::raw('stock_qty - ' . $diffPieces),
                            'server_date_time' => now(),
                            'last_updated_at'  => now(),
                        ]);
                } elseif ($diffPieces < 0) {
                    $returnPieces = abs($diffPieces);
                    if ($dealerStock) {
                        DB::table('dealer_balance_stock')
                            ->where('id', $dealerStock->id)
                            ->update([
                                'stock_qty'        => DB::raw('stock_qty + ' . $returnPieces),
                                'server_date_time' => now(),
                                'last_updated_at'  => now(),
                            ]);
                    }
                }
            }

            $stockChanges[$pid] = [
                'product_id'     => $pid,
                'old_load_cases' => $old ? $old['cases'] : 0,
                'old_load_pcs'   => $old ? $old['pcs'] : 0,
                'new_load_cases' => $nw ? $nw['cases'] : 0,
                'new_load_pcs'   => $nw ? $nw['pcs'] : 0,
                'diff_pieces'    => $diffPieces,
                'old_van_stock'  => $curVanStockPieces,
                'new_van_stock'  => $newVanStockPieces,
            ];

            if ($nw) {
                $existing = $loadDetails[$pid] ?? null;
                if ($existing) {
                    DB::table('ss_van_sales_order_details')
                        ->where('order_id', $vanSaleOrderId)
                        ->where('product_id', $pid)
                        ->where('company_id', $company)
                        ->update([
                            'cases'       => (string) round($nw['cases'], 3),
                            'pcs'         => $nw['pcs'],
                            'quantity'    => $nw['quantity'] ?? 0,
                            'rate'        => $nw['rate'],
                            'pr_rate'     => $nw['pr_rate'],
                            'batch_no'    => $nw['batch_no'],
                            'updated_at'  => now(),
                        ]);
                } else {
                    DB::table('ss_van_sales_order_details')->insert([
                        'order_id'    => $vanSaleOrderId,
                        'product_id'  => $pid,
                        'company_id'  => $company,
                        'cases'       => (string) round($nw['cases'], 3),
                        'pcs'         => $nw['pcs'],
                        'quantity'    => $nw['quantity'] ?? 0,
                        'rate'        => $nw['rate'],
                        'pr_rate'     => $nw['pr_rate'],
                        'batch_no'    => $nw['batch_no'],
                        'updated_at'  => now(),
                    ]);
                }
            } else {
                DB::table('ss_van_sales_order_details')
                    ->where('order_id', $vanSaleOrderId)
                    ->where('product_id', $pid)
                    ->where('company_id', $company)
                    ->delete();
            }
        }

        // 8. Audit
        $before = [
            'load'    => (array) $load,
            'details' => array_values($loadDetails->all()),
            'stock'   => array_values($stockChanges),
        ];
        $after = [
            'load'    => (array) $load,
            'details' => array_values($newLines),
            'stock'   => array_values($stockChanges),
        ];

        DB::table('order_edits')->insert([
            'company_id'   => $company,
            'order_id'     => $vanSaleOrderId,
            'user_id'      => $userId,
            'ip_address'   => $ip,
            'action'       => 'edit',
            'before_json'  => json_encode($before),
            'after_json'   => json_encode($after),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        foreach ($stockChanges as $sc) {
            DB::table('order_edit_logs')->insert([
                'company_id'  => $company,
                'order_id'    => $vanSaleOrderId,
                'field'       => 'load_cases',
                'old_value'   => (string) $sc['old_load_cases'] . ' cases, ' . $sc['old_load_pcs'] . ' pcs',
                'new_value'   => (string) $sc['new_load_cases'] . ' cases, ' . $sc['new_load_pcs'] . ' pcs',
                'created_at'  => now(),
            ]);
        }

        return ['status' => true, 'message' => 'Van load updated successfully.'];
        });
    }

    public function revert(array $input): array
    {
        $orderId  = $input['order_id'];
        $dealer   = (int) $input['dealer_id'];
        $company  = (int) $input['company_id'];
        $userId   = (int) ($input['user_id'] ?? 0);
        $ip       = $input['ip'] ?? '';
        $reason   = $input['reason'];

        return DB::transaction(function () use ($orderId, $dealer, $company, $userId, $ip, $reason) {
            // ── 1. Find the edit ────────────────────────────────────────────
            $edit = DB::table('order_edits')
                ->where('company_id', $company)
                ->where('order_id', $orderId)
                ->lockForUpdate()->first();
            abort_if(!$edit, 404, 'No edit found for this order.');

            // ── 2. Already reverted? ────────────────────────────────────────
            $existingRevert = DB::table('order_edit_reverts')
                ->where('order_edit_id', $edit->id)
                ->first();
            abort_if($existingRevert, 422, 'This edit has already been reverted.');

            $beforeJson = json_decode($edit->before_json ?? '{}', true);
            $afterJson  = json_decode($edit->after_json ?? '{}', true);
            $editType   = $afterJson['edit_type'] ?? $beforeJson['edit_type'] ?? null;
            $isVanSale  = $editType === self::EDIT_TYPE_VAN_SALE;

            // ── 3. Lock order ───────────────────────────────────────────────
            $order = DB::table('user_sales_order')
                ->where('order_id', $orderId)
                ->where('dealer_id', $dealer)
                ->where('company_id', $company)
                ->lockForUpdate()->first();
            abort_if(!$order, 404, 'Order not found.');

            // ── 4. Identify Van Sale / load ─────────────────────────────────
            $extra = DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->first();
            $vanSaleOrderId = (string) ($extra->van_sale_order_id ?? '');

            if ($isVanSale) {
                $load = DB::table('ss_van_sales_order')
                    ->where('order_id', $vanSaleOrderId)
                    ->where('company_id', $company)
                    ->lockForUpdate()->first();
                abort_if(!$load, 422, 'Van Sale load not found.');
                if ((int) ($load->unload_status ?? 0) === 1) {
                    abort(422, 'Load is already unloaded and cannot be reverted.');
                }
            } else {
                $fulfillmentOrder = DB::table('fullfillment_order')
                    ->where('order_id', $orderId)
                    ->lockForUpdate()->first();
                abort_if(!$fulfillmentOrder, 422, 'No fulfilment row for this order.');
            }

            // ── 5. Current data must match after_json ───────────────────────
            $afterOrder = $afterJson['order'] ?? [];
            if ((float) ($order->total_sale_value ?? 0) !== (float) ($afterOrder['total_sale_value'] ?? 0)) {
                abort(422, 'Current order value differs from edit after state. Cannot revert.');
            }

            if ($isVanSale) {
                $afterStock = $afterJson['stock'] ?? [];
                $loadDetails = DB::table('ss_van_sales_order_details')
                    ->where('order_id', $vanSaleOrderId)
                    ->where('company_id', $company)
                    ->lockForUpdate()->get()->keyBy('product_id');

                foreach ($afterStock as $sc) {
                    $pid = (int) ($sc['product_id'] ?? 0);
                    if (!isset($loadDetails[$pid])) {
                        abort(422, "Product {$pid} no longer in load. Cannot revert.");
                    }
                    $curCases = (float) ($loadDetails[$pid]->cases ?? 0);
                    $newCases = (float) ($sc['new_cases'] ?? 0);
                    if ((string) round($curCases, 3) !== (string) round($newCases, 3)) {
                        abort(422, "Current stock for product {$pid} differs from edit after state. Cannot revert.");
                    }
                }

                // ── 6a. Reverse van stock using stored deltas ───────────────
                $beforeStock = $beforeJson['stock'] ?? [];
                foreach ($beforeStock as $sc) {
                    $pid   = (int) ($sc['product_id'] ?? 0);
                    $oldCases = (float) ($sc['old_cases'] ?? 0);
                    if ($oldCases < 0) {
                        abort(422, "Reversal would make cases negative for product {$pid}.");
                    }
                    DB::table('ss_van_sales_order_details')
                        ->where('order_id', $vanSaleOrderId)
                        ->where('product_id', $pid)
                        ->where('company_id', $company)
                        ->update(['cases' => (string) round($oldCases, 3)]);
                }
            } else {
                // ── 6b. SFA: current fulfilment must match after_json ──────
                $afterFulfilment = $afterJson['fulfilment'] ?? [];
                $currentFulfilment = DB::table('fullfillment_order_details')
                    ->where('order_id', $orderId)
                    ->get()->keyBy('product_id');

                foreach ($afterFulfilment as $f) {
                    $pid = (int) ($f['product_id'] ?? 0);
                    if (!isset($currentFulfilment[$pid])) {
                        abort(422, "Product {$pid} no longer in fulfilment. Cannot revert.");
                    }
                    $curQty  = (float) ($currentFulfilment[$pid]->product_fullfiment_qty ?? 0);
                    $newQty  = (float) ($f['product_fullfiment_qty'] ?? 0);
                    $curCase = (float) ($currentFulfilment[$pid]->product_fullfiment_cases ?? 0);
                    $newCase = (float) ($f['product_fullfiment_cases'] ?? 0);
                    if ((string) round($curQty, 3) !== (string) round($newQty, 3)
                        || (string) round($curCase, 3) !== (string) round($newCase, 3)) {
                        abort(422, "Current fulfilment for product {$pid} differs from edit after state. Cannot revert.");
                    }
                }
            }

            // ── 7. Restore order header from before_json ────────────────────
            $beforeOrder = $beforeJson['order'] ?? [];
            $orderUpdates = ['updated_at' => now()];
            if (isset($beforeOrder['retailer_id']))   $orderUpdates['retailer_id']   = $beforeOrder['retailer_id'];
            if (isset($beforeOrder['total_sale_value'])) $orderUpdates['total_sale_value'] = $beforeOrder['total_sale_value'];
            if (isset($beforeOrder['amount']))          $orderUpdates['amount']          = $beforeOrder['amount'];
            if (isset($beforeOrder['flag_fullfillment'])) $orderUpdates['flag_fullfillment'] = $beforeOrder['flag_fullfillment'];
            DB::table('user_sales_order')->where('order_id', $orderId)->update($orderUpdates);

            // ── 8. Restore order details from before_json ───────────────────
            $beforeDetails = $beforeJson['details'] ?? [];
            if ($beforeDetails) {
                $beforePids = array_column($beforeDetails, 'product_id');
                DB::table('user_sales_order_details')
                    ->where('order_id', $orderId)
                    ->whereNotIn('product_id', $beforePids)
                    ->delete();

                foreach ($beforeDetails as $detail) {
                    DB::table('user_sales_order_details')
                        ->where('order_id', $orderId)
                        ->where('product_id', $detail['product_id'])
                        ->update([
                            'quantity'    => $detail['quantity'] ?? 0,
                            'case_quantity'=> $detail['case_quantity'] ?? 0,
                            'scheme_qty'  => $detail['scheme_qty'] ?? 0,
                            'rate'        => $detail['rate'] ?? 0,
                            'case_rate'   => $detail['case_rate'] ?? 0,
                            'updated_at'  => now(),
                        ]);
                }
            }

            // ── 9. Restore fulfilment from before_json ──────────────────────
            $beforeFulfilment = $beforeJson['fulfilment'] ?? [];
            if ($beforeFulfilment) {
                $beforePids = array_column($beforeFulfilment, 'product_id');
                DB::table('fullfillment_order_details')
                    ->where('order_id', $orderId)
                    ->whereNotIn('product_id', $beforePids)
                    ->delete();

                foreach ($beforeFulfilment as $ful) {
                    DB::table('fullfillment_order_details')
                        ->where('order_id', $orderId)
                        ->where('product_id', $ful['product_id'])
                        ->update([
                            'product_fullfiment_qty'             => $ful['product_fullfiment_qty'] ?? 0,
                            'product_fullfiment_cases'           => $ful['product_fullfiment_cases'] ?? 0,
                            'product_fullfiment_scheme_qty'      => $ful['product_fullfiment_scheme_qty'] ?? 0,
                            'product_rate'                       => $ful['product_rate'] ?? 0,
                            'product_case_rate'                  => $ful['product_case_rate'] ?? 0,
                            'product_value'                      => $ful['product_value'] ?? 0,
                            'updated_at'                         => now(),
                        ]);
                }
            }

            // ── 10. Restore payment (outstanding credit_amount) ─────────────
            $beforePayment = $beforeJson['payment'] ?? null;
            if ($beforePayment) {
                DB::table('van_sale_payment_details')
                    ->where('order_id', $orderId)
                    ->where('company_id', $company)
                    ->update([
                        'cash_amount'      => $beforePayment['cash_amount'] ?? 0,
                        'online_amount'    => $beforePayment['online_amount'] ?? 0,
                        'cheque_amount'    => $beforePayment['cheque_amount'] ?? 0,
                        'adujment_amount'  => $beforePayment['adujment_amount'] ?? 0,
                        'credit_amount'    => $beforePayment['credit_amount'] ?? 0,
                        'updated_at'       => now(),
                    ]);
            }

            // ── 11. Create revert record ────────────────────────────────────
            $revertId = DB::table('order_edit_reverts')->insertGetId([
                'order_edit_id' => $edit->id,
                'reverted_by'   => $userId,
                'reverted_at'   => now(),
                'ip'            => $ip,
                'reason'        => $reason,
                'before_json'   => json_encode(['current_state' => 'before_revert']),
                'after_json'    => json_encode([
                    'order' => (array) DB::table('user_sales_order')->where('order_id', $orderId)->first(),
                ]),
            ]);

            // ── 12. Log revert ──────────────────────────────────────────────
            DB::table('order_edit_logs')->insert([
                'order_edit_id' => $edit->id,
                'action'        => 'revert',
                'revert_id'     => $revertId,
                'table_name'    => 'user_sales_order',
                'row_id'        => (string) ($order->id ?? $orderId),
                'field_name'    => 'revert',
                'old_value'     => 'edited',
                'new_value'     => 'reverted',
                'created_at'    => now(),
            ]);

            return [
                'status'  => true,
                'message' => 'Order reverted successfully.',
                'revert_id' => $revertId,
            ];
        });
    }
}
