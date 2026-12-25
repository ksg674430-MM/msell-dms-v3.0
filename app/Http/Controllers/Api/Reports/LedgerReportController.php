<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Reports\Concerns\ReportFilterTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LedgerReportController extends Controller
{
    use ReportFilterTrait;

    // =========================================================
    // 1) Party Ledger (retailer — challan debit + payment credit)
    //    Legacy: report::get_party_wise_ledger_report_list()
    // =========================================================
   // public function partyLedger(Request $request)
// {
    // $retailerId = (int) $request->input('retailer_id');
    // if (!$retailerId) return $this->fail('retailer_id is required');

    // ['dealer_id' => $dealer] = $this->scope($request);

    // $debits = DB::table('challan_order as co')
        // ->where('co.ch_dealer_id', $dealer)
        // ->where('co.ch_retailer_id', $retailerId)
        // ->select(
            // 'co.ch_no as voucher',
            // DB::raw("DATE_FORMAT(co.ch_date,'%Y-%m-%d') as voucher_date"),
            // DB::raw('ROUND(co.amount,2) as dr'),
            // DB::raw('0 as cr'),
            // DB::raw("'challan' as type")
        // )->get();

    // $credits = DB::table('challan_order_wise_payment as cwp')
        // ->join('challan_order_wise_payment_details as cwpd', 'cwpd.pay_id', '=', 'cwp.pay_id')
        // ->where('cwp.retailer_id', $retailerId)
        // ->select(
            // DB::raw('cwpd.challan_no as voucher'),
            // DB::raw("DATE_FORMAT(cwp.payment_date,'%Y-%m-%d') as voucher_date"),
            // DB::raw('0 as dr'),
            // DB::raw('ROUND(cwp.pay_amount,2) as cr'),
            // DB::raw("'payment' as type")
        // )->get();

    // $opening = (float) DB::table('old_payment_dues')
        // ->where('ch_dealer_id', $dealer)->where('ch_retailer_id', $retailerId)
        // ->sum('amount');

    // $rows = $debits->merge($credits)
        // ->sortBy(fn($r) => $r->voucher_date.$r->voucher)
        // ->values();

    // $closing = $opening + $rows->sum('dr') - $rows->sum('cr');

    // return $this->ok([
        // 'opening_balance' => $opening,
        // 'rows'            => $rows,
        // 'closing_balance' => $closing,
        // 'totals'          => [
            // 'dr' => round($rows->sum('dr'), 2),
            // 'cr' => round($rows->sum('cr'), 2),
        // ],
    // ], ['retailer_id' => $retailerId]);
// }

    // =========================================================
    // 2) Retailer Ledger (with opening)
    //    Legacy: dispatch_report::get_retailer_ledger_tranc_list()
    //            + get_retailer_ledger_open_list()
    // =========================================================
    public function retailerLedger(Request $request)
{
    $retailerId = (int) $request->input('retailer_id');
    if (!$retailerId) return $this->fail('retailer_id is required');

    [$from, $to] = $this->dateRange($request);
    ['dealer_id' => $dealer] = $this->scope($request);

    // Opening up to `from - 1`
    $openChallan = (float) DB::table('challan_order')
        ->where('ch_dealer_id', $dealer)->where('ch_retailer_id', $retailerId)
        ->whereDate('ch_date', '<', $from)
        ->sum('amount_round');

    $openPaid = (float) DB::table('payment_collection')
        ->where('dealer_id', $dealer)->where('retailer_id', $retailerId)
        ->whereDate('pay_date_time', '<', $from)
        ->sum('total_amount');

    $openDues = (float) DB::table('old_payment_dues')
        ->where('ch_dealer_id', $dealer)->where('ch_retailer_id', $retailerId)
        ->sum('amount');

    $opening = $openDues + $openChallan - $openPaid;

    // In-range transactions
    $challans = DB::table('challan_order as co')
        ->join('retailer as r', 'r.id', '=', 'co.ch_retailer_id')
        ->where('co.ch_dealer_id', $dealer)->where('co.ch_retailer_id', $retailerId)
        ->whereDate('co.ch_date', '>=', $from)->whereDate('co.ch_date', '<=', $to)
        ->select(
            'r.name as party',
            'co.id as ref_id',
            'co.ch_no as voucher',
            DB::raw("DATE_FORMAT(co.ch_date,'%Y-%m-%d') as voucher_date"),
            DB::raw('ROUND(co.amount_round,2) as debit'),
            DB::raw('0 as credit'),
            DB::raw("'invoice' as type")
        )->get();

    $payments = DB::table('payment_collection as pc')
        ->join('dealer as d', 'd.id', '=', 'pc.dealer_id')
        ->where('pc.dealer_id', $dealer)->where('pc.retailer_id', $retailerId)
        ->whereDate('pc.pay_date_time', '>=', $from)->whereDate('pc.pay_date_time', '<=', $to)
        ->select(
            'd.name as party',
            'pc.id as ref_id',
            'pc.reciept_no as voucher',
            DB::raw("DATE_FORMAT(pc.pay_date_time,'%Y-%m-%d') as voucher_date"),
            DB::raw('0 as debit'),
            DB::raw('ROUND(pc.total_amount,2) as credit'),
            DB::raw("'receipt' as type")
        )->get();

    $rows = $challans->merge($payments)
        ->sortBy(fn($r) => $r->voucher_date . ($r->type === 'invoice' ? '0' : '1') . $r->voucher)
        ->values();

    $closing = $opening + $rows->sum('debit') - $rows->sum('credit');

    return $this->ok([
        'opening_balance' => round($opening, 2),
        'rows'            => $rows,
        'closing_balance' => round($closing, 2),
    ], ['from' => $from, 'to' => $to, 'retailer_id' => $retailerId]);
}

    public function distributorLedger(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        if ($company !== 387) return $this->fail('Ledger is not available for your company.', 403);

        [$from, $to] = $this->dateRange($request);

        $rows = DB::table('dealer_ledger_busy_details')
            ->where('dealer_id', $dealer)->where('company_id', $company)
            ->where('trans_date', '>=', $from)
            ->where('trans_date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->orderBy('trans_date')->orderBy('vocuher_number')
            ->select(
                DB::raw("DATE_FORMAT(trans_date,'%Y-%m-%d') as date"),
                'vocuher_number as voucher_no',
                'vocuher_type as voucher_type',
                'vc_code',
                'narration',
                DB::raw('ROUND(amount,2) as amount'),
                DB::raw('ROUND(op_bal,2) as opening_balance'),
                DB::raw('ROUND(closing_val,2) as closing_balance')
            )->get();

        return $this->ok([
            'opening_balance' => (float) ($rows->first()->opening_balance ?? 0),
            'closing_balance' => (float) ($rows->last()->closing_balance ?? 0),
            'rows'            => $rows,
        ], ['from' => $from, 'to' => $to]);
    }

    // =========================================================
    // 3) Retailer Payment list
    //    Legacy: report::get_retailer_payment_list()
    // =========================================================
    public function retailerPayment(Request $request)
    {
        [$from, $to] = $this->dateRange($request);
        ['dealer_id' => $dealer] = $this->scope($request);

        $depo = in_array(trim((string) $request->user()->rolename), ['DEPO', 'Depo'], true);

        $q = DB::table('payment_collection as pc')
            ->join('retailer as r', 'r.id', '=', 'pc.retailer_id', $depo ? 'left' : 'inner')
            ->where('pc.dealer_id', $dealer)
            ->whereDate('pc.pay_date_time', '>=', $from)->whereDate('pc.pay_date_time', '<=', $to);

        if ($depo) {
            $q->leftJoin('dealer as d', 'd.id', '=', 'pc.distributor_id')
                ->where(fn ($w) => $w->whereNotNull('r.id')->orWhereNotNull('d.id'));
            if ($request->filled('distributor_id')) $q->where('pc.distributor_id', $request->distributor_id);
        }
        if ($request->filled('retailer_id')) $q->where('pc.retailer_id', $request->retailer_id);

        $name = $depo ? 'COALESCE(d.name, r.name)' : 'r.name';
        $rows = $q->select(
                'pc.id as pid', 'r.id as rid', DB::raw("{$name} as name"),
                'pc.total_amount as amount',
                DB::raw("DATE_FORMAT(pc.pay_date_time,'%d-%b-%Y') as rdate"),
                'pc.pay_mode', 'pc.bank_name', 'pc.chq_no', 'pc.chq_date', 'pc.reciept_no'
            )
            ->orderBy('name')->orderBy('pc.pay_date_time')->get();

        return $this->ok($rows, ['from' => $from, 'to' => $to]);
    }
}