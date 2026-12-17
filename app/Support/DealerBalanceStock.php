<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class DealerBalanceStock
{
    public const COMPANY_ID = 309;

    public static function replace(int $companyId, int $dealerId, int $productId, string $mfg, float $mrp, float $qty, float $nonSalable, bool $pcsMrp): void
    {
        $perCase = self::perCase($productId);
        $caseMrp = $pcsMrp ? $mrp * $perCase : $mrp;
        $pieceMrp = $pcsMrp ? $mrp : $mrp / $perCase;
        [$cases, $pcs] = self::split((int) round($qty * $perCase), $perCase);
        $row = DB::selectOne("SELECT id FROM dealer_balance_stock WHERE dealer_id = ? AND product_id = ? AND mfg_date >= ? AND mfg_date < ? ORDER BY mfg_date = ? DESC, id DESC LIMIT 1 FOR UPDATE", [$dealerId, $productId, ...self::month($mfg), $mfg]);
        $values = [
            'user_id' => $dealerId,
            'mrp' => round($caseMrp, 2),
            'pcs_mrp' => round($pieceMrp, 2),
            'cases' => $cases,
            'stock_case' => (string) $cases,
            'stock_qty' => $pcs,
            'non_salable_quantity' => (int) $nonSalable,
            'server_date_time' => now(),
            'last_updated_at' => now(),
            'last_updated_by' => $dealerId,
        ];
        if ($row) {
            DB::table('dealer_balance_stock')->where('id', $row->id)->update($values);
            return;
        }
        DB::table('dealer_balance_stock')->insert($values + [
            'company_id' => $companyId,
            'order_id' => now()->format('YmdHis') . $dealerId . $dealerId,
            'dealer_id' => $dealerId,
            'product_id' => $productId,
            'mfg_date' => $mfg,
            'submit_date_time' => now(),
        ]);
    }

    public static function reduce(int $dealerId, array $stockRows): void
    {
        foreach ($stockRows as $s) {
            if (empty($s->mfg)) {
                continue;
            }
            $mfg = substr((string) $s->mfg, 0, 10);
            $productId = (int) $s->product_id;
            $row = DB::selectOne("SELECT id, cases, stock_qty, non_salable_quantity FROM dealer_balance_stock WHERE dealer_id = ? AND product_id = ? AND mfg_date >= ? AND mfg_date < ? ORDER BY mfg_date = ? DESC, id DESC LIMIT 1 FOR UPDATE", [$dealerId, $productId, ...self::month($mfg), $mfg]);
            if (!$row) {
                continue;
            }
            $perCase = self::perCase($productId);
            $left = max((int) $row->cases * $perCase + (int) $row->stock_qty - (int) round(max((float) $s->qty, 0) * $perCase), 0);
            [$cases, $pcs] = self::split($left, $perCase);
            DB::table('dealer_balance_stock')->where('id', $row->id)->update([
                'cases' => $cases,
                'stock_case' => (string) $cases,
                'stock_qty' => $pcs,
                'non_salable_quantity' => max((int) $row->non_salable_quantity - max((int) $s->nonsalable_damage, 0), 0),
                'server_date_time' => now(),
                'last_updated_at' => now(),
                'last_updated_by' => $dealerId,
            ]);
        }
    }

    public static function split(int $pieces, int $perCase): array
    {
        return [intdiv($pieces, $perCase), $pieces % $perCase];
    }

    private static function perCase(int $productId): int
    {
        return max((int) DB::table('catalog_product')->where('id', $productId)->value('quantity_per_case'), 1);
    }

    private static function month(string $date): array
    {
        $start = substr($date, 0, 7) . '-01';
        return [$start, date('Y-m-d', strtotime($start . ' +1 month'))];
    }
}
