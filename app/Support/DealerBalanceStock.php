<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class DealerBalanceStock
{
    public const COMPANY_ID = 309;

    public static function replace(int $companyId, int $dealerId, int $productId, string $mfg, float $mrp, float $qty, float $nonSalable, bool $pcsMrp): void
    {
        $perCase = max((float) DB::table('catalog_product')->where('id', $productId)->value('quantity_per_case'), 1);
        $caseMrp = $pcsMrp ? $mrp * $perCase : $mrp;
        $pieceMrp = $pcsMrp ? $mrp : $mrp / $perCase;

        $row = DB::selectOne(
            "SELECT id FROM dealer_balance_stock
              WHERE dealer_id = ? AND product_id = ? AND mfg_date >= ? AND mfg_date < ?
              ORDER BY mfg_date = ? DESC, id DESC
              LIMIT 1
              FOR UPDATE",
            [$dealerId, $productId, ...self::month($mfg), $mfg]
        );

        $values = [
            'mrp'                  => round($caseMrp, 2),
            'pcs_mrp'              => round($pieceMrp, 2),
            'stock_qty'            => (int) $qty,
            'stock_case'           => '0',
            'cases'                => 0,
            'non_salable_quantity' => (int) $nonSalable,
            'server_date_time'     => now(),
            'last_updated_at'      => now(),
        ];

        if ($row) {
            DB::table('dealer_balance_stock')->where('id', $row->id)->update($values);
            return;
        }

        DB::table('dealer_balance_stock')->insert($values + [
            'company_id'       => $companyId,
            'order_id'         => 'OPEN' . $dealerId . $productId . str_replace('-', '', $mfg) . now()->format('His'),
            'dealer_id'        => $dealerId,
            'user_id'          => 0,
            'product_id'       => $productId,
            'mfg_date'         => $mfg,
            'submit_date_time' => now(),
        ]);
    }

    public static function reduce(int $dealerId, array $stockRows): void
    {
        foreach ($stockRows as $s) {
            if (empty($s->mfg)) continue;
            DB::update(
                "UPDATE dealer_balance_stock
                    SET stock_qty = stock_qty - LEAST(stock_qty, ?),
                        non_salable_quantity = GREATEST(COALESCE(non_salable_quantity, 0) - ?, 0),
                        server_date_time = NOW(),
                        last_updated_at = NOW()
                  WHERE dealer_id = ? AND product_id = ? AND mfg_date >= ? AND mfg_date < ?
                  ORDER BY mfg_date = ? DESC, id DESC
                  LIMIT 1",
                [max((int) $s->qty, 0), max((int) $s->nonsalable_damage, 0), $dealerId, (int) $s->product_id, ...self::month(substr((string) $s->mfg, 0, 10)), substr((string) $s->mfg, 0, 10)]
            );
        }
    }

    private static function month(string $date): array
    {
        $start = substr($date, 0, 7) . '-01';
        return [$start, date('Y-m-d', strtotime($start . ' +1 month'))];
    }
}
