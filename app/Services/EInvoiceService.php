<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class EInvoiceService
{
    private const GSTIN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    public function generate(object $challan, string $gstin, string $username, string $password, int $companyId, int $dealerId): array
    {
        $lock = Cache::lock('irn:' . $challan->id, 60);
        if (!$lock->get()) {
            return ['status' => false, 'message' => 'IRN generation is already in progress for this invoice.'];
        }

        try {
            if ($done = $this->existing((string) $challan->id)) {
                return ['status' => true, 'message' => 'IRN is already generated for this invoice.', 'data' => $done];
            }

            $payload = $this->payload($challan, $gstin);
            if (is_string($payload)) {
                return ['status' => false, 'message' => $payload];
            }

            try {
                $token = $this->token();
            } catch (ConnectionException $e) {
                report($e);
                $token = null;
            }
            if ($token === null) {
                return ['status' => false, 'message' => 'Could not connect to the e-invoice service. Please try again later.'];
            }

            $headers = ['user_name' => $username, 'password' => $password, 'gstin' => $gstin, 'requestid' => hrtime(true) . substr(md5((string) $challan->id), 0, 7), 'Authorization' => 'Bearer ' . $token];
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            try {
                $response = Http::withHeaders($headers)->timeout(60)->withBody($body, 'application/json')->post($this->url('/enriched/ei/api/invoice'));
            } catch (ConnectionException $e) {
                report($e);
                return ['status' => false, 'message' => 'The e-invoice service did not respond. Please try again; an IRN already created will be picked up.'];
            }
            $res = $response->json() ?? [];

            if (!empty($res['error'])) {
                Cache::forget('adaequare_token');
            }

            if (($res['success'] ?? false) === true) {
                $r = $res['result'];
                $irn = ['irn' => $r['Irn'], 'ackno' => (string) $r['AckNo'], 'ackdate' => (string) $r['AckDt'], 'qr_text' => $r['SignedQRCode'] ?? null];
            } elseif (str_contains((string) ($res['message'] ?? ''), 'Duplicate') && !empty($res['result'][0]['Desc']['Irn'])) {
                $desc = $res['result'][0]['Desc'];
                $irn = ['irn' => $desc['Irn'], 'ackno' => (string) ($desc['AckNo'] ?? ''), 'ackdate' => (string) ($desc['AckDt'] ?? ''), 'qr_text' => $this->qrByIrn($headers, $desc['Irn'])];
            } else {
                $this->log($companyId, (string) $challan->id, $dealerId, 0, $body, $response->body(), []);
                return ['status' => false, 'message' => 'IRN not generated: ' . $this->errorText($res)];
            }

            $this->log($companyId, (string) $challan->id, $dealerId, 1, $body, $response->body(), $irn);
            return ['status' => true, 'message' => 'IRN generated successfully.', 'data' => ['irn' => $irn['irn'], 'ackno' => $irn['ackno'], 'ackdate' => $irn['ackdate']]];
        } finally {
            $lock->release();
        }
    }

    public function payload(object $challan, string $sellerGstin): array|string
    {
        $seller = DB::table('dealer as d')->leftJoin('location_5 as l5', 'l5.id', '=', 'd.town_id')
            ->where('d.id', $challan->ch_dealer_id)->first(['d.name', 'd.address', 'd.pin_no', 'd.landline', 'd.other_numbers', 'd.email', 'l5.name as town']);
        $buyer = (int) $challan->ch_created_for_dealer_id > 0
            ? DB::table('dealer as b')->leftJoin('location_5 as l5', 'l5.id', '=', 'b.town_id')->where('b.id', $challan->ch_created_for_dealer_id)
                ->first(['b.name', 'b.address', 'b.pin_no', 'b.landline', 'b.other_numbers', 'b.email', 'b.tin_no', 'l5.name as town'])
            : DB::table('retailer as b')->leftJoin('location_7 as l7', 'l7.id', '=', 'b.location_id')->where('b.id', $challan->ch_retailer_id)
                ->first(['b.name', 'b.address', 'b.pin_no', 'b.landline', 'b.other_numbers', 'b.email', 'b.tin_no', 'l7.name as town']);

        if (!$seller || !$buyer) return 'Seller or buyer details not found for this invoice.';
        $buyerGstin = strtoupper(trim((string) $buyer->tin_no));
        if (!preg_match(self::GSTIN, $buyerGstin)) return 'IRN is only for B2B invoices. Add a valid GSTIN for ' . $buyer->name . ' first.';
        if (!preg_match('/^[1-9][0-9]{5}$/', trim((string) $buyer->pin_no))) return 'Add a valid 6-digit PIN code for ' . $buyer->name . ' first.';
        if (!preg_match('/^[1-9][0-9]{5}$/', trim((string) $seller->pin_no))) return 'Add a valid 6-digit PIN code in your profile first.';
        if (!preg_match('/^[A-Za-z1-9][A-Za-z0-9\/-]{0,15}$/', (string) $challan->ch_no)) return 'Invoice number ' . $challan->ch_no . ' is not valid for e-invoice (max 16 letters, digits, / or -).';

        $sellerState = substr($sellerGstin, 0, 2);
        $buyerState = substr($buyerGstin, 0, 2);
        $same = $sellerState === $buyerState;

        $lines = DB::table('challan_order_details as cod')->leftJoin('catalog_product as cp', 'cp.id', '=', 'cod.product_id')
            ->where('cod.ch_id', $challan->id)->orderBy('cod.id')
            ->get(['cod.qty', 'cod.free_qty', 'cod.product_rate', 'cod.tax', 'cod.taxable_amt', 'cod.hsn_code as line_hsn', 'cp.hsn_code', 'cp.name']);

        $items = [];
        $sum = ['ass' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0, 'total' => 0.0];
        foreach ($lines as $i => $l) {
            $qty = (float) $l->qty;
            $free = (float) $l->free_qty;
            if ($qty <= 0 && $free <= 0) continue;
            $hsn = trim((string) ($l->hsn_code ?: $l->line_hsn));
            if (!preg_match('/^[0-9]{4,8}$/', $hsn)) return 'HSN code is missing or invalid for ' . $l->name . '.';

            $rate = (float) $l->tax;
            $gross = round((float) $l->taxable_amt, 2);
            $ass = round($gross / (1 + $rate / 100), 2);
            $gst = round($gross - $ass, 2);
            $unit = round((float) $l->product_rate, 2);
            $tot = round($qty * $unit, 2);
            if ($tot < $ass) {
                $tot = $ass;
                $unit = $qty > 0 ? round($ass / $qty, 2) : $unit;
            }
            $cgst = $same ? round($gst / 2, 2) : 0.0;
            $sgst = $same ? round($gst - $cgst, 2) : 0.0;
            $igst = $same ? 0.0 : $gst;

            $items[] = [
                'SlNo' => (string) ($i + 1), 'PrdDesc' => mb_substr((string) $l->name, 0, 300), 'IsServc' => 'N', 'HsnCd' => $hsn,
                'Qty' => $qty, 'FreeQty' => $free, 'Unit' => 'PCS', 'UnitPrice' => $unit, 'TotAmt' => $tot,
                'Discount' => round($tot - $ass, 2), 'PreTaxVal' => 0, 'AssAmt' => $ass, 'GstRt' => $rate,
                'IgstAmt' => $igst, 'CgstAmt' => $cgst, 'SgstAmt' => $sgst,
                'CesRt' => 0, 'CesAmt' => 0, 'CesNonAdvlAmt' => 0, 'StateCesRt' => 0, 'StateCesAmt' => 0, 'StateCesNonAdvlAmt' => 0,
                'OthChrg' => 0, 'TotItemVal' => $gross,
            ];
            $sum['ass'] += $ass;
            $sum['cgst'] += $cgst;
            $sum['sgst'] += $sgst;
            $sum['igst'] += $igst;
            $sum['total'] += $gross;
        }
        if (!$items) return 'This invoice has no billable items.';

        $discount = round((float) $challan->discount_amt, 2);
        $expected = round($sum['total'] - $discount, 2);
        if (abs((float) $challan->amount - $expected) >= 1) return 'Invoice total does not match its items. Edit and re-save the invoice, then generate IRN.';
        $final = round((float) $challan->amount_round > 0 ? (float) $challan->amount_round : (float) $challan->amount);

        $party = fn (object $p, string $gstin, string $state) => [
            'Gstin' => $gstin,
            'LglNm' => mb_substr((string) $p->name, 0, 100),
            'TrdNm' => mb_substr((string) $p->name, 0, 100),
            'Addr1' => mb_substr(trim((string) $p->address) ?: (string) $p->name, 0, 100),
            'Loc' => mb_substr(mb_strlen(trim((string) $p->town)) >= 3 ? trim((string) $p->town) : (trim((string) $p->address) ?: (string) $p->name), 0, 50),
            'Pin' => (int) $p->pin_no,
            'Stcd' => $state,
            'Ph' => preg_match('/^[0-9]{6,12}$/', $ph = preg_replace('/\D/', '', (string) ($p->landline ?: $p->other_numbers))) ? $ph : null,
            'Em' => filter_var(trim((string) $p->email), FILTER_VALIDATE_EMAIL) ?: null,
        ];

        return [
            'Version' => '1.01',
            'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => 'INV', 'No' => (string) $challan->ch_no, 'Dt' => date('d/m/Y', strtotime((string) $challan->ch_date))],
            'SellerDtls' => $party($seller, $sellerGstin, $sellerState),
            'BuyerDtls' => $party($buyer, $buyerGstin, $buyerState) + ['Pos' => $buyerState],
            'ItemList' => $items,
            'ValDtls' => [
                'AssVal' => round($sum['ass'], 2), 'CgstVal' => round($sum['cgst'], 2), 'SgstVal' => round($sum['sgst'], 2), 'IgstVal' => round($sum['igst'], 2),
                'CesVal' => 0, 'StCesVal' => 0, 'Discount' => $discount, 'OthChrg' => 0,
                'RndOffAmt' => round($final - $expected, 2), 'TotInvVal' => $final,
            ],
        ];
    }

    private function existing(string $challanId): ?array
    {
        $row = DB::table('einvoice_api_logs')->where('challan_id', $challanId)->where('status', 1)->orderByDesc('id')->first(['irn', 'ackno', 'ackdate']);
        return $row ? (array) $row : null;
    }

    private function token(): ?string
    {
        if ($token = Cache::get('adaequare_token')) return $token;

        $res = Http::withHeaders(['gspappid' => (string) config('services.adaequare.app_id'), 'gspappsecret' => (string) config('services.adaequare.app_secret')])
            ->timeout(30)->post($this->url('/gsp/authenticate?action=GSP&grant_type=token'))->json();
        if (empty($res['access_token'])) return null;

        Cache::put('adaequare_token', $res['access_token'], max(60, (int) ($res['expires_in'] ?? 3600) - 300));
        return $res['access_token'];
    }

    private function qrByIrn(array $headers, string $irn): ?string
    {
        try {
            return Http::withHeaders($headers)->timeout(30)->get($this->url('/enriched/ei/api/invoice/irn'), ['irn' => $irn])->json('result.SignedQRCode');
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.adaequare.base_url'), '/') . $path;
    }

    private function errorText(array $res): string
    {
        $details = collect($res['result'] ?? [])->map(fn ($r) => is_array($r) ? trim(($r['ErrorCode'] ?? '') . ' ' . ($r['ErrorMessage'] ?? '')) : '')->filter()->implode('; ');
        return $details ?: ($res['message'] ?? $res['error_description'] ?? $res['error'] ?? 'Unknown error from the e-invoice service.');
    }

    private function log(int $companyId, string $challanId, int $dealerId, int $status, string $body, string $response, array $irn): void
    {
        DB::table('einvoice_api_logs')->insert([
            'company_id' => $companyId,
            'api' => 1,
            'challan_id' => $challanId,
            'status' => $status,
            'body_json' => $body,
            'response_json' => $response,
            'created_at' => now('Asia/Kolkata')->format('Y-m-d H:i:s'),
            'created_by' => (string) $dealerId,
            'irn' => $irn['irn'] ?? null,
            'ackno' => $irn['ackno'] ?? null,
            'ackdate' => $irn['ackdate'] ?? null,
            'qr_text' => $irn['qr_text'] ?? null,
        ]);
    }
}
