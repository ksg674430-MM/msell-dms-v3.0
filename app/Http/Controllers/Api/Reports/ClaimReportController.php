<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Reports\Concerns\ReportFilterTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ClaimReportController extends Controller
{
    use ReportFilterTrait;

    public function display(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $docs = array_map(fn ($i) => "claim.doc_$i", range(1, 17));

        $rows = DB::table('dms_retailer_images_amount_claim as claim')
            ->join('challan_order as co', 'claim.order_id', '=', 'co.id')
            ->join('dealer as d', 'claim.dealer_id', '=', 'd.id')
            ->leftJoin('retailer as r', 'claim.retailer_id', '=', 'r.id')
            ->leftJoin('_retailer_outlet_category as roc', 'r.class', '=', 'roc.id')
            ->leftJoin('person as p', 'co.ch_user_id', '=', 'p.id')
            ->leftJoin('location_6 as l6', 'd.town_id', '=', 'l6.id')
            ->leftJoin('_dealer_ownership_type as ot', 'd.ownership_type_id', '=', 'ot.id')
            ->where('claim.company_id', $company)
            ->where('claim.dealer_id', $dealer)
            ->where('claim.date_time', '>=', $from)
            ->where('claim.date_time', '<', Carbon::parse($to)->addDay()->toDateString())
            ->orderByDesc('claim.date_time')
            ->select(array_merge([
                'claim.id', 'claim.date_time as submission_date', 'claim.contract_date', 'claim.start_date', 'claim.display_period', 'claim.claim_amount',
                'co.id as ch_id', 'co.ch_no as invoice_no', 'co.ch_date as invoice_date', 'co.amount as invoice_amount',
                'd.name as dealer_name', 'l6.name as town_name',
                'r.name as retailer_name', 'roc.outlet_category as retailer_category',
                DB::raw("CONCAT_WS(' ', p.first_name, p.middle_name, p.last_name) as tsm_name"),
                DB::raw("(ot.ownership_type = 'MT' OR ot.ownership_type LIKE '%Modern Trade%') as is_mt"),
            ], $docs))
            ->get();

        foreach ($rows as $row) {
            foreach ($this->groups($row) as $key => $cols) {
                $row->$key = $this->urls($row, $cols);
            }
            foreach (range(1, 17) as $i) {
                unset($row->{"doc_$i"});
            }
        }

        return $this->ok($rows);
    }

    public function download(Request $request, int $id)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $type = (string) $request->query('type');

        $row = DB::table('dms_retailer_images_amount_claim as claim')
            ->join('dealer as d', 'claim.dealer_id', '=', 'd.id')
            ->leftJoin('_dealer_ownership_type as ot', 'd.ownership_type_id', '=', 'ot.id')
            ->where('claim.id', $id)
            ->where('claim.company_id', $company)
            ->where('claim.dealer_id', $dealer)
            ->select(array_merge(
                ['claim.date_time as submission_date', DB::raw("(ot.ownership_type = 'MT' OR ot.ownership_type LIKE '%Modern Trade%') as is_mt")],
                array_map(fn ($i) => "claim.doc_$i", range(1, 17))
            ))
            ->first();
        if (!$row) {
            return response()->json(['message' => 'Claim not found.'], 404);
        }
        $groups = $this->groups($row);
        if (!isset($groups[$type])) {
            return response()->json(['message' => 'Invalid image type.'], 422);
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'claim');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $added = 0;
        foreach ($this->urls($row, $groups[$type]) as $url) {
            $name = basename((string) parse_url($url, PHP_URL_PATH));
            $local = public_path('myupload/claim/' . $name);
            if (str_starts_with($url, url('myupload/claim/')) && is_file($local)) {
                $zip->addFile($local, ++$added . '_' . $name);
            } elseif (preg_match('#^https?://#i', $url)) {
                try {
                    $res = Http::timeout(30)->get($url);
                    if ($res->successful() && $res->body() !== '') $zip->addFromString(++$added . '_' . $name, $res->body());
                } catch (\Throwable) {
                }
            }
        }
        $zip->close();
        if (!$added) {
            @unlink($zipPath);
            return response()->json(['message' => 'No images found.'], 404);
        }

        return response()->download($zipPath, "claim_{$id}_{$type}.zip")->deleteFileAfterSend();
    }

    private function groups(object $row): array
    {
        $none = ['dn_db_rasna' => [], 'visibility_approval' => [], 'visibility_verification' => [], 'claim_letter' => []];
        $mt = (bool) $row->is_mt;
        if (str_contains(implode(',', array_map(fn ($i) => (string) $row->{"doc_$i"}, range(1, 8))), '/myuploads/dgr_claims/')) {
            return $mt
                ? ['contract_form' => [], 'shop_display' => [2], 'other_images' => [3, 4, 5], 'dn_db_rasna' => [6], 'visibility_approval' => [7], 'visibility_verification' => [8], 'claim_letter' => [1]]
                : ['contract_form' => [1], 'shop_display' => [2], 'other_images' => [3, 4]] + $none;
        }
        $oldLayout = (string) $row->submission_date < '2026-12-18 12:37:00'
            || ($mt && array_filter([5, 11, 12, 13, 14, 15, 16, 17], fn ($i) => trim((string) $row->{"doc_$i"}) !== ''));
        if ($oldLayout) {
            return ['contract_form' => [1], 'shop_display' => range(2, 15), 'other_images' => [16, 17]] + $none;
        }
        return $mt
            ? ['contract_form' => [1], 'shop_display' => [2], 'other_images' => [3, 4, 10], 'dn_db_rasna' => [6], 'visibility_approval' => [7], 'visibility_verification' => [8], 'claim_letter' => [9]]
            : ['contract_form' => [1], 'shop_display' => range(2, 14), 'other_images' => [16, 17, 15]] + $none;
    }

    private function urls(object $row, array $cols): array
    {
        $urls = [];
        foreach ($cols as $i) {
            foreach (explode(',', (string) $row->{"doc_$i"}) as $url) {
                if (($url = trim($url)) === '') continue;
                $urls[] = str_contains($url, '/') ? $url : url('myupload/claim/' . $url);
            }
        }
        return $urls;
    }
}
