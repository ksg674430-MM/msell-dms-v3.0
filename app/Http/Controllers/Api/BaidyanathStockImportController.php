<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class BaidyanathStockImportController extends Controller
{
    private const COMPANY = 405;

    public function __invoke(Request $request, StockService $stock): JsonResponse
    {
        if ((int) $request->user()->company_id !== self::COMPANY) {
            return response()->json(['status' => false, 'message' => 'This is only for Baidyanath logins.'], 403);
        }
        $url = preg_replace('#/challans/?$#', '/stock', (string) config('services.baidyanath_migration.url'));
        $key = (string) config('services.baidyanath_migration.key');
        if ($key === '' || !str_ends_with($url, '/stock')) {
            return response()->json(['status' => false, 'message' => 'Old DMS link is not set up on the server.'], 500);
        }

        set_time_limit(0);
        ignore_user_abort(true);

        $dealers = $this->newDealers();
        $products = $this->newProducts();
        $cols = array_flip(Schema::getColumnListing('stock'));
        $dry = $request->boolean('dry_run');
        $codes = $request->input('dealer_code', []);
        $codes = is_array($codes) ? $codes : explode(',', (string) $codes);
        $codes = array_values(array_filter(array_map(fn ($c) => trim((string) $c), $codes), fn ($c) => $c !== ''));
        $after = (int) $request->input('after_id', 0);
        $fullRun = !$codes && $after === 0;
        $seen = [];

        $imported = [];
        $skipped = [];
        $totals = ['distributors' => 0, 'rows' => 0, 'qty' => 0.0, 'nonsalable_qty' => 0.0];

        do {
            $res = Http::timeout(300)->withHeaders(['X-Migration-Key' => $key])
                ->get($url, ['format' => 'json', 'limit' => 50, 'after_id' => $after, 'dealer_code' => $codes]);
            if (!$res->successful() || !$res->json('status')) {
                return response()->json([
                    'status'   => false,
                    'message'  => 'Old DMS stopped answering: ' . ($res->json('message') ?? 'HTTP ' . $res->status()) . '. Call again with after_id to resume.',
                    'after_id' => $after,
                    'totals'   => $totals,
                    'synced'   => $imported,
                    'skipped'  => $skipped,
                ], 502);
            }

            $oldCodeCount = array_change_key_case(array_map('intval', (array) $res->json('dealer_code_counts')), CASE_UPPER);
            $oldItemCount = array_change_key_case(array_map('intval', (array) $res->json('itemcode_counts')), CASE_UPPER);
            $byDealer = [];
            foreach ((array) $res->json('rows') as $r) {
                $byDealer[(int) $r['dealer_id']][] = $r;
            }

            foreach ((array) $res->json('dealers') as $d) {
                $code = trim((string) $d['dealer_code']);
                $rows = $byDealer[(int) $d['id']] ?? [];
                $seen[strtoupper($code)] = true;
                $entry = ['dealer_code' => $code, 'name' => $d['name'], 'old_dealer_id' => (int) $d['id']];
                $problems = [];

                if ($code === '' || $code === '0') {
                    $problems[] = 'Distributor code is blank in the old DMS.';
                } elseif (($oldCodeCount[strtoupper($code)] ?? 0) > 1) {
                    $problems[] = 'Code is used by ' . $oldCodeCount[strtoupper($code)] . ' distributors in the old DMS.';
                }
                if (count($rows) !== (int) $d['row_count']) {
                    $problems[] = 'Old DMS sent ' . count($rows) . ' of ' . $d['row_count'] . ' stock rows.';
                }

                $dealerId = 0;
                if ($code !== '' && $code !== '0') {
                    $match = $dealers[strtoupper($code)] ?? [];
                    if (count($match) === 1) {
                        $dealerId = $match[0];
                    } else {
                        $problems[] = $match ? 'Code matches ' . count($match) . ' distributors in the new DMS.' : 'Distributor not found in the new DMS.';
                    }
                }
                $lines = [];
                $seen = [];
                foreach ($rows as $r) {
                    $item = trim((string) $r['itemcode']);
                    $label = ($item !== '' ? $item : 'old product ' . $r['product_id']) . ' ' . ($r['product_name'] ?? '') . ' batch ' . $r['batch_no'];
                    $match = $products[strtoupper($item)] ?? [];
                    if ($item === '') {
                        $problems[] = "Item code missing in the old DMS: {$label}";
                        continue;
                    }
                    if (($oldItemCount[strtoupper($item)] ?? 0) > 1) {
                        $problems[] = "Item code used by {$oldItemCount[strtoupper($item)]} products in the old DMS: {$label}";
                        continue;
                    }
                    if (count($match) !== 1) {
                        $problems[] = ($match ? 'Item code matches ' . count($match) . ' products in the new DMS: ' : 'Product not found in the new DMS: ') . $label;
                        continue;
                    }
                    if ((float) $r['qty'] < 0 || (float) $r['nonsalable_damage'] < 0) {
                        $problems[] = "Negative stock (qty {$r['qty']}, non-salable {$r['nonsalable_damage']}): {$label}";
                        continue;
                    }

                    $line = array_intersect_key($r, $cols);
                    unset($line['id']);
                    $line = array_merge($line, [
                        'product_id' => $match[0],
                        'dealer_id'  => $dealerId,
                        'person_id'  => 0,
                        'csa_id'     => 0,
                        'company_id' => self::COMPANY,
                    ]);
                    $k = StockService::snapshotKey($line);
                    if (isset($seen[$k])) {
                        $problems[] = "Same product, batch, MRP and mfg appears twice: {$label}";
                        continue;
                    }
                    $seen[$k] = true;
                    $lines[] = $line;
                }

                if ($problems) {
                    $skipped[] = $entry + ['reasons' => array_slice($problems, 0, 50), 'reason_count' => count($problems)];
                    continue;
                }

                $qty = round(array_sum(array_map(fn ($l) => (float) $l['qty'], $lines)), 3);
                $non = round(array_sum(array_map(fn ($l) => (float) $l['nonsalable_damage'], $lines)), 3);
                $at = now();
                DB::beginTransaction();
                try {
                    $last = DB::table('baidyanath_stock_sync')->where('dealer_id', $dealerId)->lockForUpdate()->first();
                    $diff = $stock->syncSnapshot($dealerId, $lines, $at->copy()->subSecond()->format('Y-m-d H:i:s'), $last);
                    DB::table('baidyanath_stock_sync')->updateOrInsert(['dealer_id' => $dealerId], [
                        'old_dealer_id' => (int) $d['id'],
                        'rows'          => count($lines),
                        'qty'           => $qty,
                        'synced_at'     => $at->format('Y-m-d H:i:s'),
                    ]);
                    $dry ? DB::rollBack() : DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                    $skipped[] = $entry + ['reasons' => ['Not synced, nothing saved: ' . $e->getMessage()], 'reason_count' => 1];
                    continue;
                }

                $imported[] = $entry + ['dealer_id' => $dealerId, 'rows' => count($lines), 'qty' => $qty, 'nonsalable_qty' => $non, 'first_sync' => $last === null] + $diff;
                $totals['distributors']++;
                $totals['rows'] += count($lines);
                $totals['qty'] = round($totals['qty'] + $qty, 3);
                $totals['nonsalable_qty'] = round($totals['nonsalable_qty'] + $non, 3);
            }

            $after = (int) $res->json('next_after_id');
        } while ($after);

        $missing = array_values(array_filter($codes, fn ($c) => !isset($seen[strtoupper($c)])));
        if ($fullRun) {
            foreach (DB::table('baidyanath_stock_sync as b')->join('dealer as d', 'd.id', '=', 'b.dealer_id')->get(['d.dealer_code']) as $r) {
                if (!isset($seen[strtoupper(trim((string) $r->dealer_code))])) {
                    $missing[] = trim((string) $r->dealer_code);
                }
            }
        }

        return response()->json([
            'status'   => true,
            'message'  => $dry
                ? "Dry run: stock of {$totals['distributors']} distributors ({$totals['rows']} rows) would be synced, " . count($skipped) . ' skipped. Nothing was saved.'
                : "Stock of {$totals['distributors']} distributors ({$totals['rows']} rows) synced, " . count($skipped) . ' skipped.',
            'dry_run'  => $dry,
            'totals'   => $totals,
            'synced'   => $imported,
            'skipped'  => $skipped,
            'no_stock_in_old_dms' => array_values(array_unique($missing)),
        ]);
    }

    private function newDealers(): array
    {
        $all = [];
        foreach (DB::table('dealer')->where('company_id', self::COMPANY)->whereNotIn('dealer_code', ['', '0'])->get(['id', 'dealer_code', 'dealer_status']) as $d) {
            $all[strtoupper(trim((string) $d->dealer_code))][(int) $d->dealer_status === 1 ? 'active' : 'other'][] = (int) $d->id;
        }
        return array_map(fn ($g) => $g['active'] ?? $g['other'], $all);
    }

    private function newProducts(): array
    {
        $map = [];
        foreach (DB::table('catalog_product')->where('company_id', self::COMPANY)->where('itemcode', '<>', '')->get(['id', 'itemcode']) as $p) {
            $map[strtoupper(trim((string) $p->itemcode))][] = (int) $p->id;
        }
        return $map;
    }
}
