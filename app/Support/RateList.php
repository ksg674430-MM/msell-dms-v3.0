<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RateList
{
    private function __construct(private int $companyId, private int $templateId, private int $stateId)
    {
    }

    public static function forDealer(int $dealerId, int $companyId): self
    {
        $dealer = DB::table('dealer')->where('id', $dealerId)->first(['state_id', 'csa_id', 'template_id']);
        $stateId = (int) ($dealer->state_id ?? 0) ?: (int) DB::table('csa')->where('c_id', $dealer->csa_id ?? 0)->value('state_id');

        return new self($companyId, (int) ($dealer->template_id ?? 0), $stateId);
    }

    public function row(int $productId): ?object
    {
        return $this->rows([$productId])->get($productId);
    }

    public function rows(array $productIds): Collection
    {
        $found = collect();
        if ($this->templateId > 0) {
            $found = $this->pick($this->query('product_rate_list_template', $productIds)->where('prl.template_type', $this->templateId));
        }
        if ($this->stateId > 0) {
            $found = $found->union($this->pick($this->query('product_rate_list', $productIds)->where('prl.state_id', $this->stateId)->whereNotIn('prl.product_id', $found->keys())));
        }

        return $found->union($this->pick($this->query('product_rate_list', $productIds)->whereNotIn('prl.product_id', $found->keys())));
    }

    public function invoiceRates(array $gstByProduct, string $roleName, string $qtyType): array
    {
        $column = $this->invoiceColumn($roleName, $qtyType);
        $rows = $this->rows(array_keys($gstByProduct));
        $rates = [];
        foreach ($gstByProduct as $productId => $gst) {
            $rate = (float) ($rows->get($productId)->{$column} ?? 0);
            if (in_array($this->companyId, [213, 215], true) && $gst > 0) {
                $beforeGst = round($rate - ($rate * (100 / (100 + $gst))), 3);
                $rate = round($rate - $beforeGst, 2);
            }
            $rates[$productId] = $rate;
        }

        return $rates;
    }

    public static function claimRates(object $user, array $productIds): array
    {
        $companyId = (int) $user->company_id;
        $roleName = (string) $user->rolename;
        if ($companyId !== 213 || $roleName !== 'DISTRIBUTOR' || !$productIds) {
            return [];
        }
        $gst = DB::table('catalog_product')->whereIn('id', $productIds)->pluck('gst_percent', 'id')->map(fn ($g) => (float) $g)->all();

        return self::forDealer((int) $user->dealer_id, $companyId)->invoiceRates($gst, $roleName, (string) ($user->quantity_type ?? '1'));
    }

    private function invoiceColumn(string $roleName, string $qtyType): string
    {
        $pcs = $qtyType === '0';

        if ($this->companyId === 40 || $this->companyId === 215) {
            if ($roleName === 'DISTRIBUTOR') return 'retailer_pcs_rate';
            if ($roleName === 'DEPO') return 'dealer_rate';
            return 'ss_pcs_rate';
        }

        if (!in_array($this->companyId, [206, 243, 213], true)) {
            return 'retailer_pcs_rate';
        }

        if ($roleName === 'DISTRIBUTOR') {
            return $pcs ? 'retailer_pcs_rate' : 'retailer_rate';
        }
        if ($roleName === 'DEPO') {
            return $pcs ? 'dealer_pcs_rate' : 'dealer_rate';
        }
        return $pcs ? 'ss_pcs_rate' : 'ss_case_rate';
    }

    private function query(string $table, array $productIds)
    {
        $query = DB::table("{$table} as prl")
            ->join('catalog_product as cp', 'cp.id', '=', 'prl.product_id')
            ->where('cp.company_id', $this->companyId)
            ->whereIn('prl.product_id', $productIds)
            ->select('prl.*');

        if (Schema::hasColumn($table, 'status') && Schema::hasColumn($table, 'id')) {
            $query->orderByRaw('prl.status = 1 DESC, prl.id DESC');
        }

        return $query;
    }

    private function pick($query): Collection
    {
        return $query->get()->unique('product_id')->keyBy('product_id');
    }
}
