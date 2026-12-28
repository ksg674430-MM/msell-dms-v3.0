<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderEditService
{
    private const COMPANY = 309;
    private const MODES = ['cash' => 'cash_amount', 'online' => 'online_amount', 'cheque' => 'cheque_amount', 'other' => 'other_amount'];

    public function editData(string $orderId, int $dealer, int $company): array
    {
        $order = $this->order($orderId, $dealer, $company);
        $loadId = $this->loadId($orderId);
        abort_if($loadId === '', 422, 'Only Van Sale orders can be edited.');
        $this->guard($order->date, $orderId, $company);
        $this->load($loadId, $dealer, $company);

        $stock = DB::table('ss_van_sales_order_details as s')
            ->join('catalog_product as cp', 'cp.id', '=', 's.product_id')
            ->where('s.order_id', $loadId)->where('s.company_id', $company)
            ->select('s.product_id', 'cp.name', 'cp.quantity_per_case as qpc', 's.cases')
            ->get()->keyBy('product_id');

        $lines = DB::table('user_sales_order_details as d')
            ->join('catalog_product as cp', 'cp.id', '=', 'd.product_id')
            ->where('d.order_id', $orderId)
            ->select('d.product_id', 'cp.name as product_name', 'd.quantity', 'd.case_quantity', 'd.scheme_qty',
                'd.rate', 'd.case_rate', 'cp.quantity_per_case as qpc')
            ->get();
        foreach ($lines as $l) {
            $l->load_cases_remaining = (float) ($stock[$l->product_id]->cases ?? 0);
            $l->product_id = (int) $l->product_id;
            $l->qpc = (float) $l->qpc;
        }
        foreach ($stock as $s) {
            $s->product_id = (int) $s->product_id;
        }

        [$vspd, $header] = $this->paymentRows($orderId, $company);
        $pay = $this->paymentState($vspd, $header);

        $orderById = (int) ($order->user_id ?? 0);
        $orderByUsers = DB::table('person')
            ->join('dealer_location_rate_list', 'dealer_location_rate_list.user_id', '=', 'person.id')
            ->whereIn('dealer_location_rate_list.dealer_id', [$dealer])
            ->join('person_login', 'person_login.person_id', '=', 'person.id')
            ->where('person.company_id', $company)
            ->where('person_login.person_status', 1)
            ->select(DB::raw("CONCAT_WS(' ', person.first_name, person.middle_name, person.last_name) as name"), 'person.id as id')
            ->pluck('name', 'id');

        $selectedUserId = $orderById;
        if ($selectedUserId > 0) {
            $retailers = DB::table('dealer_location_rate_list')
                ->join('retailer', 'retailer.location_id', '=', 'dealer_location_rate_list.location_id')
                ->whereIn('dealer_location_rate_list.user_id', [$selectedUserId])
                ->where('dealer_location_rate_list.company_id', $company)
                ->where('retailer.status', 1)
                ->pluck('retailer.name', 'retailer.id')
                ->unique()
                ->map(fn ($name, $id) => (object) ['id' => (int) $id, 'name' => $name])
                ->values();
        } else {
            $retailers = $this->retailers($dealer, $company, (string) $order->retailer_id);
        }

        $curRetailer = $order->retailer_id
            ? DB::table('retailer')->where('id', $order->retailer_id)->where('company_id', $company)->first(['id', 'name'])
            : null;
        if ($curRetailer && !$retailers->contains(fn ($r) => (int) $r->id === (int) $curRetailer->id)) {
            $retailers->push((object) ['id' => (int) $curRetailer->id, 'name' => $curRetailer->name]);
        }

        return [
            'order_id' => $orderId,
            'order_type' => 'van',
            'editable' => $pay['source'] !== null,
            'reason' => null,
            'sfa_editable' => false,
            'sfa_reason' => null,
            'van_editable' => $pay['source'] !== null,
            'van_reason' => null,
            'retailer_id' => (int) ($order->retailer_id ?? 0),
            'order_by' => $orderById,
            'order_by_users' => $orderByUsers,
            'van_retailers' => $retailers,
            'van_product_lines' => array_values($lines->map(fn ($l) => [
                'product_id' => (int) $l->product_id,
                'product_name' => $l->product_name,
                'quantity' => (float) ($l->quantity ?? 0),
                'case_quantity' => (float) ($l->case_quantity ?? 0),
                'scheme_qty' => (float) ($l->scheme_qty ?? 0),
                'rate' => (float) ($l->rate ?? 0),
                'case_rate' => (float) ($l->case_rate ?? 0),
                'quantity_per_case' => (float) ($l->qpc ?? 0),
                'load_cases_remaining' => (float) ($l->load_cases_remaining ?? 0),
            ])->all()),
           'load_products' => $stock->map(fn ($s) => [
                'product_id' => (int) $s->product_id,
                'name' => $s->name,
                'qpc' => (float) ($s->qpc ?? 0),
                'quantity_per_case' => (float) ($s->qpc ?? 0),
                'cases' => (string) ($s->cases ?? 0),
                'load_cases_remaining' => (float) ($s->cases ?? 0),
            ])->values()->all(),
            
            'payment' => $pay['values'],
            'product_lines' => [],
        ];
    }

    /** $rateFor(productId) returns [pcsRate, caseRate]. It is used only for newly added products. */
    public function vanSaleUpdate(array $in, callable $rateFor): array
    {
        return DB::transaction(function () use ($in, $rateFor) {
            ['order_id' => $orderId, 'dealer_id' => $dealer, 'company_id' => $company] = $in;

            $order = $this->order($orderId, $dealer, $company, true);
            $loadId = $this->loadId($orderId);
            abort_if($loadId === '', 422, 'Only Van Sale orders can be edited.');
            $this->guard($order->date, $orderId, $company);
            $this->load($loadId, $dealer, $company);

            $before = $this->snapshot($orderId, $loadId, $company);
            abort_if($before['payment_count'] > 1, 422, 'This order has more than one payment row.');

            $old = collect($before['details'])->keyBy('product_id');
            abort_if($old->count() !== count($before['details']), 422, 'This order has duplicate product rows.');
            $stock = collect($before['load'])->keyBy('product_id');
            abort_if($stock->count() !== count($before['load']), 422, 'This van load has duplicate product rows.');

            $new = [];
            foreach ($in['lines'] as $l) {
                $pid = (int) $l['product_id'];
                abort_if(isset($new[$pid]), 422, 'Duplicate product row.');
                abort_if(!isset($stock[$pid]), 422, "Product {$pid} is not in the van load.");
                [$rate, $caseRate] = isset($old[$pid]) ? [$old[$pid]->rate, $old[$pid]->case_rate] : $rateFor($pid);
                $new[$pid] = [
                    'quantity' => (int) ($l['quantity'] ?? 0),
                    'case_quantity' => (float) ($l['case_quantity'] ?? 0),
                    'scheme_qty' => (int) ($l['scheme_qty'] ?? 0),
                    'rate' => (float) $rate,
                    'case_rate' => (float) $caseRate,
                ];
            }

            // Stock: cases = current + old used - new used
            $pids = array_unique(array_merge($old->keys()->all(), array_keys($new)));
            $qpc = DB::table('catalog_product')->whereIn('id', $pids)->pluck('quantity_per_case', 'id');
            $stockNew = [];
            $oldNet = $newNet = 0.0;
            foreach ($pids as $pid) {
                $per = (float) ($qpc[$pid] ?? 0);
                abort_if($per <= 0, 422, "quantity_per_case missing or 0 for product {$pid}.");
                abort_if(!isset($stock[$pid]), 422, "Product {$pid} is not in the van load.");
                $o = isset($old[$pid]) ? (array) $old[$pid] : [];
                $n = $new[$pid] ?? [];
                $used = fn ($x) => (float) ($x['case_quantity'] ?? 0) + ((float) ($x['quantity'] ?? 0) + (float) ($x['scheme_qty'] ?? 0)) / $per;
                $value = fn ($x) => (float) ($x['quantity'] ?? 0) * (float) ($x['rate'] ?? 0) + (float) ($x['case_quantity'] ?? 0) * (float) ($x['case_rate'] ?? 0);
                $diff = $used($o) - $used($n);
                $left = (float) $stock[$pid]->cases + $diff;
                abort_if($diff < -0.0005 && $left < -0.0005, 422, "Not enough van stock for product {$pid}.");
                if (abs($diff) > 0.0005) {
                    $stockNew[$pid] = round($left, 3);
                }
                $oldNet += $value($o);
                $newNet += $value($n);
            }
            $delta = round($newNet - $oldNet, 2);

            // Payment and outstanding
            $vspd = $before['payment'];
            $payChanges = [];
            $state = $this->paymentState($vspd, $before['header']);
            if (!empty($in['payment'])) {
                $sum = 0;
                $changed = false;
                foreach (self::MODES as $mode => $col) {
                    $value = round((float) ($in['payment'][$mode] ?? 0), 2);
                    $sum += $value;
                    $payChanges[$col] = $value;
                    $changed = $changed || abs($value - $state['values'][$mode]) > 0.001;
                }
                if (!$changed) {
                    $payChanges = [];
                } else {
                    abort_if($state['source'] === null, 422, 'Payment is read-only for this order.');
                    abort_if(abs($sum - array_sum($state['values'])) > 0.001, 422, 'Total collection cannot change.');
                }
            }

            $due = null;
            if (abs($delta) > 0.001) {
                abort_if(!$vspd, 422, 'Cannot change order value: no payment record for this order.');
                $due = round((float) $vspd->credit_amount + $delta, 2);
                abort_if($due < 0, 422, 'Outstanding amount cannot go below 0.');
            }

            // Order header
            $header = ['updated_at' => now()];
            if (!empty($in['retailer_id']) && (string) $in['retailer_id'] !== (string) $order->retailer_id) {
                $valid = $this->retailers($dealer, $company, (string) $order->retailer_id)
                    ->contains(fn ($r) => (string) $r->id === (string) $in['retailer_id']);
                abort_if(!$valid, 422, 'Invalid retailer.');
                $header['retailer_id'] = (string) $in['retailer_id']; // string: large ids must not be rounded
              }
              if (isset($in['order_by']) && (int) $in['order_by'] !== (int) ($order->user_id ?? 0)) {
                  $header['user_id'] = (int) $in['order_by'];
            }
            if (abs($delta) > 0.001) {
                $header['total_sale_value'] = round((float) $order->total_sale_value + $delta, 2);
                $header['amount'] = round((float) $order->amount + $delta, 2);
            }
            DB::table('user_sales_order')->where('order_id', $orderId)->update($header);
            if (isset($header['retailer_id'])) {
                if ($before['header'] && property_exists($before['header'], 'retailer_id')) {
                    DB::table('fullfillment_order')->where('order_id', $orderId)->update(['retailer_id' => $header['retailer_id']]);
                }
                if ($vspd && property_exists($vspd, 'retailer_id')) {
                    DB::table('van_sale_payment_details')->where('id', $vspd->id)
                        ->update(['retailer_id' => $header['retailer_id'], 'server_date_time' => now()]);
                }
            }

            // Lines
            foreach ($old->keys()->diff(array_keys($new)) as $pid) {
                DB::table('user_sales_order_details')->where('order_id', $orderId)->where('product_id', $pid)->delete();
                DB::table('fullfillment_order_details')->where('order_id', $orderId)->where('product_id', $pid)->delete();
            }
            $ful = collect($before['fulfilment'])->keyBy('product_id');
            foreach ($new as $pid => $n) {
                $qtys = ['quantity' => $n['quantity'], 'case_quantity' => $n['case_quantity'], 'scheme_qty' => $n['scheme_qty']];
                $line = DB::table('user_sales_order_details')->where('order_id', $orderId)->where('product_id', $pid);
                if (isset($old[$pid])) {
                    $line->update($qtys);
                } else {
                    DB::table('user_sales_order_details')->insert($qtys + [
                        'order_id' => $orderId, 'product_id' => $pid, 'company_id' => $company,
                        'rate' => $n['rate'], 'case_rate' => $n['case_rate'], 'status' => 0,
                    ]);
                }
                // Guard against a column that silently cuts decimals
                $saved = DB::table('user_sales_order_details')->where('order_id', $orderId)->where('product_id', $pid)->value('case_quantity');
                abort_if(abs((float) $saved - $n['case_quantity']) > 0.001, 422, 'This case quantity cannot be stored. Enter whole cases.');

                if (!$before['header']) {
                    continue;
                }
                $rate = (float) ($ful[$pid]->product_rate ?? $n['rate']);
                $caseRate = (float) ($ful[$pid]->product_case_rate ?? $n['case_rate']);
                $row = [
                    'product_fullfiment_qty' => $n['quantity'],
                    'product_fullfiment_cases' => $n['case_quantity'],
                    'product_fullfiment_scheme_qty' => $n['scheme_qty'],
                    'product_rate' => $rate,
                    'product_case_rate' => $caseRate,
                    'product_value' => round($n['quantity'] * $rate + $n['case_quantity'] * $caseRate, 2),
                    'updated_at' => now(),
                ];
                if (isset($ful[$pid])) {
                    // Reports add scheme_cases and scheme_qty, so clear scheme_cases when scheme changes
                    if ((int) ($ful[$pid]->product_fullfiment_scheme_qty ?? 0) !== $n['scheme_qty']) {
                        $row['product_fullfiment_scheme_cases'] = 0;
                    }
                    DB::table('fullfillment_order_details')->where('order_id', $orderId)->where('product_id', $pid)->update($row);
                } else {
                    DB::table('fullfillment_order_details')->insert($row + [
                        'order_id' => $orderId, 'product_id' => $pid, 'company_id' => $company,
                        'product_name' => 'Van Order', 'product_qty' => $n['quantity'],
                        'product_qty_cases' => $n['case_quantity'], 'created_at' => now(),
                    ]);
                }
                $savedCases = DB::table('fullfillment_order_details')->where('order_id', $orderId)->where('product_id', $pid)->value('product_fullfiment_cases');
                abort_if(abs((float) $savedCases - $n['case_quantity']) > 0.001, 422, 'This case quantity cannot be stored. Enter whole cases.');
            }

            foreach ($stockNew as $pid => $cases) {
                $this->setStock($loadId, $pid, $company, $cases);
            }

            // Payment writes
            if ($payChanges && $state['source'] === 'fo') {
                abort_if($payChanges['other_amount'] > 0, 422, '"Other" is not available for this order.');
                DB::table('fullfillment_order')->where('order_id', $orderId)
                    ->update(array_diff_key($payChanges, ['other_amount' => 0]));
            }
            $vspdUpdate = $state['source'] === 'vspd' ? $payChanges : [];
            if ($due !== null) {
                $vspdUpdate['credit_amount'] = $due;
                if ($before['header'] && (float) ($before['header']->outstanding_amount ?? 0) != 0) {
                    DB::table('fullfillment_order')->where('order_id', $orderId)->update(['outstanding_amount' => $due]);
                }
            }
            if ($vspdUpdate) {
                DB::table('van_sale_payment_details')->where('id', $vspd->id)
                    ->update($vspdUpdate + ['server_date_time' => now()]);
                $this->logPayment($vspd, $in['user_id']);
            }

            $after = $this->snapshot($orderId, $loadId, $company);
            $pick = fn ($x) => $this->clean(json_decode(json_encode([$x['order'], $x['details'], $x['payment']]), true));
            abort_if($pick($before) == $pick($after), 422, 'No changes to save.');
            $this->audit($in, $orderId, $before, $after);

            return ['status' => true, 'message' => 'Van Sale updated successfully.'];
        });
    }

    /** lines: [{product_id, expected_remaining, change}] in cases. Dealer stock is not touched. */
    public function vanLoadUpdate(array $in): array
    {
        return DB::transaction(function () use ($in) {
            ['load_id' => $loadId, 'dealer_id' => $dealer, 'company_id' => $company] = $in;
            $load = $this->load($loadId, $dealer, $company);
            $this->guard($load->sale_date, $loadId, $company);

            $rows = fn () => DB::table('ss_van_sales_order_details')
                ->where('order_id', $loadId)->where('company_id', $company)->lockForUpdate()->get();
            $before = $rows();

            foreach ($in['lines'] as $l) {
                $pid = (int) $l['product_id'];
                $match = $before->where('product_id', $pid);
                abort_if($match->count() !== 1, 422, "Product {$pid} cannot be edited in this load.");
                $row = $match->first();
                $per = (float) DB::table('catalog_product')->where('id', $pid)->value('quantity_per_case');
                abort_if($per <= 0, 422, "quantity_per_case missing or 0 for product {$pid}.");
                $loose = (float) ($row->pcs ?? 0) / $per;
                $remaining = (float) $row->cases + $loose;
                abort_if(abs($remaining - (float) $l['expected_remaining']) > 0.01, 422, 'Stock has changed. Reload the report and try again.');
                $cases = round((float) $row->cases + (float) $l['change'], 3);
                abort_if($cases + $loose < -0.0005, 422, 'Load qty cannot be less than the sold qty.');
                $this->setStock($loadId, $pid, $company, $cases);
            }

            $this->audit($in, $loadId, ['load' => $before->all()], ['load' => $rows()->all()], 'van_load');

            return ['status' => true, 'message' => 'Van load updated successfully.'];
        });
    }

    public function revert(array $in): array
    {
        return DB::transaction(function () use ($in) {
            ['order_id' => $orderId, 'dealer_id' => $dealer, 'company_id' => $company] = $in;
            abort_if($company !== self::COMPANY, 403, 'Order edit is not enabled for this company.');

            $edit = DB::table('order_edits')->where('company_id', $company)->where('order_id', $orderId)->lockForUpdate()->first();
            abort_if(!$edit, 404, 'No edit found for this order.');
            abort_if(DB::table('order_edit_reverts')->where('order_edit_id', $edit->id)->exists(), 422, 'Already reverted.');
            $before = json_decode($edit->before_json, true);
            $after = json_decode($edit->after_json, true);
            abort_if(($after['edit_type'] ?? '') !== 'van_sale' || !isset($after['header_exists']), 422, 'This edit cannot be reverted automatically.');

            $this->order($orderId, $dealer, $company, true);
            $loadId = $this->loadId($orderId);
            $this->load($loadId, $dealer, $company);
            $current = $this->snapshot($orderId, $loadId, $company);
            $now = json_decode(json_encode($current), true);
            foreach (['order', 'details', 'fulfilment', 'header', 'payment'] as $key) {
                abort_if($this->clean($now[$key]) != $this->clean($after[$key]), 422, 'Data changed after the edit. Cannot revert.');
            }

            // Reverse only the stock delta, so later sales from this load stay intact
            $was = collect($before['load'])->keyBy('product_id');
            $became = collect($after['load'])->keyBy('product_id');
            foreach ($current['load'] as $row) {
                $pid = $row->product_id;
                $diff = (float) ($was[$pid]['cases'] ?? 0) - (float) ($became[$pid]['cases'] ?? 0);
                if (abs($diff) < 0.0005) {
                    continue;
                }
                $cases = round((float) $row->cases + $diff, 3);
                abort_if($cases < 0, 422, 'Reversal would make van stock negative.');
                $this->setStock($loadId, $pid, $company, $cases);
            }

            DB::table('user_sales_order')->where('order_id', $orderId)->update($before['order']);
            foreach (['details' => 'user_sales_order_details', 'fulfilment' => 'fullfillment_order_details'] as $key => $table) {
                DB::table($table)->where('order_id', $orderId)->delete();
                if ($before[$key]) {
                    DB::table($table)->insert($before[$key]);
                }
            }
            if ($before['header']) {
                DB::table('fullfillment_order')->where('order_id', $orderId)->update($before['header']);
            }
            if ($before['payment']) {
                DB::table('van_sale_payment_details')->where('id', $before['payment']['id'])
                    ->update(array_merge($before['payment'], ['server_date_time' => now()]));
                $this->logPayment($current['payment'], $in['user_id']);
            }

            $revertId = DB::table('order_edit_reverts')->insertGetId([
                'order_edit_id' => $edit->id, 'reverted_by' => $in['user_id'], 'reverted_at' => now(),
                'ip' => $in['ip'], 'reason' => $in['reason'],
                'before_json' => json_encode($current), 'after_json' => json_encode($before),
            ]);
            DB::table('order_edit_logs')->insert([
                'order_edit_id' => $edit->id, 'action' => 'revert', 'revert_id' => $revertId,
                'table_name' => 'user_sales_order', 'row_id' => $orderId, 'field_name' => 'revert',
                'old_value' => 'edited', 'new_value' => 'reverted', 'created_at' => now(),
            ]);

            return ['status' => true, 'message' => 'Order reverted successfully.'];
        });
    }

    // ── helpers ─────────────────────────────────────────────

    private function order(string $orderId, int $dealer, int $company, bool $lock = false): object
    {
        $q = DB::table('user_sales_order')->where('order_id', $orderId)
            ->where('dealer_id', $dealer)->where('company_id', $company);
        $order = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_if(!$order, 404, 'Order not found.');
        return $order;
    }

    private function loadId(string $orderId): string
    {
        $id = (string) DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->value('van_sale_order_id');
        return $id === '0' ? '' : $id;
    }

    private function load(string $loadId, int $dealer, int $company): object
    {
        $load = DB::table('ss_van_sales_order')->where('order_id', $loadId)
            ->where('company_id', $company)->where('dealer_id', $dealer)->lockForUpdate()->first();
        abort_if(!$load, 422, 'Van load not found.');
        abort_if((int) ($load->unload_status ?? 0) === 1, 422, 'Load is already unloaded and cannot be edited.');
        return $load;
    }

    private function guard($date, string $id, int $company): void
    {
        abort_if($company !== self::COMPANY, 403, 'Order edit is not enabled for this company.');
        abort_if(\Carbon\Carbon::parse($date)->lt(now()->subDays(45)->startOfDay()), 422, 'Records older than 45 days cannot be edited.');
        abort_if(DB::table('order_edits')->where('company_id', $company)->where('order_id', $id)->exists(), 422, 'This has already been edited once.');
    }

    private function retailers(int $dealer, int $company, string $currentId)
    {
        $list = DB::table('retailer')
            ->join('dealer_location_rate_list as l', 'l.location_id', '=', 'retailer.location_id')
            ->where('l.dealer_id', $dealer)->where('retailer.company_id', $company)
            ->select(DB::raw('CAST(retailer.id AS CHAR) as id'), 'retailer.name')
            ->distinct()->orderBy('retailer.name')->get();
        if (!$list->contains(fn ($r) => (string) $r->id === $currentId)) {
            $cur = DB::table('retailer')->where('id', $currentId)->where('company_id', $company)
                ->select(DB::raw('CAST(id AS CHAR) as id'), 'name')->first();
            if ($cur) {
                $list->push($cur);
            }
        }
        return $list;
    }

    private function paymentRows(string $orderId, int $company): array
    {
        return [
            DB::table('van_sale_payment_details')->where('order_id', $orderId)->where('company_id', $company)->first(),
            DB::table('fullfillment_order')->where('order_id', $orderId)->first(),
        ];
    }

    private function paymentState(?object $vspd, ?object $header): array
    {
        $v = $f = [];
        foreach (self::MODES as $mode => $col) {
            $v[$mode] = round((float) ($vspd->$col ?? 0), 2);
            $f[$mode] = $mode === 'other' ? 0.0 : round((float) ($header->$col ?? 0), 2);
        }
        $vt = array_sum($v);
        $ft = array_sum($f);
        $source = $vt > 0 ? 'vspd' : ($ft > 0 ? 'fo' : null);
        if ($vt > 0 && $ft > 0 && abs($vt - $ft) > 0.001) {
            $source = null;
        }
        return ['source' => $source, 'values' => $source === 'fo' ? $f : $v];
    }

    private function snapshot(string $orderId, string $loadId, int $company): array
    {
        $rows = fn ($table, $id) => DB::table($table)->where('order_id', $id)->orderBy('product_id')->lockForUpdate()->get()->all();
        $pay = DB::table('van_sale_payment_details')->where('order_id', $orderId)->where('company_id', $company)->lockForUpdate()->get();
        $header = DB::table('fullfillment_order')->where('order_id', $orderId)->lockForUpdate()->first();

        return [
            'order' => DB::table('user_sales_order')->where('order_id', $orderId)->first(),
            'details' => $rows('user_sales_order_details', $orderId),
            'fulfilment' => $rows('fullfillment_order_details', $orderId),
            'header' => $header,
            'header_exists' => (bool) $header,
            'payment' => $pay->first(),
            'payment_count' => $pay->count(),
            'load' => DB::table('ss_van_sales_order_details')->where('order_id', $loadId)
                ->where('company_id', $company)->orderBy('product_id')->lockForUpdate()->get()->all(),
        ];
    }

    private function clean($data)
    {
        if (!is_array($data)) {
            return $data;
        }
        unset($data['updated_at'], $data['server_date_time'], $data['id']);
        return array_map(fn ($x) => $this->clean($x), $data);
    }

    private function setStock(string $loadId, $pid, int $company, float $cases): void
    {
        DB::table('ss_van_sales_order_details')->where('order_id', $loadId)
            ->where('product_id', $pid)->where('company_id', $company)
            ->update(['cases' => (string) $cases]);
    }

    // private function logPayment(object $old, int $userId): void
    // {
    //     $new = DB::table('van_sale_payment_details')->where('id', $old->id)->first();
    //     $log = (array) $new;
    //     unset($log['id']);
    //     foreach (self::MODES as $col) {
    //         $log[$col] = (float) ($new->$col ?? 0) - (float) ($old->$col ?? 0);
    //     }
    //     $log = array_merge($log, [
    //         'payment_id' => $old->id, 'order_due' => $new->credit_amount, 'amount' => 0, 'adujment_amount' => 0,
    //         'flag' => 'order_edit', 'updated_by' => $userId ?: null, 'updated_at' => now(), 'server_date_time' => now(),
    //     ]);
    //     $columns = array_flip(Schema::getColumnListing('van_sale_payment_details_log'));
    //     DB::table('van_sale_payment_details_log')->insert(array_intersect_key($log, $columns));
    // }

    private function logPayment(object $old, int $userId): void
    {
        $new = DB::table('van_sale_payment_details')->where('id', $old->id)->first();
        $log = (array) $new;
        unset($log['id']);

        // Delta for all collection modes AND credit_amount
        foreach (array_merge(array_values(self::MODES), ['credit_amount']) as $col) {
            $log[$col] = (float) ($new->$col ?? 0) - (float) ($old->$col ?? 0);
        }

        $log = array_merge($log, [
            'payment_id'      => $old->id,
            'order_due'       => $new->credit_amount,
            'amount'          => 0,
            'adujment_amount' => 0,
            'flag'            => 'order_edit',
            'updated_by'      => $userId ?: null,
            'updated_at'      => now(),
            'server_date_time'=> now(),
        ]);
        $columns = array_flip(Schema::getColumnListing('van_sale_payment_details_log'));
        DB::table('van_sale_payment_details_log')->insert(array_intersect_key($log, $columns));
    }

    private function audit(array $in, string $id, array $before, array $after, string $type = 'van_sale'): void
    {
        $editId = DB::table('order_edits')->insertGetId([
            'company_id' => $in['company_id'], 'dealer_id' => $in['dealer_id'], 'order_id' => $id,
            'edited_by' => $in['user_id'], 'edited_at' => now(), 'ip' => $in['ip'],
            'before_json' => json_encode($before),
            'after_json' => json_encode($after + ['edit_type' => $type]),
        ]);

        $tables = ['order' => 'user_sales_order', 'details' => 'user_sales_order_details',
            'fulfilment' => 'fullfillment_order_details', 'header' => 'fullfillment_order',
            'payment' => 'van_sale_payment_details', 'load' => 'ss_van_sales_order_details'];
        foreach ($tables as $key => $table) {
            if (!array_key_exists($key, $before)) {
                continue;
            }
            $index = function ($data) use ($key, $id) {
                if (in_array($key, ['details', 'fulfilment', 'load'])) {
                    return collect($data)->keyBy('product_id')->map(fn ($r) => (array) $r)->all();
                }
                return $data ? [$id => (array) $data] : [];
            };
            $old = $index($before[$key]);
            $new = $index($after[$key]);
            foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $rowId) {
                $o = $old[$rowId] ?? [];
                $n = $new[$rowId] ?? [];
                foreach (array_keys($o + $n) as $field) {
                    if (in_array($field, ['id', 'created_at', 'updated_at', 'server_date_time']) || ($o[$field] ?? null) == ($n[$field] ?? null)) {
                        continue;
                    }
                    DB::table('order_edit_logs')->insert([
                        'order_edit_id' => $editId, 'action' => 'edit', 'revert_id' => null,
                        'table_name' => $table, 'row_id' => (string) $rowId, 'field_name' => $field,
                        'old_value' => isset($o[$field]) ? (string) $o[$field] : null,
                        'new_value' => isset($n[$field]) ? (string) $n[$field] : null,
                        'created_at' => now(),
                    ]);
                }
            }
        }
    }
}