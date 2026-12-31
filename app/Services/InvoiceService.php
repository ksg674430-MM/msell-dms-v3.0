<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InvoiceService
{
    public const BUYER = 'IF(ch_created_for_dealer_id > 0, ch_created_for_dealer_id, ch_retailer_id)';

    private const RECEIVED = 'The distributor has already received this invoice, so it cannot be edited, cancelled or deleted.';

    public function reason(string $invoiceId, int $dealerId): ?string
    {
        $inv = DB::selectOne(
            "SELECT id, ch_no, dispatch_status, payment_status, isclaim, ch_retailer_id, ch_created_for_dealer_id
               FROM challan_order
              WHERE id = ? AND ch_dealer_id = ?
              LIMIT 1",
            [$invoiceId, $dealerId]
        );
        if (!$inv) return 'Invoice not found.';
        if ($this->distributorOrder($inv)['received']) return self::RECEIVED;

        if ((int) $inv->dispatch_status === 3) return 'Invoice already cancelled.';
        if ((int) $inv->dispatch_status === 1) return 'Invoice already dispatched.';
        if (in_array((int) $inv->payment_status, [1, 2], true)) return 'Payment already recorded against this invoice.';
        if ((int) $inv->isclaim === 1) return 'Claim already filed against this invoice.';

        if (DB::selectOne("SELECT id FROM einvoice_api_logs WHERE challan_id = ? AND status = 1 LIMIT 1", [(string) $inv->id])) {
            return 'E-invoice (IRN) already generated for this invoice.';
        }

        if (DB::selectOne(
            "SELECT id FROM dms_retailer_images_amount_claim WHERE order_id = ? AND dealer_id = ? LIMIT 1",
            [(string) $inv->id, $dealerId]
        )) {
            return 'Claim exists for this invoice.';
        }

        if (DB::selectOne("SELECT 1 AS x FROM dms_challan_claim_details WHERE challan_id = ? LIMIT 1", [(string) $inv->id])) {
            return 'A Rate Difference claim exists for this invoice.';
        }

        return null;
    }

    public function outstanding(int $dealerId, array $retailerIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $retailerIds)));
        if (!$ids) return [];

        $invoices = DB::table('challan_order')
            ->where('ch_dealer_id', $dealerId)
            ->where('payment_status', '!=', '1')
            ->whereIn('ch_retailer_id', $ids)
            ->groupBy('ch_retailer_id')
            ->pluck(DB::raw('SUM(remaining)'), 'ch_retailer_id');

        $oldDues = DB::table('old_payment_dues')
            ->where('ch_dealer_id', $dealerId)
            ->where('payment_status', '0')
            ->whereIn('ch_retailer_id', $ids)
            ->groupBy('ch_retailer_id')
            ->pluck(DB::raw('SUM(remaining)'), 'ch_retailer_id');

        $map = [];
        foreach ($ids as $id) {
            $map[$id] = round((float) ($invoices[$id] ?? 0) + (float) ($oldDues[$id] ?? 0), 2);
        }
        return $map;
    }

    public static function parseCreditLimit($value): ?float
    {
        $v = trim((string) $value);
        return is_numeric($v) && (float) $v >= 0 ? round((float) $v, 2) : null;
    }

    public function creditLimits(array $retailerIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $retailerIds)));
        if (!$ids) return [];

        return DB::table('retailer')
            ->whereIn('id', $ids)
            ->pluck('credit_time_limit', 'id')
            ->map(fn ($v) => self::parseCreditLimit($v))
            ->all();
    }

    public function creditBlock(int $dealerId, string $retailerId): ?string
    {
        $limit = $this->creditLimits([$retailerId])[$retailerId] ?? null;
        if ($limit === null) return null;

        $outstanding = $this->outstanding($dealerId, [$retailerId])[$retailerId] ?? 0.0;
        if ($outstanding <= $limit) return null;

        return sprintf(
            'Credit limit exceeded: outstanding balance Rs. %s is more than the credit limit Rs. %s. Collect payment or raise the credit limit before making an invoice.',
            number_format($outstanding, 2),
            number_format($limit, 2)
        );
    }

    public function fulfilSalesOrder(int $dealerId, string $orderId, array $invoicedQty): void
    {
        $order = DB::selectOne(
            "SELECT order_status FROM user_sales_order WHERE order_id = ? AND dealer_id = ? LIMIT 1 FOR UPDATE",
            [$orderId, $dealerId]
        );
        if (!$order || !in_array((string) $order->order_status, ['0', '7'], true)) {
            throw new \RuntimeException("Order {$orderId} is not open for invoicing.");
        }

        foreach ($invoicedQty as $productId => $qty) {
            $line = DB::selectOne(
                "SELECT d.id, d.quantity, d.remaining_qty, d.status, p.name
                   FROM user_sales_order_details d
                   LEFT JOIN catalog_product p ON p.id = d.product_id
                  WHERE d.order_id = ? AND d.product_id = ?
                  ORDER BY d.status = 2, d.id
                  LIMIT 1",
                [$orderId, $productId]
            );
            if (!$line) {
                continue;
            }
            $open = (int) $line->status === 2 ? 0.0 : ((float) $line->remaining_qty > 0 ? (float) $line->remaining_qty : (float) $line->quantity);
            if ((float) $qty > $open + 0.0000001) {
                throw new \RuntimeException(sprintf(
                    'Order %s has only %s open for "%s", but %s is being invoiced.',
                    $orderId,
                    rtrim(rtrim(number_format($open, 3, '.', ''), '0'), '.'),
                    $line->name ?? $productId,
                    rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.')
                ));
            }
            $left = $open - (float) $qty;
            if ($left > 0.0000001) {
                DB::update("UPDATE user_sales_order_details SET remaining_qty = ? WHERE id = ?", [$left, $line->id]);
            } else {
                DB::update("UPDATE user_sales_order_details SET status = 2, remaining_qty = 0 WHERE id = ?", [$line->id]);
            }
        }

        $this->refreshOrderStatus($orderId, $dealerId);
    }

    public function distributorOrders(array $invoices): array
    {
        $found = [];
        foreach (array_chunk($invoices, 1000) as $chunk) {
            $buyers = $numbers = $ids = [];
            foreach ($chunk as $inv) {
                $buyers[] = $this->buyerId($inv);
                $ids[]    = (string) $inv->id;
                array_push($numbers, (string) $inv->ch_no, 'ADL-' . $inv->ch_no);
            }

            $orders = DB::table('purchase_order')
                ->whereIn('dealer_id', array_values(array_unique(array_filter($buyers))))
                ->where(fn ($q) => $q->whereIn('challan_no', $numbers)->orWhereIn('order_id', $numbers)->orWhereIn('id', $ids))
                ->get(['auto', 'id', 'order_id', 'dealer_id', 'challan_no', 'receive_date'])
                ->groupBy('dealer_id');

            foreach ($chunk as $inv) {
                $chNo  = (string) $inv->ch_no;
                $mine  = $orders->get($this->buyerId($inv), collect())->filter(fn ($po) => (string) $po->order_id === $chNo
                    || (string) $po->challan_no === 'ADL-' . $chNo
                    || ((int) $inv->ch_created_for_dealer_id > 0 && ((string) $po->id === (string) $inv->id || (string) $po->challan_no === $chNo)));
                $order = $mine->first(fn ($po) => (string) $po->order_id === $chNo
                    || (string) $po->challan_no === 'ADL-' . $chNo
                    || ((string) $po->id === (string) $inv->id && (string) $po->challan_no === $chNo));

                $found[(string) $inv->id] = [
                    'buyer_id' => (int) $inv->ch_created_for_dealer_id > 0 || $order ? $this->buyerId($inv) : 0,
                    'order'    => $order,
                    'received' => $mine->contains(fn ($po) => $this->isReceived($po->receive_date)),
                ];
            }
        }
        return $found;
    }

    public function openDirectInvoices(int $dealerId): array
    {
        $invoices = DB::table('challan_order as co')
            ->join('dealer as d', 'd.id', '=', 'co.ch_retailer_id')
            ->where('co.ch_dealer_id', $dealerId)
            ->where('co.payment_status', '!=', '1')
            ->where('co.ch_created_for_dealer_id', 0)
            ->get(['co.id', 'co.ch_no', 'co.ch_retailer_id', 'co.ch_created_for_dealer_id'])
            ->all();

        return array_map('strval', array_keys(array_filter($this->distributorOrders($invoices), fn ($found) => $found['buyer_id'] > 0)));
    }

    public function distributorInvoices(int $dealerId): Builder
    {
        return DB::table('challan_order')
            ->where('ch_dealer_id', $dealerId)
            ->where('payment_status', '!=', '1')
            ->where(fn ($q) => $q->where('ch_created_for_dealer_id', '>', 0)->orWhereIn('id', $this->openDirectInvoices($dealerId)));
    }

    public function distributorOutstanding(int $dealerId, array $distributorIds): array
    {
        $invoices = $this->distributorInvoices($dealerId)
            ->whereIn(DB::raw(self::BUYER), array_map('strval', $distributorIds))
            ->selectRaw(self::BUYER . ' as buyer_id, SUM(remaining) as due')
            ->groupBy('buyer_id')
            ->pluck('due', 'buyer_id');

        $oldDues = DB::table('old_payment_dues')
            ->where('ch_dealer_id', $dealerId)
            ->where('payment_status', '0')
            ->whereIn('distributor_id', $distributorIds)
            ->groupBy('distributor_id')
            ->pluck(DB::raw('SUM(remaining)'), 'distributor_id');

        $map = [];
        foreach ($distributorIds as $id) {
            $map[$id] = round((float) ($invoices[$id] ?? 0) + (float) ($oldDues[$id] ?? 0), 2);
        }
        return $map;
    }

    public function distributorOrder(object $invoice): array
    {
        $found = $this->distributorOrders([$invoice])[(string) $invoice->id];
        if ($found['order'] || $found['received'] || !$found['buyer_id']) return $found;

        $order = DB::selectOne(
            "SELECT po.auto, po.id, po.order_id, po.dealer_id, po.challan_no, po.receive_date
               FROM purchase_order po
               JOIN purchase_order_details pod ON pod.order_id = po.order_id
              WHERE po.dealer_id = ? AND pod.purchase_inv = ?
              LIMIT 1",
            [$found['buyer_id'], 'ADL-' . $invoice->ch_no]
        );
        return $order ? ['order' => $order, 'received' => $this->isReceived($order->receive_date)] + $found : $found;
    }

    public function lockDistributorOrder(object $order): array
    {
        $header = DB::selectOne("SELECT * FROM purchase_order WHERE auto = ? LIMIT 1 FOR UPDATE", [(int) $order->auto]);
        if (!$header) throw new \RuntimeException('The distributor order for this invoice was changed. Reload and try again.');
        if ($this->isReceived($header->receive_date)) throw new \RuntimeException(self::RECEIVED);

        return ['header' => $header, 'items' => DB::table('purchase_order_details')->whereIn('order_id', $this->orderKeys($order))->get()->all()];
    }

    public function rewriteDistributorOrder(array $locked, object $invoice, array $lines, string $chDate, bool $sameState): void
    {
        $order = $locked['header'];
        $first = $locked['items'][0] ?? null;
        $old   = (string) $order->challan_no === 'ADL-' . $invoice->ch_no;
        $codes = DB::table('catalog_product')->whereIn('id', array_column($lines, 'product_id'))->pluck('itemcode', 'id');

        DB::table('purchase_order_details')->whereIn('order_id', $this->orderKeys($order))->delete();
        DB::table('purchase_order_details')->insert(array_map(function ($l) use ($order, $first, $old, $codes, $sameState) {
            $vat = (float) $l['vat_amt'];
            return [
                'id'             => $first->id ?? $order->id,
                'order_id'       => $first->order_id ?? $order->id,
                'company_id'     => $first->company_id ?? $order->company_id,
                'purchase_inv'   => $first->purchase_inv ?? null,
                'product_id'     => $l['product_id'],
                'item_code'      => mb_substr((string) ($codes[$l['product_id']] ?? ''), 0, 10),
                'rate'           => $l['product_rate'],
                'pr_rate'        => $l['product_rate'],
                'quantity'       => (int) round((float) $l['qty']),
                'scheme_qty'     => (int) round((float) $l['free_qty']),
                'mrp'            => $l['mrp'],
                'batch_no'       => $l['batch_no'],
                'mfg_date'       => $l['mfg_date'] > '1971-01-01' ? $l['mfg_date'] : null,
                'cases'          => 0,
                'pcs'            => 0,
                'gross_amt'      => round((float) $l['qty'] * (float) $l['product_rate'], 2),
                'td_amount'      => $l['dis_amt'],
                'sch_amt'        => 0,
                'spl_amt'        => $l['cash_amt'],
                'cd_amount'      => $old ? $l['spl_disc_amt'] : round($l['spl_disc_amt'] + $l['cd_amt'], 2),
                'atd_amt'        => $old ? $l['cd_amt'] : 0,
                'taxable_amount' => round((float) $l['taxable_amt'] - $vat, 2),
                'cgst_amount'    => $sameState ? round($vat / 2, 2) : 0,
                'sgst_amount'    => $sameState ? round($vat / 2, 2) : 0,
                'igst_amount'    => $sameState ? 0 : $vat,
                'gst_percentage' => $l['tax'],
                'total_amount'   => $l['taxable_amt'],
            ];
        }, $lines));

        DB::update("UPDATE purchase_order SET ch_date = ? WHERE auto = ?", [$chDate, (int) $order->auto]);
        if ($orderId = $this->demandOrderId((string) $invoice->id)) {
            DB::update("UPDATE demand_order SET ch_date = ? WHERE order_id = ? AND challan_no = ?", [$chDate, $orderId, (string) $invoice->ch_no]);
        }
    }

    public function reopenDistributorOrder(object $invoice, ?array $locked): void
    {
        $orderId = $this->demandOrderId((string) $invoice->id);
        $order   = $locked['header'] ?? null;

        if ($order) {
            DB::table('purchase_order_details')->whereIn('order_id', $this->orderKeys($order))->delete();
        }
        if ($order && (string) $order->id !== (string) $invoice->id) {
            DB::delete("DELETE FROM purchase_order WHERE auto = ?", [(int) $order->auto]);
        } elseif ($order) {
            DB::update("UPDATE purchase_order SET challan_no = '0', ch_date = NULL WHERE auto = ?", [(int) $order->auto]);
            DB::insert(
                "INSERT INTO purchase_order_details (id, order_id, company_id, product_id, mrp, rate, quantity, scheme_qty, cases, pcs, pr_rate)
                 SELECT dd.order_id, dd.order_id, o.company_id, dd.product_id, dd.mrp, dd.rate, dd.quantity, dd.free_qty, 0, 0, 0
                   FROM demand_order_details dd
                   JOIN demand_order o ON o.order_id = dd.order_id
                  WHERE dd.order_id = ?",
                [(string) $order->id]
            );
        }
        if ($orderId !== '') {
            DB::update("UPDATE demand_order SET status = 0, challan_no = NULL, ch_date = NULL WHERE order_id = ?", [$orderId]);
        }
    }

    protected function buyerId(object $invoice): int
    {
        return (int) $invoice->ch_created_for_dealer_id ?: (int) $invoice->ch_retailer_id;
    }

    protected function demandOrderId(string $invoiceId): string
    {
        return (string) DB::scalar("SELECT order_id FROM challan_order_details WHERE ch_id = ? AND order_id NOT IN ('', '0') LIMIT 1", [$invoiceId]);
    }

    protected function orderKeys(object $order): array
    {
        return array_values(array_unique([(string) $order->id, (string) $order->order_id]));
    }

    protected function isReceived(?string $receiveDate): bool
    {
        return !empty($receiveDate) && !str_starts_with($receiveDate, '0000');
    }

    public function reopenSalesOrders(array $lines, int $dealerId): void
    {
        $byOrder = [];
        foreach ($lines as $l) {
            $l = (array) $l;
            $orderId = trim((string) ($l['order_id'] ?? ''));
            if ($orderId === '') continue;
            $byOrder[$orderId][(int) $l['product_id']] = ($byOrder[$orderId][(int) $l['product_id']] ?? 0) + (float) $l['qty'];
        }

        foreach ($byOrder as $orderId => $products) {
            $order = DB::selectOne("SELECT order_status FROM user_sales_order WHERE order_id = ? AND dealer_id = ? LIMIT 1 FOR UPDATE", [$orderId, $dealerId]);
            if (!$order || !in_array((string) $order->order_status, ['0', '1', '7'], true)) continue;

            foreach ($products as $productId => $qty) {
                $line = DB::selectOne(
                    "SELECT id, quantity, remaining_qty, status FROM user_sales_order_details
                      WHERE order_id = ? AND product_id = ?
                      ORDER BY id LIMIT 1",
                    [$orderId, $productId]
                );
                if (!$line) continue;
                $open = (int) $line->status === 2 ? 0.0 : ((float) $line->remaining_qty > 0 ? (float) $line->remaining_qty : (float) $line->quantity);
                $open = min((float) $line->quantity, $open + $qty);
                $remaining = $open >= (float) $line->quantity - 0.0000001 ? 0 : $open;
                DB::update("UPDATE user_sales_order_details SET status = 0, remaining_qty = ? WHERE id = ?", [$remaining, $line->id]);
            }

            $this->refreshOrderStatus($orderId, $dealerId);
        }
    }

    public function syncFulfillment(array $orderIds, ?string $invoiceId = null): void
    {
        foreach (array_unique(array_filter(array_map('strval', $orderIds))) as $orderId) {
            try {
                DB::transaction(fn () => $this->syncOrderFulfillment($orderId, $invoiceId));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    protected function syncOrderFulfillment(string $orderId, ?string $invoiceId): void
    {
        $order = DB::selectOne(
            "SELECT o.company_id, o.user_id, o.dealer_id, o.retailer_id, o.order_status, r.name AS retailer_name
               FROM user_sales_order o
               LEFT JOIN retailer r ON r.id = o.retailer_id
              WHERE o.order_id = ? LIMIT 1",
            [$orderId]
        );
        if (!$order || (int) $order->company_id !== 213) return;

        $key  = ['order_id' => $orderId, 'company_id' => 213];
        $now  = now();
        $head = [
            'user_id'              => (int) $order->user_id,
            'dealer_id'            => (int) $order->dealer_id,
            'retailer_id'          => (string) $order->retailer_id,
            'retailer_name'        => mb_substr((string) $order->retailer_name, 0, 50),
            'date'                 => $now->toDateString(),
            'time'                 => $now->toTimeString(),
            'server_date'          => $now,
            'created_by'           => '',
            'created_by_dealer_id' => (int) $order->dealer_id,
        ];

        $invoiced = collect(DB::select(
            "SELECT d.product_id, SUM(d.qty) AS qty, SUM(d.free_qty) AS free_qty, SUM(d.taxable_amt) AS value,
                    MAX(d.product_rate) AS rate, MAX(d.mfg_date) AS mfg_date
               FROM challan_order_details d
               JOIN challan_order c ON c.id = d.ch_id
              WHERE d.order_id = ? AND c.dispatch_status <> 3
              GROUP BY d.product_id",
            [$orderId]
        ))->keyBy(fn ($r) => (string) $r->product_id);
        $ordered = collect(DB::select(
            "SELECT d.product_id, SUM(d.quantity) AS quantity, MAX(p.name) AS name
               FROM user_sales_order_details d
               LEFT JOIN catalog_product p ON p.id = d.product_id
              WHERE d.order_id = ?
              GROUP BY d.product_id",
            [$orderId]
        ))->keyBy(fn ($r) => (string) $r->product_id);
        $existing = DB::table('fullfillment_order_details')->where($key)->pluck('id', 'product_id');

        $latest = DB::selectOne(
            "SELECT c.ch_no, DATE(c.ch_date) AS ch_date
               FROM challan_order_details d
               JOIN challan_order c ON c.id = d.ch_id
              WHERE d.order_id = ? AND c.dispatch_status <> 3
              ORDER BY c.date_added DESC, c.id DESC LIMIT 1",
            [$orderId]
        );
        if ($latest) {
            DB::table('fullfillment_order')->updateOrInsert($key, $this->existingColumns('fullfillment_order', $head + [
                'order_date'       => $latest->ch_date,
                'invoice_number'   => (string) $latest->ch_no,
                'invoice_date'     => $latest->ch_date,
                'date_of_supply'   => $latest->ch_date,
                'fullfilment_type' => 1,
            ]));
        }

        foreach ($invoiced->keys()->merge($existing->keys())->unique() as $productId) {
            $line   = $invoiced->get($productId);
            $values = [
                'product_fullfiment_qty'        => (int) round((float) ($line->qty ?? 0)),
                'product_fullfiment_scheme_qty' => (string) (int) round((float) ($line->free_qty ?? 0)),
                'product_value'                 => number_format((float) ($line->value ?? 0), 2, '.', ''),
                'updated_at'                    => $now,
            ];
            if ($existing->has($productId)) {
                DB::table('fullfillment_order_details')->where('id', $existing[$productId])->update($this->existingColumns('fullfillment_order_details', $values));
                continue;
            }
            DB::table('fullfillment_order_details')->insert($this->existingColumns('fullfillment_order_details', $key + $values + [
                'product_id'                      => $productId,
                'product_name'                    => mb_substr((string) ($ordered[$productId]->name ?? ''), 0, 60),
                'product_qty'                     => (int) round((float) ($ordered[$productId]->quantity ?? 0)),
                'product_rate'                    => (string) $line->rate,
                'mfg_date'                        => $line->mfg_date ?: null,
                'batch_no'                        => '',
                'product_fullfiment_scheme_cases' => '0',
                'created_at'                      => $now,
            ]));
        }

        DB::update(
            "UPDATE user_sales_order SET flag_fullfillment = ?, updated_at = NOW() WHERE order_id = ? AND company_id = 213",
            [(string) $order->order_status === '1' ? 2 : 1, $orderId]
        );

        if ($invoiceId === null) return;
        $lines = DB::select(
            "SELECT d.product_id, d.qty, d.taxable_amt, d.product_rate, d.batch_no, d.mfg_date, c.ch_no, DATE(c.ch_date) AS ch_date
               FROM challan_order_details d
               JOIN challan_order c ON c.id = d.ch_id
              WHERE d.ch_id = ? AND d.order_id = ?",
            [$invoiceId, $orderId]
        );
        if (!$lines || !$this->existingColumns('partial_fullfillment_order_logs', $key) || !$this->existingColumns('partial_fullfillment_order_details_logs', $key)) return;
        DB::table('partial_fullfillment_order_logs')->insert($this->existingColumns('partial_fullfillment_order_logs', $key + $head + [
            'order_date'     => $lines[0]->ch_date,
            'invoice_number' => (string) $lines[0]->ch_no,
            'invoice_date'   => $lines[0]->ch_date,
            'date_of_supply' => $lines[0]->ch_date,
            'image_name'     => '',
        ]));
        DB::table('partial_fullfillment_order_details_logs')->insert(array_map(fn ($l) => $this->existingColumns('partial_fullfillment_order_details_logs', $key + [
            'product_id'             => (string) $l->product_id,
            'product_name'           => mb_substr((string) ($ordered[(string) $l->product_id]->name ?? ''), 0, 60),
            'product_qty'            => (int) round((float) ($ordered[(string) $l->product_id]->quantity ?? 0)),
            'product_rate'           => (string) $l->product_rate,
            'product_value'          => (string) $l->taxable_amt,
            'product_fullfiment_qty' => (int) round((float) $l->qty),
            'mfg_date'               => $l->mfg_date ?: null,
            'batch_no'               => (string) $l->batch_no,
            'created_at'             => $now,
        ]), $lines));
    }

    protected function existingColumns(string $table, array $row): array
    {
        static $columns = [];
        $columns[$table] ??= array_flip(Schema::getColumnListing($table));
        return array_intersect_key($row, $columns[$table]);
    }

    protected function refreshOrderStatus(string $orderId, int $dealerId): void
    {
        $row = DB::selectOne(
            "SELECT SUM(status = 2) AS done, SUM(status <> 2 AND remaining_qty > 0) AS partial, COUNT(*) AS n
               FROM user_sales_order_details WHERE order_id = ?",
            [$orderId]
        );
        $status = (int) $row->done === (int) $row->n ? '1' : ((int) $row->done > 0 || (int) $row->partial > 0 ? '7' : '0');
        DB::update("UPDATE user_sales_order SET order_status = ? WHERE order_id = ? AND dealer_id = ?", [$status, $orderId, $dealerId]);
    }
}
