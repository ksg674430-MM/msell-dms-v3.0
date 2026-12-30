<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Reports\Concerns\ReportFilterTrait;
use App\Secondary_Sale;
use App\Services\OrderEditService;
use App\VanSalesOrder;
use App\VanSalesOrderDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class VanReportController extends Controller
{
    use ReportFilterTrait;

    private const PAY_COLS = [
        'cash' => 'cash_amount',
        'online' => 'online_amount',
        'cheque' => 'cheque_amount',
        'other' => 'other_amount',
    ];

    public function ssVanSales(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $orders = VanSalesOrder::getVanSalesOrder($company, $from, $to)
            ->leftJoin('_vehicle_details as vd', 'vd.id', '=', 'ss_van_sales_order.vehicle_id')
            ->where('ss_van_sales_order.dealer_id', $dealer)
            ->orderByDesc('ss_van_sales_order.sale_date')->orderByDesc('ss_van_sales_order.date_time')
            ->addSelect('ss_van_sales_order.address', 'ss_van_sales_order.flag', 'ss_van_sales_order.driver_number',
                'ss_van_sales_order.vehicle_number', 'ss_van_sales_order.meter_reading', 'ss_van_sales_order.total_volume', 'vd.name as vehicle')
            ->get();

        $items = DB::table('ss_van_sales_order_details as sd')
            ->leftJoin('catalog_product as cp', 'cp.id', '=', 'sd.product_id')
            ->whereIn('sd.order_id', $orders->pluck('order_id'))
            ->select('sd.order_id', 'cp.name as product', 'sd.pr_rate as rate', 'sd.cases', 'sd.weight',
                DB::raw('ROUND(sd.pr_rate * sd.cases, 2) as amount'))
            ->get()->groupBy('order_id');

        foreach ($orders as $o) {
            $o->items = $items[$o->order_id] ?? [];
        }

        return $this->ok($orders);
    }

    // public function vanSales(Request $request)
    // {
    //     ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
    //     [$from, $to] = $this->dateRange($request);

    //     $orders = DB::table('ss_van_sales_order as svo')
    //         ->leftJoin('dealer', 'dealer.id', '=', 'svo.dealer_id')
    //         ->leftJoin('csa as csa', 'csa.c_id', '=', 'svo.csa_id')
    //         ->leftJoin('location_7', 'location_7.id', '=', 'svo.route_id')
    //         ->leftJoin('user_sales_order_extra_details as usoe', 'usoe.van_sale_order_id', '=', 'svo.order_id')
    //         ->leftJoin('user_sales_order as uso', function ($join) {
    //             $join->on('uso.order_id', '=', 'usoe.order_id')
    //                  ->on('uso.company_id', '=', 'svo.company_id');
    //         })
    //         ->where('svo.company_id', $company)
    //         ->where('svo.dealer_id', $dealer)
    //         ->whereBetween('uso.date', [$from, $to])
    //         ->select(
    //             'svo.order_id',
    //             'svo.sale_date',
    //             'svo.date_time',
    //             'svo.checkout_date_time',
    //             'svo.driver_name',
    //             'svo.vehicle_number',
    //             'svo.vehicle_id',
    //             'svo.meter_reading',
    //             'svo.route_id',
    //             'svo.csa_id',
    //             'dealer.id as dealer_id',
    //             'dealer.name as dealer_name',
    //             'csa.c_id as csa_id',
    //             'csa.csa_name as csa_name',
    //             'location_7.name as beat_name',
    //             'uso.order_id as sfa_order_id',
    //             'uso.date as sale_date_sfa',
    //             'uso.user_id as sfa_user_id',
    //             'uso.discount as sfa_discount',
    //             'uso.amount as sfa_amount',
    //         )
    //         ->get()->keyBy('order_id');

    //     if ($orders->isEmpty()) return $this->ok([]);
    //     $ids = $orders->keys()->map(fn ($id) => (string) $id)->all();

    //     $details = VanSalesOrderDetail::getVanSalesOrderDetails($ids, $company);

    //     $fulfilment = DB::table('fullfillment_order as fo')
    //         ->join('fullfillment_order_details as fd', 'fd.order_id', '=', 'fo.order_id')
    //         ->whereIn('fo.van_order_id', $ids)
    //         ->groupBy('fo.van_order_id', 'fd.product_id')
    //         ->select('fo.van_order_id as order_id', 'fd.product_id',
    //             DB::raw('SUM(fd.product_fullfiment_cases) as cases'),
    //             DB::raw('SUM(fd.product_fullfiment_qty) as pcs'),
    //             DB::raw('SUM(fd.product_rate * fd.product_fullfiment_qty + fd.product_case_rate * fd.product_fullfiment_cases) as value'))
    //         ->get();

    //     $secondary = Secondary_Sale::getSecondarySale($ids, $company);

    //     // Map SFA order_id -> van order_id for payment lookup
    //     $vanOf = DB::table('user_sales_order_extra_details')->whereIn('van_sale_order_id', $ids)->pluck('van_sale_order_id', 'order_id');

    //     // Payments: cash, online, credit, cheque, other (requirement 3)
    //     $payments = [];
    //     foreach ($this->payments($vanOf->keys()->all()) as $orderId => $p) {
    //         $van = $vanOf[$orderId];
    //         foreach (['cash', 'online', 'credit', 'cheque', 'other'] as $f) {
    //             $payments[$van][$f] = ($payments[$van][$f] ?? 0) + (float) $p->$f;
    //         }
    //     }

    //     // SE Names: distinct sales users per van order (requirement 2)
    //     $seUsers = DB::table('user_sales_order_extra_details as usoe')
    //         ->join('user_sales_order as uso', 'uso.order_id', '=', 'usoe.order_id')
    //         ->whereIn('usoe.van_sale_order_id', $ids)
    //         ->whereNotNull('uso.user_id')
    //         ->select('usoe.van_sale_order_id', 'uso.user_id')
    //         ->distinct()
    //         ->get()
    //         ->groupBy('van_sale_order_id');

    //     $seUserIds = [];
    //     foreach ($seUsers as $vanOrderId => $rows) {
    //         foreach ($rows as $r) {
    //             $seUserIds[] = (int) $r->user_id;
    //         }
    //     }
    //     $seUserIds = array_unique($seUserIds);

    //     $seNames = [];
    //     if (!empty($seUserIds)) {
    //         $seNames = DB::table('person')
    //             ->whereIn('id', $seUserIds)
    //             ->pluck(DB::raw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name)"), 'id')
    //             ->all();
    //     }

    //     // Build per-van-order SE name map (comma-separated, distinct)
    //     $seNameMap = [];
    //     foreach ($seUsers as $vanOrderId => $rows) {
    //         $names = [];
    //         foreach ($rows as $r) {
    //             $name = $seNames[(int) $r->user_id] ?? '';
    //             if ($name !== '' && !in_array($name, $names)) {
    //                 $names[] = $name;
    //             }
    //         }
    //         $seNameMap[$vanOrderId] = implode(', ', $names);
    //     }

    //     // Vehicle number resolution for company 309 (requirement 4)
    //     $vehicleNos = [];
    //     if ($company === 309) {
    //         $vehicleIds = $orders->whereNotNull('vehicle_id')->pluck('vehicle_id')->unique()->all();
    //         if (!empty($vehicleIds)) {
    //             $vehicleNos = DB::table('van')
    //                 ->where('status', 1)
    //                 ->whereIn('id', $vehicleIds)
    //                 ->pluck('van_no', 'id')
    //                 ->all();
    //         }
    //     }

    //     $rows = [];
    //     $discountAssigned = [];
    //     $orderLevelAssigned = [];
    //     foreach ($details as $d) {
    //         $key = $d->order_id.'_'.$d->product_id;
    //         $qpc = (float) $d->quantity_per_case;
    //         $isFirstProductRow = !isset($discountAssigned[$d->order_id]);
    //         $isFirstRowForOrder = !isset($orderLevelAssigned[$d->order_id]);
    //         if (!isset($rows[$key])) {
    //             $h = $orders[$d->order_id];

    //             // Resolve vehicle number (requirement 4)
    //             $vehicleNumber = $h->vehicle_number ?? '';
    //             if ($company === 309 && !empty($h->vehicle_id) && isset($vehicleNos[$h->vehicle_id])) {
    //                 $vehicleNumber = $vehicleNos[$h->vehicle_id];
    //             }

    //             // SE Name: actual sales users, not csa_id (requirement 2)
    //             $seName = $isFirstRowForOrder ? (!empty($seNameMap[$h->order_id] ?? '') ? $seNameMap[$h->order_id] : '') : '';

    //             // Discount: order-level from user_sales_order.discount, first row only (requirement 2)
    //             $discount = $isFirstProductRow ? (float) ($h->sfa_discount ?? 0) : 0;
    //             $discountAssigned[$d->order_id] = true;

    //             $rows[$key] = [
    //                 'order_id' => (string) $d->order_id,
    //                 'product_id' => (int) $d->product_id,
    //                 'date' => $isFirstRowForOrder ? ($h->sale_date_sfa ?? $h->sale_date) : '',
    //                 'dealer_name' => $isFirstRowForOrder ? $h->dealer_name : '',
    //                 'vehicle_number' => $isFirstRowForOrder ? $vehicleNumber : '',
    //                 'driver_name' => $isFirstRowForOrder ? $h->driver_name : '',
    //                 'beat_name' => $isFirstRowForOrder ? ($h->beat_name ?? '') : '',
    //                 'csa_name' => $seName,
    //                 'load_in_time' => $isFirstRowForOrder ? $h->date_time : '',
    //                 'load_out_time' => $isFirstRowForOrder ? $h->checkout_date_time : '',
    //                 'start_kms' => $isFirstRowForOrder ? $h->meter_reading : '',
    //                 'classification' => $d->classification_name,
    //                 'category' => $d->category_name,
    //                 'product' => $d->product_name,
    //                 'sku' => $d->sku_name,
    //                 'rate' => (float) $d->pr_rate,
    //                 'qpc' => $qpc,
    //                 'discount' => $discount,
    //                 'load_qty' => 0, 'fulfilment_qty' => 0, 'fulfilment_value' => 0,
    //                 'ready_qty' => 0, 'ready_value' => 0, 'free_qty' => 0,
    //                 'cash' => 0, 'online' => 0, 'credit' => 0, 'cheque' => 0, 'other' => 0,
    //             ];
    //             $orderLevelAssigned[$d->order_id] = true;
    //         }
    //         $rows[$key]['load_qty'] += $d->cases + ($qpc > 0 ? $d->pcs / $qpc : 0);
    //     }

    //     foreach ($fulfilment as $f) {
    //         $key = $f->order_id.'_'.$f->product_id;
    //         if (!isset($rows[$key])) continue;
    //         $qpc = $rows[$key]['qpc'];
    //         $rows[$key]['fulfilment_qty'] += $f->cases + ($qpc > 0 ? $f->pcs / $qpc : 0);
    //         $rows[$key]['fulfilment_value'] += (float) $f->value;
    //     }

    //     foreach ($secondary as $s) {
    //         $key = $s->order_id.'_'.$s->product_id;
    //         if (!isset($rows[$key])) continue;
    //         $qpc = $rows[$key]['qpc'];
    //         $rows[$key]['ready_qty'] += $s->case_quantity + ($qpc > 0 ? $s->quantity / $qpc : 0);
    //         $rows[$key]['free_qty'] += $qpc > 0 ? $s->scheme_qty / $qpc : 0;
    //         $rows[$key]['ready_value'] += (float) $s->total_sale;
    //     }

    //     foreach ($rows as &$row) {
    //         $row['sale_qty'] = $row['fulfilment_qty'] + $row['ready_qty'];
    //         $row['sale_value'] = $row['fulfilment_value'] + $row['ready_value'];
    //     }
    //     unset($row);

    //     // Apply order-level payments (no proration, no duplication across product rows)
    //     $paymentAssigned = [];
    //     foreach ($rows as &$row) {
    //         $isFirstRowForOrder = !isset($paymentAssigned[$row['order_id']]);
    //         if ($isFirstRowForOrder) {
    //             $pay = $payments[$row['order_id']] ?? null;
    //             if ($pay) {
    //                 $row['cash'] = round((float) ($pay['cash'] ?? 0), 2);
    //                 $row['online'] = round((float) ($pay['online'] ?? 0), 2);
    //                 $row['cheque'] = round((float) ($pay['cheque'] ?? 0), 2);
    //                 $row['other'] = round((float) ($pay['other'] ?? 0), 2);
    //                 $row['credit'] = round((float) ($pay['credit'] ?? 0), 2);
    //             }
    //             $paymentAssigned[$row['order_id']] = true;
    //         }
    //         foreach (['load_qty', 'fulfilment_qty', 'fulfilment_value', 'ready_qty', 'ready_value', 'free_qty', 'sale_qty', 'sale_value'] as $f) {
    //             $row[$f] = round($row[$f], 2);
    //         }
    //     }
    //     unset($row);

    //     return $this->ok(array_values($rows));
    // }

public function vanSalesFilters(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        $vehicles = DB::table('van')
            ->where('status', 1)
            ->orderBy('van_no')
            ->get(['id', 'van_no as name']);

        return $this->ok([
            'vehicles' => $vehicles->map(fn ($v) => ['id' => (string) $v->id, 'name' => $v->name]),
        ]);
    }

    public function vanSales(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $vehicleIds = $request->input('vehicle_ids');

        $validVanIds = DB::table('user_sales_order_extra_details as usoe')
            ->join('user_sales_order as uso', function ($join) use ($company) {
                $join->on('uso.order_id', '=', 'usoe.order_id')
                    ->where('uso.company_id', '=', $company);
            })
            ->whereBetween('uso.date', [$from, $to])
            ->distinct()
            ->pluck('usoe.van_sale_order_id')
            ->all();

        if (empty($validVanIds)) return $this->ok([]);

        $orders = DB::table('ss_van_sales_order as svo')
            ->leftJoin('dealer', 'dealer.id', '=', 'svo.dealer_id')
            ->leftJoin('csa as csa', 'csa.c_id', '=', 'svo.csa_id')
            ->leftJoin('location_7', 'location_7.id', '=', 'svo.route_id')
            ->where('svo.company_id', $company)
            ->where('svo.dealer_id', $dealer)
            ->whereIn('svo.order_id', $validVanIds)
            ->when($vehicleIds, function ($q) use ($vehicleIds) {
                $ids = array_filter(array_map('trim', explode(',', (string) $vehicleIds)));
                if (!empty($ids)) $q->whereIn('svo.vehicle_id', $ids);
            })
            ->select(
                'svo.order_id',
                'svo.sale_date',
                'svo.date_time',
                'svo.checkout_date_time',
                'svo.driver_name',
                'svo.vehicle_number',
                'svo.vehicle_id',
                'svo.meter_reading',
                'svo.route_id',
                'svo.csa_id',
                'dealer.id as dealer_id',
                'dealer.name as dealer_name',
                'csa.c_id as csa_id',
                'csa.csa_name as csa_name',
                'location_7.name as beat_name'
            )
            ->get()->keyBy('order_id');

        if ($orders->isEmpty()) return $this->ok([]);
        $ids = $orders->keys()->map(fn ($id) => (string) $id)->all();

        $discountByVan = DB::table('user_sales_order_extra_details as usoe')
            ->join('user_sales_order as uso', function ($join) use ($company) {
                $join->on('uso.order_id', '=', 'usoe.order_id')
                    ->where('uso.company_id', '=', $company);
            })
            ->whereIn('usoe.van_sale_order_id', $ids)
            ->groupBy('usoe.van_sale_order_id')
            ->select('usoe.van_sale_order_id', DB::raw('SUM(uso.discount) as total_discount'))
            ->pluck('total_discount', 'van_sale_order_id')
            ->all();

        $details = VanSalesOrderDetail::getVanSalesOrderDetails($ids, $company);

        $fulfilment = DB::table('fullfillment_order as fo')
            ->join('fullfillment_order_details as fd', 'fd.order_id', '=', 'fo.order_id')
            ->whereIn('fo.van_order_id', $ids)
            ->groupBy('fo.van_order_id', 'fd.product_id')
            ->select('fo.van_order_id as order_id', 'fd.product_id',
                DB::raw('SUM(fd.product_fullfiment_cases) as cases'),
                DB::raw('SUM(fd.product_fullfiment_qty) as pcs'),
                DB::raw('SUM(fd.product_rate * fd.product_fullfiment_qty + fd.product_case_rate * fd.product_fullfiment_cases) as value'))
            ->get();

        $secondary = Secondary_Sale::getSecondarySale($ids, $company);

        $vanOf = DB::table('user_sales_order_extra_details')->whereIn('van_sale_order_id', $ids)->pluck('van_sale_order_id', 'order_id');

        $payments = [];
        foreach ($this->payments($vanOf->keys()->all()) as $orderId => $p) {
            $van = $vanOf[$orderId];
            foreach (['cash', 'online', 'credit', 'cheque', 'other'] as $f) {
                $payments[$van][$f] = ($payments[$van][$f] ?? 0) + (float) $p->$f;
            }
        }

        $seUsers = DB::table('user_sales_order_extra_details as usoe')
            ->join('user_sales_order as uso', 'uso.order_id', '=', 'usoe.order_id')
            ->whereIn('usoe.van_sale_order_id', $ids)
            ->whereNotNull('uso.user_id')
            ->select('usoe.van_sale_order_id', 'uso.user_id')
            ->distinct()
            ->get()
            ->groupBy('van_sale_order_id');

        $seUserIds = [];
        foreach ($seUsers as $vanOrderId => $rows) {
            foreach ($rows as $r) {
                $seUserIds[] = (int) $r->user_id;
            }
        }
        $seUserIds = array_unique($seUserIds);

        $seNames = [];
        if (!empty($seUserIds)) {
            $seNames = DB::table('person')
                ->whereIn('id', $seUserIds)
                ->pluck(DB::raw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name)"), 'id')
                ->all();
        }

        $seNameMap = [];
        foreach ($seUsers as $vanOrderId => $rows) {
            $names = [];
            foreach ($rows as $r) {
                $name = $seNames[(int) $r->user_id] ?? '';
                if ($name !== '' && !in_array($name, $names)) {
                    $names[] = $name;
                }
            }
            $seNameMap[$vanOrderId] = implode(', ', $names);
        }

        $vehicleNos = [];
        if ($company === 309) {
            $vehicleIds = $orders->whereNotNull('vehicle_id')->pluck('vehicle_id')->unique()->all();
            if (!empty($vehicleIds)) {
                $vehicleNos = DB::table('van')
                    ->where('status', 1)
                    ->whereIn('id', $vehicleIds)
                    ->pluck('van_no', 'id')
                    ->all();
            }
        }

        $rows = [];
        $discountAssigned = [];
        $orderLevelAssigned = [];
        foreach ($details as $d) {
            $key = $d->order_id.'_'.$d->product_id;
            $qpc = (float) $d->quantity_per_case;
            $isFirstProductRow = !isset($discountAssigned[$d->order_id]);
            $isFirstRowForOrder = !isset($orderLevelAssigned[$d->order_id]);
            if (!isset($rows[$key])) {
                $h = $orders[$d->order_id];

                // Resolve vehicle number (requirement 4)
                $vehicleNumber = $h->vehicle_number ?? '';
                if ($company === 309 && !empty($h->vehicle_id) && isset($vehicleNos[$h->vehicle_id])) {
                    $vehicleNumber = $vehicleNos[$h->vehicle_id];
                }

                $seName = $isFirstRowForOrder ? (!empty($seNameMap[$h->order_id] ?? '') ? $seNameMap[$h->order_id] : '') : '';

                $discount = $isFirstProductRow
                    ? round((float) ($discountByVan[$h->order_id] ?? 0), 2)
                    : 0;
                $discountAssigned[$d->order_id] = true;

                $rows[$key] = [
                    'order_id' => (string) $d->order_id,
                    'product_id' => (int) $d->product_id,
                    'date' => $isFirstRowForOrder ? $h->sale_date : '',
                    'dealer_name' => $isFirstRowForOrder ? $h->dealer_name : '',
                    'vehicle_number' => $isFirstRowForOrder ? $vehicleNumber : '',
                    'driver_name' => $isFirstRowForOrder ? $h->driver_name : '',
                    'beat_name' => $isFirstRowForOrder ? ($h->beat_name ?? '') : '',
                    'csa_name' => $seName,
                    'load_in_time' => $isFirstRowForOrder ? $h->date_time : '',
                    'load_out_time' => $isFirstRowForOrder ? $h->checkout_date_time : '',
                    'start_kms' => $isFirstRowForOrder ? $h->meter_reading : '',
                    'classification' => $d->classification_name,
                    'category' => $d->category_name,
                    'product' => $d->product_name,
                    'sku' => $d->sku_name,
                    'rate' => (float) $d->pr_rate,
                    'qpc' => $qpc,
                    'discount' => $discount,
                    'load_qty' => 0, 'fulfilment_qty' => 0, 'fulfilment_value' => 0,
                    'ready_qty' => 0, 'ready_value' => 0, 'free_qty' => 0,
                    'cash' => 0, 'online' => 0, 'credit' => 0, 'cheque' => 0, 'other' => 0,
                ];
                $orderLevelAssigned[$d->order_id] = true;
            }
            $rows[$key]['load_qty'] += $d->cases + ($qpc > 0 ? $d->pcs / $qpc : 0);
        }

        foreach ($fulfilment as $f) {
            $key = $f->order_id.'_'.$f->product_id;
            if (!isset($rows[$key])) continue;
            $qpc = $rows[$key]['qpc'];
            $rows[$key]['fulfilment_qty'] += $f->cases + ($qpc > 0 ? $f->pcs / $qpc : 0);
            $rows[$key]['fulfilment_value'] += (float) $f->value;
        }

        foreach ($secondary as $s) {
            $key = $s->order_id.'_'.$s->product_id;
            if (!isset($rows[$key])) continue;
            $qpc = $rows[$key]['qpc'];
            $rows[$key]['ready_qty'] += $s->case_quantity + ($qpc > 0 ? $s->quantity / $qpc : 0);
            $rows[$key]['free_qty'] += $qpc > 0 ? $s->scheme_qty / $qpc : 0;
            $rows[$key]['ready_value'] += (float) $s->total_sale;
        }

        foreach ($rows as &$row) {
            $row['sale_qty'] = $row['fulfilment_qty'] + $row['ready_qty'];
            $row['sale_value'] = $row['fulfilment_value'] + $row['ready_value'];
        }
        unset($row);

        $paymentAssigned = [];
        foreach ($rows as &$row) {
            $isFirstRowForOrder = !isset($paymentAssigned[$row['order_id']]);
            if ($isFirstRowForOrder) {
                $pay = $payments[$row['order_id']] ?? null;
                if ($pay) {
                    $row['cash'] = round((float) ($pay['cash'] ?? 0), 2);
                    $row['online'] = round((float) ($pay['online'] ?? 0), 2);
                    $row['cheque'] = round((float) ($pay['cheque'] ?? 0), 2);
                    $row['other'] = round((float) ($pay['other'] ?? 0), 2);
                    $row['credit'] = round((float) ($pay['credit'] ?? 0), 2);
                }
                $paymentAssigned[$row['order_id']] = true;
            }
            foreach (['load_qty', 'fulfilment_qty', 'fulfilment_value', 'ready_qty', 'ready_value', 'free_qty', 'sale_qty', 'sale_value'] as $f) {
                $row[$f] = round($row[$f], 2);
            }
        }
        unset($row);

        return $this->ok(array_values($rows));
    }

    public function retailerLedger(Request $request)
    {
        // dd($request->all());
        ['dealer_id' => $dealer] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $orders = $this->retailerOrders($dealer, $from, $to);
        if ($orders->isEmpty()) return $this->ok([]);
        $ids = $orders->pluck('order_id')->all();
// dd($ids);
        // $sales = DB::table('user_sales_order as o')
        //     ->join('user_sales_order_details as d', 'd.order_id', '=', 'o.order_id')
        //     ->whereIn('o.order_id', $ids)
        //     ->groupBy('o.retailer_id')
        //     ->select(DB::raw('CAST(o.retailer_id AS CHAR) as retailer_id'),
        //         DB::raw('SUM(d.case_quantity) as qty'),
        //         DB::raw('SUM(d.rate * d.quantity + d.case_rate * d.case_quantity) as value'))
        //     ->get()->keyBy('retailer_id');

        $detailSales = DB::table('user_sales_order as o')
            ->join('user_sales_order_details as d', 'd.order_id', '=', 'o.order_id')
            ->whereIn('o.order_id', $ids)
            ->select(
                'o.retailer_id',
                DB::raw('SUM(d.case_quantity) as qty'),
                DB::raw('SUM(d.rate * d.quantity + d.case_rate * d.case_quantity) as value')
            )
            ->groupBy('o.retailer_id');

        $orderSales = DB::table('user_sales_order as o')
            ->whereIn('o.order_id', $ids)
            ->select(
                'o.retailer_id',
                DB::raw('SUM(o.total_sale_value) as sale_value'),
                DB::raw('SUM(o.amount) as order_value'),
                DB::raw('SUM(o.discount) as discount')
            )
            ->groupBy('o.retailer_id');

        $sales = DB::query()
            ->fromSub($orderSales, 'o')
            ->leftJoinSub($detailSales, 'd', 'd.retailer_id', '=', 'o.retailer_id')
            ->select(
                DB::raw('CAST(o.retailer_id AS CHAR) as retailer_id'),
                'd.qty',
                'd.value',
                'o.sale_value',
                'o.order_value',
                'o.discount'
            )
            ->get()
            ->keyBy('retailer_id');

        $discounts = DB::table('fullfillment_order')
            ->whereIn('order_id', $ids)
            ->groupBy('retailer_id')
            ->select(DB::raw('CAST(retailer_id AS CHAR) as retailer_id'), DB::raw('SUM(discount_amount) as discount'))
            ->pluck('discount', 'retailer_id');

        $payments = $this->payments($ids);
        $seniors = $this->seniors($orders->pluck('user_id')->all());
        $names = $this->names($orders->pluck('created_by_person_id')->all());

        $rows = [];
        foreach ($orders as $o) {
            $rid = $o->retailer_id;
            if (!isset($rows[$rid])) {
                $rows[$rid] = [
                    'retailer_id' => $rid,
                    'retailer_name' => $o->retailer_name,
                    'contact_person' => $o->contact_per_name,
                    'contact_no' => $o->contact_no,
                    'beat_name' => $o->beat_name,
                    'db_name' => $o->db_name,
                    'sale_qty' => (float) ($sales[$rid]->qty ?? 0),
                    'order_value' => round((float) ($sales[$rid]->order_value ?? 0), 2),
                    'sale_value' => round((float) ($sales[$rid]->value ?? 0), 2),
                    'discount' => round((float) ($sales[$rid]->discount ?? 0), 2),
                    // 'discount' => (float) ($discounts[$rid] ?? 0),
                    'cash' => 0, 'online' => 0, 'cheque' => 0, 'credit' => 0,
                    'se' => [], 'so' => [],
                    'channel' => $o->channel,
                    'created_by' => $names[$o->created_by_person_id] ?? '',
                    'created_date' => $o->created_on,
                ];
            }
            if ($pay = $payments[$o->order_id] ?? null) {
                foreach (['cash', 'online', 'cheque', 'credit'] as $f) {
                    $rows[$rid][$f] += (float) $pay->$f;
                }
            }
            $rows[$rid]['se'] += $seniors[$o->user_id]['se'];
            $rows[$rid]['so'] += $seniors[$o->user_id]['so'];
        }

        return $this->ok(array_values(array_map(fn ($r) => array_merge($r, [
            'total_collection' => $r['cash'] + $r['online'] + $r['cheque'] + $r['credit'],
            'outstanding' => $r['credit'],
            'se' => implode(', ', $r['se']),
            'so' => implode(', ', $r['so']),
        ]), $rows)));
    }

public function retailerWiseSalesFilters(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        $retailers = DB::table('retailer')
            ->join('dealer_location_rate_list as l', 'l.location_id', '=', 'retailer.location_id')
            ->where('l.dealer_id', $dealer)
            ->where('retailer.company_id', $company)
            ->where('retailer.retailer_status', 1)
            ->select(DB::raw('CAST(retailer.id AS CHAR) as id'), 'retailer.name')
            ->distinct()
            ->orderBy('retailer.name')
            ->get();

        $skus = DB::table('catalog_product')
            ->where('company_id', $company)
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'sku_name']);

        $users = DB::table('person')
            ->join('dealer_location_rate_list as l', 'l.user_id', '=', 'person.id')
            ->join('person_login', 'person_login.person_id', '=', 'person.id')
            ->where('l.dealer_id', $dealer)
            ->where('person.company_id', $company)
            ->where('person_login.person_status', 1)
            ->select(DB::raw('CAST(person.id AS CHAR) as id'), DB::raw("CONCAT_WS(' ', person.first_name, NULLIF(person.middle_name, ''), person.last_name) as name"))
            ->distinct()
            ->orderBy('name')
            ->get();

        return $this->ok([
            'retailers' => $retailers,
            'skus' => $skus->map(fn ($p) => ['id' => (string) $p->id, 'name' => $p->name . ($p->sku_name ? ' (' . $p->sku_name . ')' : '')]),
            'users' => $users,
        ]);
    }

    public function retailerWiseSales(Request $request)
    {
        ['dealer_id' => $dealer] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $filters = [
            'retailer_ids' => $request->input('retailer_ids'),
            'sku_ids' => $request->input('sku_ids'),
            'order_type' => $request->input('order_type'),
            'order_by_ids' => $request->input('order_by_ids'),
        ];

        $orders = $this->retailerOrders($dealer, $from, $to, $filters);
        if ($orders->isEmpty()) return $this->ok([]);
        $ids = $orders->pluck('order_id')->all();

        $details = $this->orderDetails($ids);
        $payments = $this->payments($ids);

        $orderSales = DB::table('user_sales_order as o')
            ->whereIn('o.order_id', $ids)
            ->select(
                'o.retailer_id',
                DB::raw('SUM(o.total_sale_value) as sale_value'),
                DB::raw('SUM(o.amount) as order_value'),
                DB::raw('SUM(o.discount) as discount')
            )
            ->groupBy('o.retailer_id');
            
        $fulfilment = DB::table('fullfillment_order_details as fd')
            ->join('fullfillment_order as fo', 'fo.order_id', '=', 'fd.order_id')
            ->join('catalog_product as cp', 'cp.id', '=', 'fd.product_id')
            ->whereIn('fd.order_id', $ids)
            ->groupBy('fd.order_id', 'fd.product_id')
            ->select('fd.order_id', 'fd.product_id',
                DB::raw('SUM(fd.product_fullfiment_cases) as cases'),
                DB::raw('SUM(COALESCE(fd.product_fullfiment_scheme_cases, 0) + COALESCE(fd.product_fullfiment_scheme_qty, 0) / NULLIF(cp.quantity_per_case, 0)) as scheme'),
                DB::raw('SUM(fd.product_case_rate * fd.product_fullfiment_cases + fd.product_rate * fd.product_fullfiment_qty) as value'))
            ->get()->keyBy(fn ($f) => $f->order_id.'_'.$f->product_id);
        $seniors = $this->seniors($orders->pluck('user_id')->all());
        $names = $this->names(array_merge($orders->pluck('user_id')->all(), $orders->pluck('created_by_person_id')->all()));

        $rows = [];
        foreach ($orders as $o) {
            $pay = $payments[$o->order_id] ?? null;
            $isReady = !empty($o->van_sale_order_id);
            $orderDiscount = (float) ($o->discount ?? 0);
            $billNo = $this->extractInvoiceNo($o->remarks ?? '');

            foreach ($details[$o->order_id] ?? [] as $i => $d) {
                $ful = $fulfilment[$o->order_id.'_'.$d->product_id] ?? null;
                $first = $i === 0;

                if ($isReady) {
                    $orderQty = 0;
                    $freeQty = 0;
                    $totalOrderQty = 0;
                    $orderValue = 0;
                } else {
                    $orderQty = (float) $d->case_quantity;
                    $freeQty = (float) $d->scheme_qty;
                    $totalOrderQty = (float) $d->case_quantity + (float) $d->scheme_qty;
                    $orderValue = round($d->rate * $d->quantity + $d->case_rate * $d->case_quantity, 2);
                }

                $rows[] = [
                    'first' => $first,
                    'date' => $o->date,
                    'order_id' => $o->order_id,
                    'retailer_id' => $o->retailer_id,
                    'retailer_name' => $o->retailer_name,
                    'contact_person' => $o->contact_per_name,
                    'contact_no' => $o->contact_no,
                    'beat_name' => $o->beat_name,
                    'db_name' => $o->db_name,
                    'classification' => $d->classification,
                    'category' => $d->category,
                    'product' => $d->product,
                    'sku' => $d->sku,
                    'product_id' => (int) $d->product_id,
                    'rate_per_case' => (float) $d->case_rate,
                    'order_qty' => $orderQty,
                    'free_qty' => $freeQty,
                    'total_order_qty' => $totalOrderQty,
                    'order_value' => $orderValue,
                    'fulfilled_cases' => (float) ($ful->cases ?? 0),
                    'fulfilled_scheme' => (float) ($ful->scheme ?? 0),
                    'fulfilled_value' => (float) ($ful->value ?? 0),
                    'discount' => $first ? $orderDiscount : 0,
                    'sale_value' => (float) ($pay->amount ?? 0),
                    'cash' => $first ? (float) ($pay->cash ?? 0) : 0,
                    'online' => $first ? (float) ($pay->online ?? 0) : 0,
                    'credit' => (float) ($pay->credit ?? 0),
                    'cheque' => $first ? (float) ($pay->cheque ?? 0) : 0,
                    'has_payment' => $pay !== null,
                    'image' => $o->image_name,
                    'order_by' => $names[$o->user_id] ?? '',
                    'order_type' => $o->van_sale_order_id ? 'Ready Order' : 'SFA Order',
                    'se' => implode(', ', $seniors[$o->user_id]['se']),
                    'so' => implode(', ', $seniors[$o->user_id]['so']),
                    'channel' => $o->channel,
                    'created_by' => $names[$o->created_by_person_id] ?? '',
                    'status' => ['0' => 'Inactive', '1' => 'Active'][(string) $o->retailer_status] ?? 'Deleted',
                    'bill_no' => $billNo,
                ];
            }
        }

        if (!empty($filters['sku_ids'])) {
            $skuIds = array_filter(array_map('trim', explode(',', (string) $filters['sku_ids'])));
            $rows = array_values(array_filter($rows, function ($r) use ($skuIds) {
                // Need product_id - but rows don't have product_id in the final output... 
                // Actually the row has product_id? Let me check. Looking at line 678: 'product_id' => (int) $d->product_id
                return in_array((string) ($r['product_id'] ?? ''), $skuIds);
            }));
        }

        return $this->ok($rows);
    }

    /**
     * Fetch the current base rates for a product scoped to the authenticated dealer/company.
     * Used by the order-edit modal when a product is selected/changed.
     * Pcs Rate   = retailer_pcs_rate  (mapped as base_price)
     * Case Rate  = retailer_rate      (mapped as case_base_price)
     *
     * Selection priority:
     *  1. Dealer-assigned template (product_rate_list_template where template_type = dealer.template_id)
     *  2. State-wise fallback (product_rate_list where state_id = dealer's state)
     *  3. Global fallback (product_rate_list without state filter)
     *
     * Duplicate rate records are resolved deterministically by (status DESC, id DESC).
     */
    public function productRate(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        $productId = (int) $request->input('product_id');

        // ── LOG: Entry point ─────────────────────────────────────────────
        \Log::info('[productRate] START', [
            'dealer_id'   => $dealer,
            'company_id'  => $company,
            'product_id'  => $productId,
            'user_id'     => $request->user()->id ?? null,
            'raw_input'   => $request->only(['product_id']),
        ]);

        if (!$productId) {
            \Log::warning('[productRate] Missing product_id');
            return $this->fail('Product ID is required.', 422, [
                'field'      => 'product_id',
                'how_to_fix' => 'Select a product first.',
            ]);
        }

        $startedAt = microtime(true);
        $result    = $this->getDealerProductRate($dealer, $company, $productId);
        $elapsedMs = round((microtime(true) - $startedAt) * 1000, 2);

        // ── LOG: Resolver result ─────────────────────────────────────────
        \Log::info('[productRate] Resolver finished', [
            'found'       => $result['found'],
            'source'      => $result['source'],
            'template_id' => $result['template_id'] ?? null,
            'state_id'    => $result['state_id'] ?? null,
            'elapsed_ms'  => $elapsedMs,
            'searched'    => $result['searched'] ?? [],
            'rate_found'  => $result['rate'] ? [
                'product_id'     => $result['rate']->product_id ?? null,
                'retailer_pcs_rate' => $result['rate']->retailer_pcs_rate ?? null,
                'retailer_rate'     => $result['rate']->retailer_rate ?? null,
                'template_type'     => $result['rate']->template_type ?? null,
                'state_id'          => $result['rate']->state_id ?? null,
            ] : null,
        ]);

        if (!$result['found']) {
            \Log::warning('[productRate] No base rate found', [
                'dealer_id'   => $dealer,
                'company_id'  => $company,
                'product_id'  => $productId,
                'template_id' => $result['template_id'] ?? null,
                'state_id'    => $result['state_id'] ?? null,
                'searched'    => $result['searched'] ?? [],
            ]);

            return $this->fail('No base rate found for the selected product.', 422, [
                'field'      => 'product_id',
                'how_to_fix' => 'Make sure the product is active and has a rate list configured for your dealer.',
                'details'    => [
                    'dealer_id'   => $dealer,
                    'company_id'  => $company,
                    'product_id'  => $productId,
                    'template_id' => $result['template_id'] ?? null,
                    'state_id'    => $result['state_id'] ?? null,
                    'searched'    => $result['searched'] ?? [],
                ],
            ]);
        }

        $product = DB::table('catalog_product')
            ->where('id', $productId)
            ->where('company_id', $company)
            ->first(['id', 'name', 'quantity_per_case', 'unit', 'hsn_code']);

        if (!$product) {
            \Log::warning('[productRate] catalog_product row missing even though rate was found', [
                'dealer_id'  => $dealer,
                'company_id' => $company,
                'product_id' => $productId,
            ]);
        }

        $response = [
            'product_id'        => $productId,
            'product_name'      => $product->name ?? null,
            'quantity_per_case' => (int) ($product->quantity_per_case ?? 0),
            'unit'              => $product->unit ?? null,
            'hsn_code'          => $product->hsn_code ?? null,
            'base_price'        => round((float) ($result['rate']->retailer_pcs_rate ?? 0), 2),
            'case_base_price'   => round((float) ($result['rate']->retailer_rate ?? 0), 2),
            'rate_source'       => $result['source'],
        ];

        // ── LOG: Final response payload ──────────────────────────────────
        \Log::info('[productRate] SUCCESS', [
            'dealer_id'   => $dealer,
            'company_id'  => $company,
            'product_id'  => $productId,
            'source'      => $result['source'],
            'response'    => $response,
            'elapsed_ms'  => $elapsedMs,
        ]);

        return $this->ok($response);
    }

/**
 * Resolve a product's base rate using dealer-assigned template first, then fallbacks.
 *
 * @return array{found: bool, source: string|null, rate: object|null, template_id: int|null, state_id: int|null, searched: array}
 */
    protected function getDealerProductRate(int $dealerId, int $companyId, int $productId): array
    {
        $dealer = DB::table('dealer')
            ->where('id', $dealerId)
            ->first(['id', 'template_id', 'state_id', 'csa_id']);

        $templateId = (int) ($dealer->template_id ?? 0);
        $stateId = (int) ($dealer->state_id ?? 0)
            ?: (int) DB::table('csa')->where('c_id', $dealer->csa_id ?? 0)->value('state_id');

        // ── LOG: Dealer + derived template/state ─────────────────────────
        \Log::info('[productRate] Dealer resolved', [
            'dealer_id'      => $dealerId,
            'company_id'     => $companyId,
            'dealer_found'   => (bool) $dealer,
            'dealer_template_id' => $dealer->template_id ?? null,
            'dealer_state_id'    => $dealer->state_id ?? null,
            'dealer_csa_id'      => $dealer->csa_id ?? null,
            'effective_template_id' => $templateId,
            'effective_state_id'    => $stateId,
        ]);

        $searched = [];

        // ============================================================
        // 1. Dealer-assigned template: exact SFA query structure
        // ============================================================
        if ($templateId > 0) {
            try {
                \Log::info('[productRate] Attempt 1: dealer_template', [
                    'table'        => 'product_rate_list_template',
                    'dealer_id'    => $dealerId,
                    'template_id'  => $templateId,
                    'product_id'   => $productId,
                    'company_id'   => $companyId,
                ]);

                $q = DB::table('product_rate_list_template as prlt')
                    ->join('catalog_product as cp', 'cp.id', '=', 'prlt.product_id')
                    ->join('dealer as d', 'd.template_id', '=', 'prlt.template_type')
                    ->join('catalog_2 as c2', 'c2.id', '=', 'cp.catalog_id')
                    ->join('catalog_1 as c1', 'c1.id', '=', 'c2.catalog_1_id')
                    ->join('catalog_0 as c0', 'c0.id', '=', 'c1.catalog_0_id')
                    ->where('c1.status', 1)
                    ->where('c2.status', 1)
                    ->where('cp.status', 1)
                    ->where('cp.id', $productId)
                    ->where('d.id', $dealerId)
                    ->where('cp.company_id', $companyId)
                    ->groupBy('prlt.template_type', 'prlt.product_id')
                    ->orderBy('cp.product_sequence', 'ASC')
                    ->select('prlt.*');

                // Log SQL + bindings for debugging
                \Log::debug('[productRate] Template SQL', [
                    'sql'      => $q->toSql(),
                    'bindings' => $q->getBindings(),
                ]);

                $t0   = microtime(true);
                $rate = $q->first();
                $ms   = round((microtime(true) - $t0) * 1000, 2);

                $searched[] = ['table' => 'product_rate_list_template', 'template_type' => $templateId, 'dealer_id' => $dealerId];

                \Log::info('[productRate] Attempt 1 result', [
                    'found'      => (bool) $rate,
                    'elapsed_ms' => $ms,
                    'row'        => $rate ? [
                        'product_id'        => $rate->product_id ?? null,
                        'template_type'     => $rate->template_type ?? null,
                        'retailer_pcs_rate' => $rate->retailer_pcs_rate ?? null,
                        'retailer_rate'     => $rate->retailer_rate ?? null,
                    ] : null,
                ]);

                if ($rate) {
                    return [
                        'found'       => true,
                        'source'      => 'dealer_template',
                        'rate'        => $rate,
                        'template_id' => $templateId,
                        'state_id'    => $stateId,
                        'searched'    => $searched,
                    ];
                }
            } catch (\Throwable $e) {
                \Log::error('[productRate] Attempt 1 FAILED', [
                    'dealer_id'   => $dealerId,
                    'template_id' => $templateId,
                    'product_id'  => $productId,
                    'company_id'  => $companyId,
                    'error'       => $e->getMessage(),
                    'file'        => $e->getFile(),
                    'line'        => $e->getLine(),
                ]);
            }
        } else {
            \Log::info('[productRate] Attempt 1 SKIPPED (template_id = 0)', [
                'dealer_id'   => $dealerId,
                'template_id' => $templateId,
            ]);
        }

        // ============================================================
        // 2. State-wise fallback: product_rate_list where state_id = dealer's state
        // ============================================================
        if ($stateId > 0) {
            try {
                \Log::info('[productRate] Attempt 2: state_fallback', [
                    'table'      => 'product_rate_list',
                    'state_id'   => $stateId,
                    'product_id' => $productId,
                ]);

                $query = DB::table('product_rate_list as prl')
                    ->where('prl.state_id', $stateId)
                    ->where('prl.product_id', $productId)
                    ->select('prl.*');

                $hasStatus = Schema::hasColumn('product_rate_list', 'status');
                $hasId     = Schema::hasColumn('product_rate_list', 'id');

                \Log::debug('[productRate] State fallback column checks', [
                    'has_status' => $hasStatus,
                    'has_id'     => $hasId,
                ]);

                if ($hasStatus && $hasId) {
                    $query->orderByRaw('prl.status = 1 DESC, prl.id DESC');
                }

                \Log::debug('[productRate] State fallback SQL', [
                    'sql'      => $query->toSql(),
                    'bindings' => $query->getBindings(),
                ]);

                $t0   = microtime(true);
                $rate = $query->first();
                $ms   = round((microtime(true) - $t0) * 1000, 2);

                $searched[] = ['table' => 'product_rate_list', 'state_id' => $stateId];

                \Log::info('[productRate] Attempt 2 result', [
                    'found'      => (bool) $rate,
                    'elapsed_ms' => $ms,
                ]);

                if ($rate) {
                    return [
                        'found'       => true,
                        'source'      => 'state_fallback',
                        'rate'        => $rate,
                        'template_id' => $templateId,
                        'state_id'    => $stateId,
                        'searched'    => $searched,
                    ];
                }
            } catch (\Throwable $e) {
                \Log::error('[productRate] Attempt 2 FAILED', [
                    'dealer_id'  => $dealerId,
                    'state_id'   => $stateId,
                    'product_id' => $productId,
                    'error'      => $e->getMessage(),
                    'file'       => $e->getFile(),
                    'line'       => $e->getLine(),
                ]);
            }
        } else {
            \Log::info('[productRate] Attempt 2 SKIPPED (state_id = 0)', [
                'dealer_id' => $dealerId,
                'state_id'  => $stateId,
            ]);
        }

        // ============================================================
        // 3. Global fallback: product_rate_list without state filter
        // ============================================================
        try {
            \Log::info('[productRate] Attempt 3: global_fallback', [
                'table'      => 'product_rate_list',
                'product_id' => $productId,
            ]);

            $query = DB::table('product_rate_list as prl')
                ->where('prl.product_id', $productId)
                ->select('prl.*');

            $hasStatus = Schema::hasColumn('product_rate_list', 'status');
            $hasId     = Schema::hasColumn('product_rate_list', 'id');

            if ($hasStatus && $hasId) {
                $query->orderByRaw('prl.status = 1 DESC, prl.id DESC');
            }

            \Log::debug('[productRate] Global fallback SQL', [
                'sql'      => $query->toSql(),
                'bindings' => $query->getBindings(),
            ]);

            $t0   = microtime(true);
            $rate = $query->first();
            $ms   = round((microtime(true) - $t0) * 1000, 2);

            $searched[] = ['table' => 'product_rate_list', 'state_id' => null];

            \Log::info('[productRate] Attempt 3 result', [
                'found'      => (bool) $rate,
                'elapsed_ms' => $ms,
            ]);

            if ($rate) {
                return [
                    'found'       => true,
                    'source'      => 'global_fallback',
                    'rate'        => $rate,
                    'template_id' => $templateId,
                    'state_id'    => $stateId,
                    'searched'    => $searched,
                ];
            }
        } catch (\Throwable $e) {
            \Log::error('[productRate] Attempt 3 FAILED', [
                'dealer_id'  => $dealerId,
                'product_id' => $productId,
                'error'      => $e->getMessage(),
                'file'       => $e->getFile(),
                'line'       => $e->getLine(),
            ]);
        }

        \Log::warning('[productRate] All attempts failed', [
            'dealer_id'   => $dealerId,
            'company_id'  => $companyId,
            'product_id'  => $productId,
            'template_id' => $templateId > 0 ? $templateId : null,
            'state_id'    => $stateId > 0 ? $stateId : null,
            'searched'    => $searched,
        ]);

        return [
            'found'       => false,
            'source'      => null,
            'rate'        => null,
            'template_id' => $templateId > 0 ? $templateId : null,
            'state_id'    => $stateId > 0 ? $stateId : null,
            'searched'    => $searched,
        ];
    }

    public function retailersByUser(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) $request->input('user_id');

        if ($userId > 0) {
            $retailers = DB::table('dealer_location_rate_list')
                ->join('retailer', 'retailer.location_id', '=', 'dealer_location_rate_list.location_id')
                ->whereIn('dealer_location_rate_list.user_id', [$userId])
                ->where('dealer_location_rate_list.company_id', $company)
                ->where('retailer.status', 1)
                ->pluck('retailer.name', 'retailer.id')
                ->unique()
                ->map(fn ($name, $id) => (object) ['id' => (int) $id, 'name' => $name])
                ->values();
        } else {
            $retailers = DB::table('retailer')
                ->join('dealer_location_rate_list', 'dealer_location_rate_list.location_id', '=', 'retailer.location_id')
                ->where('dealer_location_rate_list.dealer_id', $dealer)
                ->where('retailer.company_id', $company)
                ->select('retailer.id', 'retailer.name')
                ->groupBy('retailer.id', 'retailer.name')
                ->orderBy('retailer.name')
                ->get();
        }

        return $this->ok(['retailers' => $retailers]);
    }

    public function updateRetailerWiseSale(Request $request, string $orderId)
    {
        $data = $request->validate([
            'cash' => 'required|numeric|min:0|max:9999999',
            'online' => 'required|numeric|min:0|max:9999999',
            'cheque' => 'required|numeric|min:0|max:9999999',
            'other' => 'required|numeric|min:0|max:9999999',
        ]);
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) ($request->user()->id ?? 0);
        $ip = $request->ip();

        DB::transaction(function () use ($data, $orderId, $dealer, $company, $userId, $ip) {
            $order = DB::table('user_sales_order')
                ->where('order_id', $orderId)->where('dealer_id', $dealer)->where('company_id', $company)
                ->lockForUpdate()->first();
            abort_if(!$order, 404, 'Order not found.');

            $payment = DB::table('van_sale_payment_details')
                ->where('order_id', $orderId)->where('company_id', $company)
                ->lockForUpdate()->first();

            $reason = $this->paymentBlockReason($order, $payment);
            abort_if($reason !== null, 422, $reason ?? '');

            $changes = [];
            $oldTotal = 0;
            $newTotal = 0;
            foreach (self::PAY_COLS as $mode => $col) {
                $old = (int) round((float) ($payment->$col ?? 0) * 100);
                $new = (int) round((float) $data[$mode] * 100);
                $oldTotal += $old;
                $newTotal += $new;
                if ($old !== $new) {
                    $changes[$col] = ['value' => number_format($new / 100, 2, '.', ''), 'delta' => ($new - $old) / 100];
                }
            }
            abort_if($oldTotal !== $newTotal, 422, 'Total collection cannot change. It must stay ' . number_format($oldTotal / 100, 2) . '.');
            abort_if(!$changes, 422, 'No changes to save.');

            DB::table('van_sale_payment_details')->where('id', $payment->id)
                ->update(array_map(fn ($c) => $c['value'], $changes));
            $after = DB::table('van_sale_payment_details')->where('id', $payment->id)->first();

            $editId = DB::table('order_edits')->insertGetId([
                'company_id' => $company,
                'dealer_id' => $dealer,
                'order_id' => $orderId,
                'edited_by' => $userId,
                'edited_at' => now(),
                'ip' => $ip,
                'before_json' => json_encode(['payment' => $payment]),
                'after_json' => json_encode(['payment' => $after]),
            ]);

            foreach ($changes as $col => $c) {
                DB::table('order_edit_logs')->insert([
                    'order_edit_id' => $editId,
                    'action' => 'edit',
                    'revert_id' => null,
                    'table_name' => 'van_sale_payment_details',
                    'row_id' => (string) $payment->id,
                    'field_name' => $col,
                    'old_value' => (string) $payment->$col,
                    'new_value' => $c['value'],
                    'created_at' => now(),
                ]);
            }

            $log = (array) $after;
            unset($log['id']);
            $log['payment_id'] = $payment->id;
            $log['amount'] = 0;
            foreach (self::PAY_COLS as $col) {
                $log[$col] = $changes[$col]['delta'] ?? 0;
            }
            $log['adujment_amount'] = 0;
            $log['flag'] = 'order_edit';
            $log['updated_by'] = $userId;
            $log['updated_at'] = now();
            DB::table('van_sale_payment_details_log')->insert($log);
        });

        return response()->json(['status' => true, 'message' => 'Payment updated successfully.']);
    }

    public function sfaUpdate(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) ($request->user()->id ?? 0);
        $ip = $request->ip();

        $data = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.fulfilled_qty' => 'required|numeric|min:0',
            'lines.*.fulfilled_cases' => 'required|numeric|min:0',
            'payment' => 'sometimes|array',
            'payment.cash' => 'nullable|numeric|min:0',
            'payment.online' => 'nullable|numeric|min:0',
            'payment.cheque' => 'nullable|numeric|min:0',
            'payment.other' => 'nullable|numeric|min:0',
        ]);

        $result = app(OrderEditService::class)->sfaUpdate([
            'order_id' => $orderId,
            'dealer_id' => $dealer,
            'company_id' => $company,
            'user_id' => $userId,
            'ip' => $ip,
            'lines' => $data['lines'],
            'payment' => $data['payment'] ?? null,
        ]);

        return response()->json($result);
    }
    public function vanSaleUpdate(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) ($request->user()->id ?? 0);
        $ip = $request->ip();

        $data = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.quantity' => 'nullable|numeric|min:0',
            'lines.*.case_quantity' => 'nullable|numeric|min:0',
            'lines.*.scheme_qty' => 'nullable|numeric|min:0',
            'lines.*.rate' => 'nullable|numeric|min:0',
            'lines.*.case_rate' => 'nullable|numeric|min:0',
            'retailer_id' => 'nullable|integer',
            'order_by' => 'nullable|integer',
            'payment' => 'sometimes|array',
            'payment.cash' => 'nullable|numeric|min:0',
            'payment.online' => 'nullable|numeric|min:0',
            'payment.cheque' => 'nullable|numeric|min:0',
            'payment.other' => 'nullable|numeric|min:0',
        ]);

        $result = app(OrderEditService::class)->vanSaleUpdate([
            'order_id' => $orderId,
            'dealer_id' => $dealer,
            'company_id' => $company,
            'user_id' => $userId,
            'ip' => $ip,
            'lines' => $data['lines'],
            'retailer_id' => $data['retailer_id'] ?? null,
            'payment' => $data['payment'] ?? null,
        ], function ($pid) use ($data) {
            foreach ($data['lines'] as $l) {
                if ((int) ($l['product_id'] ?? 0) === (int) $pid) {
                    return [(float) ($l['rate'] ?? 0), (float) ($l['case_rate'] ?? 0)];
                }
            }
            return [0, 0];
        });

        return response()->json($result);
    }
    public function vanLoadUpdate(Request $request, string $vanSaleOrderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) ($request->user()->id ?? 0);
        $ip = $request->ip();

        $result = app(\App\Services\OrderEditService::class)->vanLoadUpdate([
            'van_sale_order_id' => $vanSaleOrderId,
            'dealer_id'         => $dealer,
            'company_id'        => $company,
            'user_id'           => $userId,
            'ip'                => $ip,
            'lines'             => $request->input('lines', []),
        ]);

        return response()->json($result);
    }

    public function revertRetailerWiseSale(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $userId = (int) ($request->user()->id ?? 0);
        $ip = $request->ip();

        $reason = $request->input('reason');
        if (!$reason) {
            return $this->fail('Revert reason is required.');
        }

        $result = app(OrderEditService::class)->revert([
            'order_id' => $orderId,
            'dealer_id' => $dealer,
            'company_id' => $company,
            'user_id' => $userId,
            'ip' => $ip,
            'reason' => $reason,
        ]);

        return response()->json($result);
    }

    

    private function paymentBlockReason(object $order, ?object $payment): ?string
    {
        if (!$payment) return 'This order has no payment to edit.';
        if (\Carbon\Carbon::parse($order->date)->lt(now()->subDays(45)->startOfDay())) {
            return 'Orders older than 45 days cannot be edited.';
        }
        $edited = DB::table('order_edits')
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->order_id)
            ->exists();

        return $edited ? 'This order has already been edited once.' : null;
    }

    // public function retailerWiseSaleEditData(Request $request, string $orderId)
    // {
    //     ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

    //     $order = DB::table('user_sales_order')
    //         ->where('order_id', $orderId)->where('dealer_id', $dealer)->where('company_id', $company)
    //         ->first();
    //     abort_if(!$order, 404, 'Order not found.');

    //     $extra = DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->first();
    //     $vanSaleOrderId = (string) ($extra->van_sale_order_id ?? '');
    //     $isVanSale = $vanSaleOrderId !== '' && $vanSaleOrderId !== '0';

    //     $fulfillmentOrder = DB::table('fullfillment_order')->where('order_id', $orderId)->first();
    //     $fullfilmentType = (int) ($fulfillmentOrder->fullfilment_type ?? 0);
    //     $orderType = $isVanSale || $fullfilmentType === 1 ? 'van' : 'sfa';

    //     $payment = DB::table('van_sale_payment_details')
    //         ->where('order_id', $orderId)->where('company_id', $company)
    //         ->first();
    //     $reason = $this->paymentBlockReason($order, $payment);

    //     $amounts = [];
    //     foreach (self::PAY_COLS as $mode => $col) {
    //         $amounts[$mode] = round((float) ($payment->$col ?? 0), 2);
    //     }

    //     // ── SFA product lines (ordered vs fulfilled) ─────────────────────
    //     $productLines = [];
    //     $sfaEditable = false;
    //     $sfaReason = null;
    //     if ($orderType === 'sfa') {
    //         $sfaEditable = $reason === null; // 45-day + one-edit
    //         if (!$sfaEditable) {
    //             $sfaReason = $reason;
    //         }
    //         $fulfillmentRowExists = (bool) $fulfillmentOrder;
    //         if (!$fulfillmentRowExists) {
    //             $sfaEditable = false;
    //             $sfaReason = 'No fulfilment row for this order. Nothing to edit.';
    //         }

    //         $ordered = DB::table('user_sales_order_details as sod')
    //             ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
    //             ->where('sod.order_id', $orderId)
    //             ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity as ordered_qty', 'sod.case_quantity as ordered_cases', 'cp.quantity_per_case as qpc')
    //             ->orderBy('sod.id')->get();

    //         $current = DB::table('fullfillment_order_details')
    //             ->where('order_id', $orderId)->get()->keyBy('product_id');

    //         foreach ($ordered as $d) {
    //             $pid = (int) $d->product_id;
    //             $cur = $current[$pid] ?? null;
    //             $productLines[] = [
    //                 'product_id' => $pid,
    //                 'product_name' => $d->product_name,
    //                 'ordered_qty' => (float) $d->ordered_qty,
    //                 'ordered_cases' => (float) $d->ordered_cases,
    //                 'quantity_per_case' => (float) ($d->qpc ?? 0),
    //                 'fulfilled_qty' => $cur ? (float) ($cur->product_fullfiment_qty ?? 0) : 0,
    //                 'fulfilled_cases' => $cur ? (float) ($cur->product_fullfiment_cases ?? 0) : 0,
    //             ];
    //         }
    //     }

    //     // ── Van Sale product lines (editable qty/cases/scheme/rate/case_rate) ──
    //     $vanProductLines = [];
    //     $vanEditable = false;
    //     $vanReason = null;
    //     if ($orderType === 'van') {
    //         $vanEditable = $reason === null; // 45-day + one-edit
    //         if (!$vanEditable) {
    //             $vanReason = $reason;
    //         }
    //         $ordered = DB::table('user_sales_order_details as sod')
    //             ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
    //             ->where('sod.order_id', $orderId)
    //             ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity', 'sod.case_quantity',
    //                 'sod.scheme_qty', 'sod.rate', 'sod.case_rate', 'cp.quantity_per_case as qpc')
    //             ->orderBy('sod.id')->get();

    //         $loadDetails = DB::table('ss_van_sales_order_details')
    //             ->where('order_id', $vanSaleOrderId)
    //             ->where('company_id', $company)
    //             ->get()->keyBy('product_id');

    //         foreach ($ordered as $d) {
    //             $pid = (int) $d->product_id;
    //             $loadCase = $loadDetails[$pid] ?? null;
    //             $vanProductLines[] = [
    //                 'product_id' => $pid,
    //                 'product_name' => $d->product_name,
    //                 'quantity' => (float) $d->quantity,
    //                 'case_quantity' => (float) $d->case_quantity,
    //                 'scheme_qty' => (float) $d->scheme_qty,
    //                 'rate' => (float) $d->rate,
    //                 'case_rate' => (float) $d->case_rate,
    //                 'quantity_per_case' => (float) ($d->qpc ?? 0),
    //                 'load_cases_remaining' => $loadCase ? (float) $loadCase->cases : 0,
    //             ];
    //         }
    //     }

    //     // ── Retailer options for dropdown ─────────────────────────────────
    //     $retailers = DB::table('retailer')
    //         ->join('dealer_location_rate_list', 'dealer_location_rate_list.location_id', '=', 'retailer.location_id')
    //         ->where('dealer_location_rate_list.dealer_id', $dealer)
    //         ->where('retailer.company_id', $company)
    //         ->select('retailer.id', 'retailer.name')
    //         ->groupBy('retailer.id', 'retailer.name')
    //         ->orderBy('retailer.name')
    //         ->get();

    //     $curRetailer = $order->retailer_id
    //         ? DB::table('retailer')->where('id', $order->retailer_id)->where('company_id', $company)->first(['id', 'name'])
    //         : null;
    //     if ($curRetailer && !$retailers->contains(fn ($r) => (int) $r->id === (int) $curRetailer->id)) {
    //         $retailers->push($curRetailer);
    //     }

    //     return $this->ok([
    //         'order_id' => $orderId,
    //         'order_type' => $orderType,
    //         'editable' => $reason === null,
    //         'reason' => $reason,
    //         'sfa_editable' => $sfaEditable,
    //         'sfa_reason' => $sfaReason,
    //         'van_editable' => $vanEditable,
    //         'van_reason' => $vanReason,
    //         'retailer_id' => (int) ($order->retailer_id ?? 0),
    //         'van_retailers' => $retailers,
    //         'van_product_lines' => $vanProductLines,
    //         'payment' => $amounts,
    //         'product_lines' => $productLines,
    //     ]);
    // }

    public function retailerWiseSaleEditData(Request $request, string $orderId)
    {
        $logCtx = [
            'order_id' => $orderId,
            'user_id'  => $request->user()?->id ?? null,
        ];

        \Log::info('[retailerWiseSaleEditData] START', array_merge($logCtx, [
            'request_all' => $request->all(),
        ]));

        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        \Log::info('[retailerWiseSaleEditData] Scope resolved', array_merge($logCtx, [
            'dealer_id'  => $dealer,
            'company_id' => $company,
        ]));

        $order = DB::table('user_sales_order')
            ->where('order_id', $orderId)->where('dealer_id', $dealer)->where('company_id', $company)
            ->first();

        \Log::info('[retailerWiseSaleEditData] Order lookup', array_merge($logCtx, [
            'found'       => (bool) $order,
            'retailer_id' => $order->retailer_id ?? null,
            'dealer_id'   => $order->dealer_id   ?? null,
            'company_id'  => $order->company_id  ?? null,
            'date'        => $order->date        ?? null,
        ]));

        abort_if(!$order, 404, 'Order not found.');

        $extra = DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->first();
        $vanSaleOrderId = (string) ($extra->van_sale_order_id ?? '');
        $isVanSale = $vanSaleOrderId !== '' && $vanSaleOrderId !== '0';

        \Log::info('[retailerWiseSaleEditData] Extra details', array_merge($logCtx, [
            'extra_found'       => (bool) $extra,
            'van_sale_order_id' => $vanSaleOrderId,
            'is_van_sale'       => $isVanSale,
        ]));

        $fulfillmentOrder = DB::table('fullfillment_order')->where('order_id', $orderId)->first();
        $fullfilmentType = (int) ($fulfillmentOrder->fullfilment_type ?? 0);
        $orderType = $isVanSale || $fullfilmentType === 1 ? 'van' : 'sfa';

        \Log::info('[retailerWiseSaleEditData] Fulfillment / order type', array_merge($logCtx, [
            'fulfillment_order_found' => (bool) $fulfillmentOrder,
            'fullfilment_type'        => $fullfilmentType,
            'order_type'              => $orderType,
        ]));

        $payment = DB::table('van_sale_payment_details')
            ->where('order_id', $orderId)->where('company_id', $company)
            ->first();
        $reason = $this->paymentBlockReason($order, $payment);

        \Log::info('[retailerWiseSaleEditData] Payment + block reason', array_merge($logCtx, [
            'payment_found' => (bool) $payment,
            'reason'        => $reason,
        ]));

        $amounts = [];
        foreach (self::PAY_COLS as $mode => $col) {
            $amounts[$mode] = round((float) ($payment->$col ?? 0), 2);
        }

        \Log::info('[retailerWiseSaleEditData] Payment amounts', array_merge($logCtx, [
            'amounts' => $amounts,
        ]));

        // ── SFA product lines (ordered vs fulfilled) ─────────────────────
        $productLines = [];
        $sfaEditable = false;
        $sfaReason = null;
        if ($orderType === 'sfa') {
            \Log::info('[retailerWiseSaleEditData] Entering SFA branch', $logCtx);

            $sfaEditable = $reason === null; // 45-day + one-edit
            if (!$sfaEditable) {
                $sfaReason = $reason;
            }
            $fulfillmentRowExists = (bool) $fulfillmentOrder;
            if (!$fulfillmentRowExists) {
                $sfaEditable = false;
                $sfaReason = 'No fulfilment row for this order. Nothing to edit.';
            }

            $ordered = DB::table('user_sales_order_details as sod')
                ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
                ->where('sod.order_id', $orderId)
                ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity as ordered_qty', 'sod.case_quantity as ordered_cases', 'cp.quantity_per_case as qpc')
                ->orderBy('sod.id')->get();

            $current = DB::table('fullfillment_order_details')
                ->where('order_id', $orderId)->get()->keyBy('product_id');

            \Log::info('[retailerWiseSaleEditData] SFA data fetched', array_merge($logCtx, [
                'ordered_count'       => $ordered->count(),
                'current_ff_count'    => $current->count(),
                'fulfillment_row'     => $fulfillmentRowExists,
                'sfa_editable'        => $sfaEditable,
                'sfa_reason'          => $sfaReason,
                'ordered_product_ids' => $ordered->pluck('product_id')->all(),
            ]));

            foreach ($ordered as $d) {
                $pid = (int) $d->product_id;
                $cur = $current[$pid] ?? null;
                $productLines[] = [
                    'product_id' => $pid,
                    'product_name' => $d->product_name,
                    'ordered_qty' => (float) $d->ordered_qty,
                    'ordered_cases' => (float) $d->ordered_cases,
                    'quantity_per_case' => (float) ($d->qpc ?? 0),
                    'fulfilled_qty' => $cur ? (float) ($cur->product_fullfiment_qty ?? 0) : 0,
                    'fulfilled_cases' => $cur ? (float) ($cur->product_fullfiment_cases ?? 0) : 0,
                ];
            }

            \Log::info('[retailerWiseSaleEditData] SFA product lines built', array_merge($logCtx, [
                'lines_count' => count($productLines),
            ]));
        }

        // ── Van Sale product lines (editable qty/cases/scheme/rate/case_rate) ──
        $vanProductLines = [];
        $vanEditable = false;
        $vanReason = null;
        if ($orderType === 'van') {
            \Log::info('[retailerWiseSaleEditData] Entering VAN branch', array_merge($logCtx, [
                'van_sale_order_id' => $vanSaleOrderId,
            ]));

            $vanEditable = $reason === null; // 45-day + one-edit
            if (!$vanEditable) {
                $vanReason = $reason;
            }

            $ordered = DB::table('user_sales_order_details as sod')
                ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
                ->where('sod.order_id', $orderId)
                ->select('sod.product_id', 'cp.name as product_name', 'sod.quantity', 'sod.case_quantity',
                    'sod.scheme_qty', 'sod.rate', 'sod.case_rate', 'cp.quantity_per_case as qpc')
                ->orderBy('sod.id')->get();

            $loadDetails = DB::table('ss_van_sales_order_details')
                ->where('order_id', $vanSaleOrderId)
                ->where('company_id', $company)
                ->get()->keyBy('product_id');

            \Log::info('[retailerWiseSaleEditData] VAN data fetched', array_merge($logCtx, [
                'ordered_count'    => $ordered->count(),
                'load_details_cnt' => $loadDetails->count(),
                'van_editable'     => $vanEditable,
                'van_reason'       => $vanReason,
                'ordered_product_ids' => $ordered->pluck('product_id')->all(),
                'load_product_ids'    => $loadDetails->keys()->all(),
            ]));

            foreach ($ordered as $d) {
                $pid = (int) $d->product_id;
                $loadCase = $loadDetails[$pid] ?? null;
                $vanProductLines[] = [
                    'product_id' => $pid,
                    'product_name' => $d->product_name,
                    'quantity' => (float) $d->quantity,
                    'case_quantity' => (float) $d->case_quantity,
                    'scheme_qty' => (float) $d->scheme_qty,
                    'rate' => (float) $d->rate,
                    'case_rate' => (float) $d->case_rate,
                    'quantity_per_case' => (float) ($d->qpc ?? 0),
                    'load_cases_remaining' => $loadCase ? (float) $loadCase->cases : 0,
                ];
            }

            \Log::info('[retailerWiseSaleEditData] VAN product lines built', array_merge($logCtx, [
                'lines_count' => count($vanProductLines),
            ]));
        }

        // ── Retailer options for dropdown ─────────────────────────────────
          // -- Order By (users mapped to login dealer) -----------------------------
        $orderById = (int) ($order->user_id ?? 0);
        $orderByUsers = DB::table('person')
            ->join('dealer_location_rate_list', 'dealer_location_rate_list.user_id', '=', 'person.id')
            ->whereIn('dealer_location_rate_list.dealer_id', [$dealer])
            ->join('person_login', 'person_login.person_id', '=', 'person.id')
            ->where('person.company_id', $company)
            ->where('person_login.status', 1)
            ->select(DB::raw("CONCAT_WS(' ', person.first_name, person.middle_name, person.last_name) as name"), 'person.id as id')
            ->pluck('name', 'id');

        // -- Retailer options for dropdown (filtered by selected order_by user) --
        $selectedUserId = $orderById;
        if ($selectedUserId > 0) {
            $retailers = DB::table('dealer_location_rate_list')
                ->join('retailer', 'retailer.location_id', '=', 'dealer_location_rate_list.location_id')
                ->whereIn('dealer_location_rate_list.user_id', [$selectedUserId])
                ->where('dealer_location_rate_list.company_id', $company)
                ->where('retailer.status', 1)
                ->pluck('retailer.name', 'retailer.id')
                ->unique()
                ->map(fn ($name, $id) => (object) ['id' => $id, 'name' => $name])
                ->values();
        } else {
            $retailers = DB::table('retailer')
                ->join('dealer_location_rate_list', 'dealer_location_rate_list.location_id', '=', 'retailer.location_id')
                ->where('dealer_location_rate_list.dealer_id', $dealer)
                ->where('retailer.company_id', $company)
                ->select('retailer.id', 'retailer.name')
                ->groupBy('retailer.id', 'retailer.name')
                ->orderBy('retailer.name')
                ->get();
        }

        $curRetailer = $order->retailer_id
            ? DB::table('retailer')->where('id', $order->retailer_id)->where('company_id', $company)->first(['id', 'name'])
            : null;
        if ($curRetailer && !$retailers->contains(fn ($r) => (int) $r->id === (int) $curRetailer->id)) {
            $retailers->push($curRetailer);
        }

        \Log::info('[retailerWiseSaleEditData] Retailers dropdown built', array_merge($logCtx, [
            'retailers_count'    => $retailers->count(),
            'current_retailer'   => $curRetailer ? ['id' => $curRetailer->id, 'name' => $curRetailer->name] : null,
            'current_retailer_in_list' => $retailers->contains(fn ($r) => (int) $r->id === (int) ($order->retailer_id ?? 0)),
            'order_by'           => $orderById,
            'order_by_users_cnt' => $orderByUsers->count(),
        ]));

        $responsePayload = [
            'order_id' => $orderId,
            'order_type' => $orderType,
            'editable' => $reason === null,
            'reason' => $reason,
            'sfa_editable' => $sfaEditable,
            'sfa_reason' => $sfaReason,
            'van_editable' => $vanEditable,
            'van_reason' => $vanReason,
            'order_by' => $orderById,
            'order_by_users' => $orderByUsers,            'retailer_id' => (int) ($order->retailer_id ?? 0),
            'van_retailers' => $retailers,
            'van_product_lines' => $vanProductLines,
            'payment' => $amounts,
            'product_lines' => $productLines,
        ];

        \Log::info('[retailerWiseSaleEditData] END - returning payload', array_merge($logCtx, [
            'order_type'         => $orderType,
            'editable'           => $responsePayload['editable'],
            'reason'             => $reason,
            'product_lines_cnt'  => count($productLines),
            'van_product_lines_cnt' => count($vanProductLines),
            'van_retailers_cnt'  => $retailers->count(),
            'payment'            => $amounts,
        ]));

        return $this->ok($responsePayload);
    }
    public function retailerWise(Request $request)
    {
['dealer_id' => $dealer] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $filters = [
            'retailer_ids' => $request->input('retailer_ids'),
            'sku_ids' => $request->input('sku_ids'),
            'order_type' => $request->input('order_type'),
            'order_by_ids' => $request->input('order_by_ids'),
        ];

        $orders = $this->retailerOrders($dealer, $from, $to, $filters);
        if ($orders->isEmpty()) return $this->ok([]);
        $ids = $orders->pluck('order_id')->all();

        $details = $this->orderDetails($ids);
        $payments = $this->payments($ids);
        $fulfilment = DB::table('fullfillment_order_details')
            ->whereIn('order_id', $ids)
            ->groupBy('order_id')
            ->select('order_id',
                DB::raw('SUM(product_fullfiment_cases) as cases'),
                DB::raw('SUM(product_fullfiment_scheme_cases) as scheme'),
                DB::raw('SUM(product_value) as value'))
            ->get()->keyBy('order_id');
        $seniors = $this->seniors($orders->pluck('user_id')->all());

        $products = [];
        $rows = [];
        foreach ($orders as $o) {
            if (!isset($details[$o->order_id])) continue;
            $rid = $o->retailer_id;
            $rows[$rid] ??= [
                'retailer_id' => $rid,
                'retailer_name' => $o->retailer_name,
                'contact_person' => $o->contact_per_name,
                'contact_no' => $o->contact_no,
                'beat_name' => $o->beat_name,
                'db_name' => $o->db_name,
                'qty' => [],
                'fulfilled_cases' => 0, 'fulfilled_scheme' => 0, 'fulfilled_value' => 0, 'discount' => 0,
                'cash' => 0, 'online' => 0, 'cheque' => 0, 'credit' => 0, 'adjustment' => 0,
                'image' => $o->image_name,
                'se' => [], 'so' => [],
                'channel' => $o->channel,
            ];
            foreach ($details[$o->order_id] as $d) {
                $qty = (float) $d->case_quantity + ($d->qpc > 0 ? $d->quantity / $d->qpc : 0);
                $rows[$rid]['qty'][$d->product_id] = ($rows[$rid]['qty'][$d->product_id] ?? 0) + $qty;
                $rows[$rid]['discount'] += (float) $d->discount;
                $products[$d->product_id] = $d->sku;
            }
            if ($ful = $fulfilment[$o->order_id] ?? null) {
                $rows[$rid]['fulfilled_cases'] += (float) $ful->cases;
                $rows[$rid]['fulfilled_scheme'] += (float) $ful->scheme;
                $rows[$rid]['fulfilled_value'] += (float) $ful->value;
            }
            if ($pay = $payments[$o->order_id] ?? null) {
                foreach (['cash', 'online', 'cheque', 'credit', 'adjustment'] as $f) {
                    $rows[$rid][$f] += (float) $pay->$f;
                }
            }
            $rows[$rid]['se'] += $seniors[$o->user_id]['se'];
            $rows[$rid]['so'] += $seniors[$o->user_id]['so'];
        }

        ksort($products);
        return $this->ok([
            'products' => collect($products)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'rows' => array_values(array_map(fn ($r) => array_merge($r, [
                'qty' => array_map(fn ($q) => round($q, 2), $r['qty']),
                'collection' => $r['cash'] + $r['online'] + $r['cheque'] + $r['adjustment'],
                'outstanding' => $r['credit'],
                'se' => implode(', ', $r['se']),
                'so' => implode(', ', $r['so']),
            ]), $rows)),
        ]);
    }

    private function retailerOrders(int $dealer, string $from, string $to, array $filters = [])
    {
        $q = DB::table('user_sales_order as o')
            ->join('retailer as r', 'r.id', '=', 'o.retailer_id')
            ->leftJoin('dealer as d', 'd.id', '=', 'o.dealer_id')
            ->leftJoin('location_7 as l', 'l.id', '=', 'r.location_id')
            ->leftJoin('location_6 as l6', 'l6.id', '=', 'l.location_6_id')
            ->leftJoin('user_sales_order_extra_details as e', 'e.order_id', '=', 'o.order_id')
            ->where('o.dealer_id', $dealer)
            ->whereBetween('o.date', [$from, $to]);

        if (!empty($filters['retailer_ids'])) {
            $ids = array_filter(array_map('trim', explode(',', (string) $filters['retailer_ids'])));
            if (!empty($ids)) $q->whereIn('o.retailer_id', $ids);
        }
        if (!empty($filters['order_type'])) {
            $types = array_filter(array_map('trim', explode(',', (string) $filters['order_type'])));
            if (!empty($types)) {
                $q->where(function ($sub) use ($types) {
                    foreach ($types as $t) {
                        if ($t === 'Ready Order') {
                            $sub->orWhereNotNull('e.van_sale_order_id');
                        } elseif ($t === 'SFA Order') {
                            $sub->orWhereNull('e.van_sale_order_id');
                        }
                    }
                });
            }
        }
        if (!empty($filters['order_by_ids'])) {
            $ids = array_filter(array_map('trim', explode(',', (string) $filters['order_by_ids'])));
            if (!empty($ids)) $q->whereIn('o.user_id', $ids);
        }

        return $q->orderBy('o.date')->orderBy('o.time')
            ->select('o.order_id', 'o.date', 'o.user_id', 'o.image_name', 'o.remarks', 'o.discount',
                DB::raw('CAST(o.retailer_id AS CHAR) as retailer_id'),
                'r.name as retailer_name', 'r.contact_per_name',
                DB::raw("COALESCE(NULLIF(r.landline, ''), r.other_numbers) as contact_no"),
                'r.created_by_person_id', 'r.created_on', 'r.retailer_status',
                'l.name as beat_name', 'l6.name as channel', 'd.name as db_name', 'e.van_sale_order_id')
            ->get();
    }

    private function orderDetails(array $ids)
    {
        return DB::table('user_sales_order_details as sod')
            ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
            ->leftJoin('catalog_2 as c2', 'c2.id', '=', 'cp.catalog_id')
            ->leftJoin('catalog_1 as c1', 'c1.id', '=', 'c2.catalog_1_id')
            ->leftJoin('catalog_0 as c0', 'c0.id', '=', 'c1.catalog_0_id')
            ->whereIn('sod.order_id', $ids)
            ->orderBy('sod.id')
            ->select('sod.order_id', 'sod.product_id', 'c0.name as classification', 'c1.name as category', 'c2.name as product',
                'cp.name as sku', 'cp.quantity_per_case as qpc', 'sod.case_quantity', 'sod.case_rate', 'sod.rate', 'sod.quantity',
                'sod.scheme_qty', 'sod.product_discount as discount')
            ->get()->groupBy('order_id')->map->values();
    }

    private function payments(array $ids)
    {
        return DB::table('van_sale_payment_details')
            ->whereIn('order_id', $ids)
            ->groupBy('order_id')
            ->select('order_id',
                DB::raw('SUM(amount) as amount'),
                DB::raw('SUM(cash_amount) as cash'),
                DB::raw('SUM(online_amount) as online'),
                DB::raw('SUM(credit_amount) as credit'),
                DB::raw('SUM(cheque_amount) as cheque'),
                DB::raw('SUM(other_amount) as other'),
                DB::raw('SUM(adujment_amount) as adjustment'))
            ->get()->keyBy('order_id');
    }

    private function names(array $ids): array
    {
        return DB::table('person')
            ->whereIn('id', array_unique(array_filter($ids)))
            ->pluck(DB::raw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name)"), 'id')
            ->all();
    }

    private function seniors(array $userIds): array
    {
        $people = [];
        $find = function ($id) use (&$people) {
            return $people[$id] ??= DB::table('person')->where('id', $id)
                ->select('person_id_senior', 'role_id', DB::raw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name) as name"))
                ->first();
        };

        $out = [];
        foreach (array_unique($userIds) as $uid) {
            $out[$uid] = ['se' => [], 'so' => []];
            $seen = [$uid => true];
            $id = $find($uid)->person_id_senior ?? 0;
            while ($id && !isset($seen[$id]) && ($p = $find($id))) {
                $seen[$id] = true;
                if ((int) $p->role_id === 2958) $out[$uid]['se'][$id] = $p->name;
                if ((int) $p->role_id === 2957) $out[$uid]['so'][$id] = $p->name;
                $id = $p->person_id_senior;
            }
        }
        return $out;
    }

    private function extractInvoiceNo(string $remarks): string
    {
        $remarks = trim($remarks);
        if ($remarks === '') {
            return '';
        }
        // Invoice number format from getInvoiceNo(): vehicleCode + dmy(6 digits) + sequence(4 digits)
        // e.g. AL07401912260001 (alphanumeric prefix + exactly 10 digits at end)
        if (preg_match('/^[A-Z0-9]{4,}\d{10}$/i', strtoupper($remarks))) {
            return $remarks;
        }
        return '';
    }
}
