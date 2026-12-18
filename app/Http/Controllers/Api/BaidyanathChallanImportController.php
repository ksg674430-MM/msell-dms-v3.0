<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class BaidyanathChallanImportController extends Controller
{
    private const COMPANY = 405;

    private array $retailers = [];

    public function __invoke(Request $request): JsonResponse
    {
        if ((int) $request->user()->company_id !== self::COMPANY) {
            return response()->json(['status' => false, 'message' => 'This is only for Baidyanath logins.'], 403);
        }
        $url = (string) config('services.baidyanath_migration.url');
        $key = (string) config('services.baidyanath_migration.key');
        if ($url === '' || $key === '') {
            return response()->json(['status' => false, 'message' => 'Old DMS link is not set up on the server.'], 500);
        }

        set_time_limit(0);
        ignore_user_abort(true);

        $dealers = DB::table('dealer')->where('company_id', self::COMPANY)->whereNotIn('dealer_code', ['', '0'])
            ->orderByRaw('dealer_status = 1')->orderBy('id')->pluck('id', 'dealer_code')->all();
        $products = DB::table('catalog_product')->where('company_id', self::COMPANY)->where('itemcode', '<>', '')
            ->orderBy('id')->pluck('id', 'itemcode')->all();
        $headCols = array_flip(Schema::getColumnListing('challan_order'));
        $lineCols = array_flip(Schema::getColumnListing('challan_order_details'));

        $stats = ['imported' => 0, 'already_imported' => 0, 'no_distributor' => 0, 'missing_product' => 0, 'retailer_not_found' => 0, 'failed' => 0];
        $failed = [];
        $missingDealers = [];
        $missingProducts = [];
        $after = (int) $request->input('after_id', 0);
        $dry = $request->boolean('dry_run');

        do {
            $res = Http::timeout(300)->withHeaders(['X-Migration-Key' => $key])
                ->get($url, ['format' => 'json', 'limit' => 1000, 'after_id' => $after]);
            if (!$res->successful() || !$res->json('status')) {
                return response()->json([
                    'status'   => false,
                    'message'  => 'Old DMS stopped answering: ' . ($res->json('message') ?? 'HTTP ' . $res->status()) . '. Call again with after_id to resume.',
                    'after_id' => $after,
                    'stats'    => $stats,
                ], 502);
            }

            $items = [];
            foreach ((array) $res->json('items') as $it) {
                $items[(string) $it['ch_id']][] = $it;
            }

            foreach ((array) $res->json('challans') as $c) {
                $code = trim((string) $c['dealer_code']);
                $dealerId = $dealers[$code] ?? null;
                if (!$dealerId) {
                    $stats['no_distributor']++;
                    $missingDealers[$code] = true;
                    continue;
                }
                if (DB::table('challan_order')->where('ch_dealer_id', $dealerId)->where('ch_no', $c['ch_no'])->where('ch_date', $c['ch_date'])->exists()) {
                    $stats['already_imported']++;
                    continue;
                }

                $lines = [];
                foreach ($items[(string) $c['id']] ?? [] as $it) {
                    $productId = $products[trim((string) $it['itemcode'])] ?? null;
                    if (!$productId) {
                        $missingProducts[(string) $it['itemcode']] = (string) $it['product_name'];
                        $lines = null;
                        break;
                    }
                    $line = array_intersect_key(array_merge($it, ['product_id' => $productId, 'user_id' => 0, 'order_id' => '']), $lineCols);
                    unset($line['id']);
                    $lines[] = $line;
                }
                if ($lines === null) {
                    $stats['missing_product']++;
                    continue;
                }

                $retailerId = $this->retailerId($dealerId, $c);
                if (!$retailerId && !empty($c['ch_retailer_id'])) {
                    $stats['retailer_not_found']++;
                }

                $head = array_intersect_key(array_merge($c, [
                    'ch_dealer_id'   => $dealerId,
                    'ch_retailer_id' => $retailerId,
                    'ch_user_id'     => 0,
                    'ch_created_by'  => 0,
                    'company_id'     => self::COMPANY,
                ]), $headCols);
                unset($head['auto']);
                $head['id'] = $this->freeId((string) $c['id'], $dealerId, (string) (($c['date_added'] ?? '') ?: $c['ch_date']));

                if ($dry) {
                    $stats['imported']++;
                    continue;
                }

                try {
                    DB::transaction(function () use ($head, $lines) {
                        DB::table('challan_order')->insert($head);
                        foreach (array_chunk(array_map(fn ($l) => ['ch_id' => $head['id']] + $l, $lines), 500) as $chunk) {
                            DB::table('challan_order_details')->insert($chunk);
                        }
                    });
                    $stats['imported']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    if (count($failed) < 20) {
                        $failed[] = "{$code} / {$c['ch_no']}: " . $e->getMessage();
                    }
                }
            }

            $after = (int) $res->json('next_after_id');
        } while ($after);

        return response()->json([
            'status'                  => true,
            'message'                 => $dry ? "Dry run: {$stats['imported']} challans would be imported. Nothing was saved." : "{$stats['imported']} challans imported from the old DMS.",
            'dry_run'                 => $dry,
            'stats'                   => $stats,
            'distributors_not_found'  => array_keys($missingDealers),
            'products_not_found'      => $missingProducts,
            'failed_challans'         => $failed,
        ]);
    }

    private function retailerId(int $dealerId, array $c): int
    {
        if (empty($c['ch_retailer_id'])) {
            return 0;
        }
        if (!isset($this->retailers[$dealerId])) {
            $map = [];
            foreach (DB::table('retailer')->where('dealer_id', $dealerId)->get(['id', 'retailer_code', 'name', 'landline']) as $r) {
                if (trim((string) $r->retailer_code) !== '') {
                    $map['c:' . trim((string) $r->retailer_code)] = (int) $r->id;
                }
                $map['n:' . strtolower(trim((string) $r->name)) . '|' . trim((string) $r->landline)] = (int) $r->id;
            }
            $this->retailers[$dealerId] = $map;
        }
        $map = $this->retailers[$dealerId];
        $code = trim((string) ($c['retailer_code'] ?? ''));
        return ($code !== '' ? $map['c:' . $code] ?? null : null)
            ?? $map['n:' . strtolower(trim((string) $c['retailer_name'])) . '|' . trim((string) $c['retailer_phone'])]
            ?? 0;
    }

    private function freeId(string $oldId, int $dealerId, string $date): string
    {
        if ($oldId !== '' && !DB::table('challan_order')->where('id', $oldId)->exists()) {
            return $oldId;
        }
        $base = (int) ($dealerId . date('ymdHis', strtotime($date) ?: time()));
        for ($i = 0; DB::table('challan_order')->where('id', $base + $i)->exists(); $i++);
        return (string) ($base + $i);
    }
}
