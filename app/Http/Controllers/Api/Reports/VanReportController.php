<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Reports\Concerns\ReportFilterTrait;
use App\Secondary_Sale;
use App\VanSalesOrder;
use App\VanSalesOrderDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class VanReportController extends Controller
{
    use ReportFilterTrait;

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

    public function vanSales(Request $request)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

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

    public function retailerWiseSales(Request $request)
    {
        ['dealer_id' => $dealer] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $orders = $this->retailerOrders($dealer, $from, $to);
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
    private function getDealerProductRate(int $dealerId, int $companyId, int $productId): array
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

    public function updateRetailerWiseSale(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $user = $request->user();

        // ── LOG: Entry with payload summary (no raw dump) ─────────────
        $linesIn = is_array($request->input('lines')) ? $request->input('lines') : [];
        \Log::info('[updateSale] START', [
            'dealer_id'    => $dealer,
            'company_id'   => $company,
            'order_id'     => $orderId,
            'user_id'      => $user->id ?? null,
            'ip'           => $request->ip(),
            'payload'      => [
                'retailer_id' => $request->input('retailer_id'),
                'user_id'     => $request->input('user_id'),
                'discount'    => $request->input('discount'),
                'cash'        => $request->input('cash'),
                'online'      => $request->input('online'),
                'cheque'      => $request->input('cheque'),
                'other'       => $request->input('other'),
                'lines_count' => count($linesIn),
            ],
        ]);

        $tStart = microtime(true);

        // 1. Validate order exists
        $order = DB::table('user_sales_order')
            ->where('order_id', $orderId)
            ->where('dealer_id', $dealer)
            ->where('company_id', $company)
            ->first();

        if (!$order) {
            \Log::warning('[updateSale] Order not found', ['order_id' => $orderId, 'dealer_id' => $dealer, 'company_id' => $company]);
            return $this->fail('Order not found.', 404, [
                'field' => 'order_id',
                'how_to_fix' => 'Verify the order ID and try again.',
            ]);
        }

        \Log::info('[updateSale] Order loaded', [
            'order_id'         => $order->order_id,
            'retailer_id'      => $order->retailer_id,
            'user_id'          => $order->user_id,
            'discount'         => $order->discount,
            'total_sale_value' => $order->total_sale_value,
            'amount'           => $order->amount,
            'date'             => $order->date,
        ]);

        // 2. Check 45-day window
        $orderDate = \Carbon\Carbon::parse($order->date);
        $daysOld   = $orderDate->diffInDays(now(), true);
        if ($daysOld > 45) {
            \Log::warning('[updateSale] Order older than 45 days', ['order_id' => $orderId, 'days_old' => $daysOld]);
            return $this->fail('Order is older than 45 days and cannot be edited.', 422, [
                'field' => 'date',
                'how_to_fix' => 'Only orders placed within 45 days can be edited.',
            ]);
        }

        // 3. Check not already edited
        $existingEdit = DB::table('order_edits')
            ->where('company_id', $company)
            ->where('order_id', $orderId)
            ->first();
        if ($existingEdit) {
            \Log::warning('[updateSale] Already edited', ['order_id' => $orderId, 'edit_id' => $existingEdit->id]);
            return $this->fail('Order has already been edited.', 422, [
                'code' => 'ALREADY_EDITED',
                'field' => 'order_id',
                'how_to_fix' => 'An order can only be edited once.',
            ]);
        }

        // 4. Submitted data
        $data  = $request->all();
        $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

        // Retailer / Order By safety
        $submittedRetailerId = (int) ($data['retailer_id'] ?? $order->retailer_id);
        if ($submittedRetailerId <= 0) {
            \Log::warning('[updateSale] Invalid retailer_id', ['order_id' => $orderId, 'retailer_id' => $data['retailer_id'] ?? null]);
            return $this->fail('Retailer is required.', 422, [
                'field' => 'retailer_id',
                'how_to_fix' => 'Select a valid retailer.',
            ]);
        }
        $submittedUserId = (int) ($data['user_id'] ?? $order->user_id);
        if ($submittedUserId <= 0) {
            \Log::warning('[updateSale] Invalid user_id', ['order_id' => $orderId, 'user_id' => $data['user_id'] ?? null]);
            return $this->fail('Order By user is required.', 422, [
                'field' => 'user_id',
                'how_to_fix' => 'Select a valid Order By user.',
            ]);
        }

        // Discount validation
        $discountInput = $data['discount'] ?? null;
        if ($discountInput === null || $discountInput === '') {
            $newDiscount = (float) $order->discount;
        } elseif (!is_numeric($discountInput)) {
            \Log::warning('[updateSale] Invalid discount', ['order_id' => $orderId, 'discount' => $discountInput]);
            return $this->fail('Discount must be a valid number.', 422, [
                'field' => 'discount',
                'how_to_fix' => 'Enter a valid non-negative discount.',
            ]);
        } else {
            $newDiscount = (float) $discountInput;
            if ($newDiscount < 0) {
                \Log::warning('[updateSale] Negative discount', ['order_id' => $orderId, 'discount' => $newDiscount]);
                return $this->fail('Discount cannot be negative.', 422, [
                    'field' => 'discount',
                    'how_to_fix' => 'Enter a non-negative discount.',
                ]);
            }
        }

        // Payment mode amounts
        $cash   = (float) ($data['cash'] ?? 0);
        $online = (float) ($data['online'] ?? 0);
        $cheque = (float) ($data['cheque'] ?? 0);
        $other  = (float) ($data['other'] ?? 0);
        foreach (['cash' => $cash, 'online' => $online, 'cheque' => $cheque, 'other' => $other] as $mode => $amount) {
            if (!is_finite($amount) || $amount < 0) {
                \Log::warning('[updateSale] Invalid payment amount', ['order_id' => $orderId, 'mode' => $mode, 'amount' => $amount]);
                return $this->fail("Invalid $mode amount.", 422, [
                    'field' => 'payment.' . $mode,
                    'how_to_fix' => 'Enter a non-negative numeric amount.',
                ]);
            }
        }

        // 5. Validate lines
        $productIds = array_column($lines, 'product_id');
        if (count($productIds) !== count(array_unique($productIds))) {
            \Log::warning('[updateSale] Duplicate SKU', ['order_id' => $orderId, 'product_ids' => $productIds]);
            return $this->fail('Duplicate SKU in order.', 422, [
                'field' => 'lines',
                'how_to_fix' => 'Remove duplicate products from the order.',
            ]);
        }

        $validatedLines = [];
        foreach ($lines as $index => $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            if (!$productId) {
                \Log::warning('[updateSale] Invalid product at line', ['order_id' => $orderId, 'index' => $index]);
                return $this->fail('Invalid product at line ' . ($index + 1) . '.', 422, [
                    'field' => "lines.{$index}.product_id",
                    'how_to_fix' => 'Select a valid product.',
                ]);
            }
            $product = DB::table('catalog_product')
                ->where('id', $productId)
                ->where('company_id', $company)
                ->where('status', 1)
                ->first(['id', 'name', 'quantity_per_case']);
            if (!$product) {
                \Log::warning('[updateSale] Product not found / inactive', ['order_id' => $orderId, 'product_id' => $productId]);
                return $this->fail('Product not found or not active for your company.', 422, [
                    'field' => "lines.{$index}.product_id",
                    'how_to_fix' => 'Select a product active for your company.',
                ]);
            }

            $orderQty = (int) ($line['order_qty'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);
            $freeQty  = (int) ($line['free_qty'] ?? 0);
            $rate     = (float) ($line['rate'] ?? 0);
            $caseRate = (float) ($line['case_rate'] ?? 0);

            if ($orderQty < 0 || $quantity < 0 || $freeQty < 0) {
                \Log::warning('[updateSale] Negative quantity', ['order_id' => $orderId, 'product_id' => $productId, 'line' => $line]);
                return $this->fail('Quantity cannot be negative.', 422, [
                    'field' => "lines.{$index}",
                    'product_id' => $productId,
                    'how_to_fix' => 'Enter non-negative quantities.',
                ]);
            }
            if (!is_finite($rate) || !is_finite($caseRate) || $rate < 0 || $caseRate < 0) {
                \Log::warning('[updateSale] Invalid rate', ['order_id' => $orderId, 'product_id' => $productId, 'rate' => $rate, 'case_rate' => $caseRate]);
                return $this->fail('Invalid rate.', 422, [
                    'field' => "lines.{$index}",
                    'product_id' => $productId,
                    'how_to_fix' => 'Enter valid non-negative Pcs and Case rates.',
                ]);
            }

            $validatedLines[] = [
                'index'      => $index,
                'detail_id'  => (int) ($line['detail_id'] ?? 0),
                'product_id' => $productId,
                'sku'        => $line['sku'] ?? '',
                'order_qty'  => $orderQty,
                'quantity'   => $quantity,
                'free_qty'   => $freeQty,
                'rate'       => $rate,
                'case_rate'  => $caseRate,
            ];
        }

        \Log::info('[updateSale] Lines validated', [
            'order_id'      => $orderId,
            'lines_count'   => count($validatedLines),
            'submitted_discount' => $newDiscount,
            'submitted_retailer' => $submittedRetailerId,
            'submitted_user'     => $submittedUserId,
        ]);

        // 13. Van info
        $vanOrderId = null;
        $extra = DB::table('user_sales_order_extra_details')->where('order_id', $orderId)->first();
        if ($extra && !empty($extra->van_sale_order_id)) {
            $vanOrderId = $extra->van_sale_order_id;
        }

        \Log::info('[updateSale] Van info', ['order_id' => $orderId, 'van_sale_order_id' => $vanOrderId]);

        // 14. Execute transaction
        try {
            $txnSummary = null;

            DB::transaction(function () use (
                $orderId, $dealer, $company, $user, $request,
                $validatedLines, $newDiscount, $cash, $online, $cheque, $other,
                $vanOrderId, $data, $submittedRetailerId, $submittedUserId,
                &$txnSummary
            ) {
                \Log::info('[updateSale] Txn START', ['order_id' => $orderId]);

                // Locked order
                $order = DB::table('user_sales_order')
                    ->where('order_id', $orderId)
                    ->where('dealer_id', $dealer)
                    ->where('company_id', $company)
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    throw new \RuntimeException('ORDER_NOT_FOUND');
                }

                // Re-check already edited
                $existingEdit = DB::table('order_edits')
                    ->where('company_id', $company)
                    ->where('order_id', $orderId)
                    ->first();
                if ($existingEdit) {
                    throw new \RuntimeException('ALREADY_EDITED');
                }

                $currentDetails = DB::table('user_sales_order_details')
                    ->where('order_id', $orderId)
                    ->where('company_id', $company)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $currentPayment = DB::table('van_sale_payment_details')
                    ->where('order_id', $orderId)
                    ->where('company_id', $company)
                    ->lockForUpdate()
                    ->first();

                $currentExtra = DB::table('user_sales_order_extra_details')
                    ->where('order_id', $orderId)
                    ->first();

                \Log::info('[updateSale] Locked state', [
                    'order_id'          => $orderId,
                    'order_retailer'    => $order->retailer_id,
                    'order_user'        => $order->user_id,
                    'order_discount'    => $order->discount,
                    'order_total_sale'  => $order->total_sale_value,
                    'details_count'     => $currentDetails->count(),
                    'has_payment'       => (bool) $currentPayment,
                    'payment_amount'    => $currentPayment->amount ?? null,
                    'payment_cash'      => $currentPayment->cash_amount ?? null,
                    'payment_online'    => $currentPayment->online_amount ?? null,
                    'payment_cheque'    => $currentPayment->cheque_amount ?? null,
                    'payment_adj'       => $currentPayment->adujment_amount ?? null,
                    'payment_credit'    => $currentPayment->credit_amount ?? null,
                ]);

                // Company 309 retailer lock
                if ($company === 309 && $currentPayment && $submittedRetailerId !== (int) $order->retailer_id) {
                    \Log::warning('[updateSale] Company 309 retailer blocked', [
                        'order_id'         => $orderId,
                        'old_retailer'     => $order->retailer_id,
                        'submitted_retailer' => $submittedRetailerId,
                    ]);
                    throw new \RuntimeException('COMPANY_309_RETAILER_BLOCKED');
                }

                // Calculate Original Order Value from locked original detail records
                // Formula: SUM(rate × quantity[pcs] + case_rate × case_quantity[order_qty])
                $oldOrderValue = 0;
                foreach ($currentDetails as $detail) {
                    $oldOrderValue += round(
                        (float) $detail->rate * (int) $detail->quantity +
                        (float) $detail->case_rate * (int) $detail->case_quantity,
                        2
                    );
                }
                $oldNetValue = round($oldOrderValue - (float) $order->discount, 2);
                $newOrderValue = 0;
                foreach ($validatedLines as $line) {
                    $newOrderValue += round(
                        $line['rate'] * $line['quantity'] +
                        $line['case_rate'] * $line['order_qty'],
                        2
                    );
                }
                $newNetValue = round($newOrderValue - $newDiscount, 2);

                // New due
                $oldDue = (float) ($currentPayment->credit_amount ?? 0);
                $newDue = round($oldDue + ($newNetValue - $oldNetValue), 2);

                \Log::info('[updateSale] Calculations', [
                    'order_id'        => $orderId,
                    'old_order_value' => $oldOrderValue,
                    'old_net_value'   => $oldNetValue,
                    'new_order_value' => $newOrderValue,
                    'new_discount'    => $newDiscount,
                    'new_net_value'   => $newNetValue,
                    'net_delta'       => round($newNetValue - $oldNetValue, 2),
                    'old_due'         => $oldDue,
                    'new_due'         => $newDue,
                ]);

                if ($newDue < 0) {
                    throw new \RuntimeException('NEGATIVE_DUE:' . json_encode([
                        'original_due'              => $oldDue,
                        'original_order_value'      => $oldOrderValue,
                        'original_net_order_value'  => $oldNetValue,
                        'new_order_value'           => $newOrderValue,
                        'new_net_order_value'       => $newNetValue,
                        'resulting_due'             => $newDue,
                    ]));
                }

                // Payment split validation
                if ($currentPayment) {
                    $oldTotal = (float) ($currentPayment->amount ?? 0);
                    $total    = round($cash + $online + $cheque + $other, 2);

                    \Log::info('[updateSale] Payment split check', [
                        'order_id'         => $orderId,
                        'old_total'        => $oldTotal,
                        'new_total'        => $total,
                        'cash'             => $cash,
                        'online'           => $online,
                        'cheque'           => $cheque,
                        'other'            => $other,
                    ]);

                    if (abs($total - $oldTotal) > 0.01) {
                        throw new \RuntimeException('PAYMENT_MISMATCH:' . json_encode([
                            'old_total_collection'     => $oldTotal,
                            'entered_total_collection' => $total,
                            'cash'   => $cash,
                            'online' => $online,
                            'cheque' => $cheque,
                            'other'  => $other,
                        ]));
                    }
                }

                // No-change detection
                $hasChange     = false;
                $changedFields = [];

                if ($submittedRetailerId !== (int) $order->retailer_id) { $hasChange = true; $changedFields[] = 'retailer_id'; }
                if ($submittedUserId     !== (int) $order->user_id)     { $hasChange = true; $changedFields[] = 'user_id'; }
                if (abs(round($newDiscount, 2) - round((float) $order->discount, 2)) > 0.01) {
                    $hasChange = true; $changedFields[] = 'discount';
                }
                if (count($validatedLines) !== $currentDetails->count()) {
                    $hasChange = true; $changedFields[] = 'lines_count';
                }

                foreach ($validatedLines as $line) {
                    $currentLine = $currentDetails->firstWhere('id', $line['detail_id']);
                    if (!$currentLine) { $hasChange = true; $changedFields[] = "line_missing:{$line['detail_id']}"; break; }
                    if ((int) $line['order_qty'] !== (int) $currentLine->case_quantity) {
                        $hasChange = true; $changedFields[] = "line:{$line['detail_id']}:case_quantity";
                    }
                    if ((int) $line['quantity'] !== (int) $currentLine->quantity) {
                        $hasChange = true; $changedFields[] = "line:{$line['detail_id']}:quantity";
                    }
                    if ((int) $line['free_qty'] !== (int) $currentLine->scheme_qty) {
                        $hasChange = true; $changedFields[] = "line:{$line['detail_id']}:scheme_qty";
                    }
                    if (abs(round($line['rate'], 2) - round((float) $currentLine->rate, 2)) > 0.01) {
                        $hasChange = true; $changedFields[] = "line:{$line['detail_id']}:rate";
                    }
                    if (abs(round($line['case_rate'], 2) - round((float) $currentLine->case_rate, 2)) > 0.01) {
                        $hasChange = true; $changedFields[] = "line:{$line['detail_id']}:case_rate";
                    }
                }

                if ($currentPayment) {
                    if (abs(round($cash, 2)   - round((float) $currentPayment->cash_amount, 2))     > 0.01) { $hasChange = true; $changedFields[] = 'payment:cash'; }
                    if (abs(round($online, 2) - round((float) $currentPayment->online_amount, 2))   > 0.01) { $hasChange = true; $changedFields[] = 'payment:online'; }
                    if (abs(round($cheque, 2) - round((float) $currentPayment->cheque_amount, 2))   > 0.01) { $hasChange = true; $changedFields[] = 'payment:cheque'; }
                    if (abs(round($other, 2)  - round((float) $currentPayment->adujment_amount, 2)) > 0.01) { $hasChange = true; $changedFields[] = 'payment:adjustment'; }
                }

                \Log::info('[updateSale] Change detection', [
                    'order_id'       => $orderId,
                    'has_change'     => $hasChange,
                    'changed_fields' => $changedFields,
                ]);

                if (!$hasChange) {
                    throw new \RuntimeException('NO_CHANGES');
                }

                // Capture before state
                $beforeJson = json_encode([
                    'order'   => (array) $order,
                    'details' => $currentDetails->toArray(),
                    'payment' => $currentPayment ? (array) $currentPayment : null,
                    'extra'   => $currentExtra ? (array) $currentExtra : null,
                ]);

                // 1. Insert order_edits
                $editId = DB::table('order_edits')->insertGetId([
                    'company_id'  => $company,
                    'dealer_id'   => $dealer,
                    'order_id'    => $orderId,
                    'edited_by'   => $user->id ?? 0,
                    'edited_at'   => now(),
                    'ip'          => $request->ip(),
                    'before_json' => $beforeJson,
                    'after_json'  => '{}',
                ]);

                \Log::info('[updateSale] order_edits inserted', ['edit_id' => $editId, 'order_id' => $orderId]);

                // 2. Update user_sales_order
                $retailerId = $submittedRetailerId;
                $userId     = $submittedUserId;
                $locationId = (int) ($data['location_id'] ?? $order->location_id);

                if ($retailerId !== (int) $order->retailer_id) {
                    $retailer = DB::table('retailer')->where('id', $retailerId)->first();
                    if ($retailer) $locationId = (int) $retailer->location_id;
                }

                DB::table('user_sales_order')->where('order_id', $orderId)->update([
                    'retailer_id'      => $retailerId,
                    'location_id'      => $locationId,
                    'user_id'          => $userId,
                    'discount'         => $newDiscount,
                    'total_sale_value' => $newNetValue,
                    'amount'           => $newOrderValue,
                ]);

                \Log::info('[updateSale] user_sales_order updated', [
                    'order_id'        => $orderId,
                    'retailer_id'     => $retailerId,
                    'location_id'     => $locationId,
                    'user_id'         => $userId,
                    'discount'        => $newDiscount,
                    'total_sale_value'=> $newNetValue,
                    'amount'          => $newOrderValue,
                ]);

                // 3. Update details
                $detailsUpdated = 0;
                foreach ($validatedLines as $line) {
                    if ($line['detail_id']) {
                        DB::table('user_sales_order_details')
                            ->where('id', $line['detail_id'])
                            ->where('order_id', $orderId)
                            ->update([
                                'product_id'    => $line['product_id'],
                                'case_quantity' => $line['order_qty'],
                                'scheme_qty'    => $line['free_qty'],
                                'rate'          => $line['rate'],
                                'case_rate'     => (string) $line['case_rate'],
                                'quantity'      => $line['quantity'],
                            ]);
                        $detailsUpdated++;
                    }
                }
                \Log::info('[updateSale] details updated', ['order_id' => $orderId, 'details_updated' => $detailsUpdated]);

                // 4. Fulfillment
                if (!empty($vanOrderId)) {
                    DB::table('fullfillment_order')
                        ->where('order_id', $orderId)
                        ->update(['retailer_id' => $retailerId, 'user_id' => $userId]);
                    \Log::info('[updateSale] fullfillment_order updated', ['order_id' => $orderId]);
                }

                // 5. Van balance
                if (!empty($vanOrderId) && $company !== 323) {
                    $logCols = \Schema::getColumnListing('van_sale_payment_details_log');
                    $vanDiffApplied = [];
                    foreach ($currentDetails as $oldLine) {
                        $productId    = (int) $oldLine->product_id;
                        $oldCaseQty   = (float) $oldLine->case_quantity;
                        $oldProdQty   = (float) $oldLine->quantity;
                        $oldSchemeQty = (float) $oldLine->scheme_qty;

                        $qpc = (int) DB::table('catalog_product')->where('id', $productId)->value('quantity_per_case');
                        if ($qpc <= 0) $qpc = 1;

                        $oldDeduct = $oldCaseQty + ($oldProdQty / $qpc) + $oldSchemeQty;

                        $newLine = null;
                        foreach ($validatedLines as $nl) {
                            if ((int) $nl['product_id'] === $productId) { $newLine = $nl; break; }
                        }

                        $newCaseQty   = $newLine ? (int) ($newLine['order_qty'] ?? 0) : 0;
                        $newProdQty   = $newLine ? (int) ($newLine['quantity'] ?? 0)  : 0;
                        $newSchemeQty = $newLine ? (int) ($newLine['free_qty'] ?? 0)  : 0;

                        $newDeduct = $newCaseQty + ($newProdQty / $qpc) + $newSchemeQty;
                        $diff = $oldDeduct - $newDeduct;

                        if (abs($diff) > 0.005) {
                            $currentCases = DB::table('ss_van_sales_order_details')
                                ->where('order_id', $vanOrderId)
                                ->where('product_id', $productId)
                                ->where('company_id', $company)
                                ->lockForUpdate()
                                ->first();

                            if ($currentCases) {
                                $oldCases = !empty($currentCases->cases) ? (float) $currentCases->cases : 0;
                                $newCases = round($oldCases + $diff, 2);
                                if ($newCases < 0) {
                                    throw new \RuntimeException('Van balance would go below zero for product ' . $productId);
                                }

                                DB::table('ss_van_sales_order_details')
                                    ->where('order_id', $vanOrderId)
                                    ->where('product_id', $productId)
                                    ->update(['cases' => (string) $newCases]);

                                $vanDiffApplied[] = [
                                    'product_id'  => $productId,
                                    'old_cases'   => $oldCases,
                                    'diff'        => round($diff, 2),
                                    'new_cases'   => $newCases,
                                ];
                            }
                        }
                    }
                    \Log::info('[updateSale] Van balance diffs applied', ['order_id' => $orderId, 'van_order_id' => $vanOrderId, 'diff_count' => count($vanDiffApplied), 'diffs' => $vanDiffApplied]);
                } else {
                    \Log::info('[updateSale] Van balance skipped', ['order_id' => $orderId, 'van_order_id' => $vanOrderId, 'company_id' => $company]);
                }

                // 6. Payment update
                if ($currentPayment) {
                    $credit = $newDue;
                    $oldPayment = (array) $currentPayment;

                    DB::table('van_sale_payment_details')
                        ->where('order_id', $orderId)
                        ->where('company_id', $company)
                        ->update([
                            'cash_amount'     => (string) $cash,
                            'online_amount'   => (string) $online,
                            'cheque_amount'   => (int) $cheque,
                            'adujment_amount' => (string) $other,
                            'credit_amount'   => (string) $credit,
                            'retailer_id'     => (string) $retailerId,
                            'amount'          => (int) round($cash + $online + $cheque + $other),
                        ]);

                    if ($company === 309) {
                        DB::table('van_sale_payment_details')
                            ->where('order_id', $orderId)
                            ->update(['order_due' => $newDue]);
                    }

                    $paymentRow = DB::table('van_sale_payment_details')
                        ->where('order_id', $orderId)
                        ->where('company_id', $company)
                        ->first();

                    if ($paymentRow) {
                        $d = (array) $paymentRow;
                        $d['payment_id'] = $paymentRow->id;
                        unset($d['id']);
                        $d['amount']           = (int) round($newNetValue - (float) $order->total_sale_value);
                        $d['cash_amount']      = $cash   - (float) $oldPayment['cash_amount'];
                        $d['online_amount']    = $online - (float) $oldPayment['online_amount'];
                        $d['cheque_amount']    = $cheque - (float) $oldPayment['cheque_amount'];
                        $d['other_amount']     = $other  - (float) ($oldPayment['other_amount'] ?? $oldPayment['adujment_amount'] ?? 0);
                        $d['adujment_amount']  = (string) round($newDue - $oldDue, 2);
                        $d['flag']             = 'order_edit';
                        $d['updated_by']       = $user->id ?? 0;
                        $d['vehicle_id']       = null;
                        $d['updated_at']       = date('Y-m-d H:i:s');

                        DB::table('van_sale_payment_details_log')
                            ->insert(array_intersect_key($d, array_flip($logCols)));

                        \Log::info('[updateSale] Payment log inserted', [
                            'order_id'       => $orderId,
                            'payment_id'     => $paymentRow->id,
                            'delta_amount'   => $d['amount'],
                            'delta_cash'     => $d['cash_amount'],
                            'delta_online'   => $d['online_amount'],
                            'delta_cheque'   => $d['cheque_amount'],
                            'delta_other'    => $d['other_amount'],
                            'credit_delta'   => $d['adujment_amount'],
                        ]);
                    }
                } else {
                    \Log::info('[updateSale] No payment row — payment update skipped', ['order_id' => $orderId]);
                }

                // 7. Company 309 credit_amount
                // if ($company === 309) {
                //     DB::table('user_sales_order')
                //         ->where('order_id', $orderId)
                //         ->update(['credit_amount' => $newDue]);
                //     \Log::info('[updateSale] Company 309 credit_amount updated', ['order_id' => $orderId, 'new_due' => $newDue]);
                // }

                // 8. After state
                $afterOrder   = DB::table('user_sales_order')->where('order_id', $orderId)->first();
                $afterDetails = DB::table('user_sales_order_details')->where('order_id', $orderId)->get();
                $afterPayment = DB::table('van_sale_payment_details')->where('order_id', $orderId)->first();

                $afterJson = json_encode([
                    'order'   => (array) $afterOrder,
                    'details' => $afterDetails->toArray(),
                    'payment' => $afterPayment ? (array) $afterPayment : null,
                ]);
                DB::table('order_edits')->where('id', $editId)->update(['after_json' => $afterJson]);

                // 9. Field-level logs
                $orderFields = ['retailer_id', 'location_id', 'user_id', 'discount', 'total_sale_value', 'amount'];
                $orderFieldsLogged = 0;
                foreach ($orderFields as $field) {
                    $oldVal = $order->$field ?? null;
                    $newVal = $afterOrder->$field ?? null;
                    if ((string) $oldVal !== (string) $newVal) {
                        DB::table('order_edit_logs')->insert([
                            'order_edit_id' => $editId,
                            'action'        => 'edit',
                            'revert_id'     => null,
                            'table_name'    => 'user_sales_order',
                            'row_id'        => (string) $order->id,
                            'field_name'    => $field,
                            'old_value'     => (string) $oldVal,
                            'new_value'     => (string) $newVal,
                            'created_at'    => now(),
                        ]);
                        $orderFieldsLogged++;
                    }
                }

                $detailFieldsLogged = 0;
                foreach ($validatedLines as $line) {
                    $detailId    = $line['detail_id'];
                    $currentLine = $currentDetails->firstWhere('id', $detailId);
                    if ($currentLine) {
                        $detailFields = ['product_id', 'case_quantity', 'scheme_qty', 'rate', 'case_rate', 'quantity'];
                        foreach ($detailFields as $field) {
                            $oldVal     = $currentLine->$field ?? null;
                            $fieldMap   = ['case_quantity' => 'order_qty', 'scheme_qty' => 'free_qty'];
                            $inputField = $fieldMap[$field] ?? $field;
                            $newVal     = $line[$inputField] ?? $oldVal;
                            if ((string) $oldVal !== (string) $newVal) {
                                DB::table('order_edit_logs')->insert([
                                    'order_edit_id' => $editId,
                                    'action'        => 'edit',
                                    'revert_id'     => null,
                                    'table_name'    => 'user_sales_order_details',
                                    'row_id'        => (string) $detailId,
                                    'field_name'    => $field,
                                    'old_value'     => (string) $oldVal,
                                    'new_value'     => (string) $newVal,
                                    'created_at'    => now(),
                                ]);
                                $detailFieldsLogged++;
                            }
                        }
                    }
                }

                \Log::info('[updateSale] Field-level logs written', [
                    'order_id'             => $orderId,
                    'edit_id'              => $editId,
                    'order_fields_logged'  => $orderFieldsLogged,
                    'detail_fields_logged' => $detailFieldsLogged,
                ]);

                $txnSummary = [
                    'edit_id'         => $editId,
                    'new_net_value'   => $newNetValue,
                    'new_order_value' => $newOrderValue,
                    'new_discount'    => $newDiscount,
                    'new_due'         => $newDue,
                    'net_delta'       => round($newNetValue - $oldNetValue, 2),
                ];
            });

            $elapsedMs = round((microtime(true) - $tStart) * 1000, 2);

            \Log::info('[updateSale] SUCCESS', array_merge($txnSummary ?? [], [
                'order_id'   => $orderId,
                'dealer_id'  => $dealer,
                'company_id' => $company,
                'elapsed_ms' => $elapsedMs,
            ]));

        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();

            \Log::warning('[updateSale] Business rule failed', [
                'order_id'   => $orderId,
                'dealer_id'  => $dealer,
                'company_id' => $company,
                'message'    => $msg,
            ]);

            if ($msg === 'ORDER_NOT_FOUND') {
                return $this->fail('Order not found.', 404, [
                    'field' => 'order_id',
                    'how_to_fix' => 'Verify the order ID.',
                ]);
            }
            if ($msg === 'ALREADY_EDITED') {
                return $this->fail('Order has already been edited.', 422, [
                    'code' => 'ALREADY_EDITED',
                    'field' => 'order_id',
                    'how_to_fix' => 'An order can only be edited once.',
                ]);
            }
            if ($msg === 'NO_CHANGES') {
                return response()->json(['status' => true, 'message' => 'No changes detected.']);
            }
            if ($msg === 'COMPANY_309_RETAILER_BLOCKED') {
                return $this->fail('Cannot change retailer when payment exists (Company 309).', 422, [
                    'field' => 'retailer_id',
                    'how_to_fix' => 'Keep the original retailer or remove the payment before changing retailer.',
                ]);
            }
            if (str_starts_with($msg, 'NEGATIVE_DUE:')) {
                $payload = json_decode(substr($msg, 13), true);
                return $this->fail('Resulting due cannot be negative.', 422, [
                    'code' => 'NEGATIVE_DUE',
                    'field' => 'due',
                    'how_to_fix' => 'Reduce the discount, reduce quantities or rates, or increase payment collection so the resulting due is zero or positive.',
                    'details' => $payload,
                ]);
            }
            if (str_starts_with($msg, 'PAYMENT_MISMATCH:')) {
                $payload = json_decode(substr($msg, 17), true);
                return $this->fail('Payment split must equal the old total collection.', 422, [
                    'code' => 'PAYMENT_MISMATCH',
                    'field' => 'payment',
                    'how_to_fix' => 'Adjust Cash, Online, Cheque or Other/Adjustment so the total equals the original collection.',
                    'details' => $payload,
                ]);
            }
            if (str_starts_with($msg, 'Van balance would go below zero')) {
                return $this->fail($msg, 422, [
                    'code' => 'VAN_STOCK_INSUFFICIENT',
                    'how_to_fix' => 'Reduce the quantity for the affected product so van balance stays zero or positive.',
                ]);
            }

            throw $e;
        } catch (\Throwable $e) {
            \Log::error('[updateSale] FAILED', [
                'order_id'   => $orderId,
                'dealer_id'  => $dealer,
                'company_id' => $company,
                'error'      => $e->getMessage(),
                'file'       => $e->getFile(),
                'line'       => $e->getLine(),
                'trace'      => $e->getTraceAsString(),
            ]);

            return $this->fail('Could not update the order. Please try again later.', 500, [
                'code' => 'SERVER_ERROR',
                'how_to_fix' => 'Retry the operation or contact support if the issue persists.',
            ]);
        }

        return response()->json(['status' => true, 'message' => 'Order updated successfully.']);
    }

    public function revertRetailerWiseSale(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);
        $user = $request->user();

        $reason = $request->input('reason');
        if (!$reason) {
            return $this->fail('Revert reason is required.');
        }

        $edit = DB::table('order_edits')
            ->where('company_id', $company)
            ->where('order_id', $orderId)
            ->first();

        if (!$edit) {
            return $this->fail('No edit found for this order.');
        }

        $existingRevert = DB::table('order_edit_reverts')
            ->where('order_edit_id', $edit->id)
            ->first();

        if ($existingRevert) {
            return $this->fail('This edit has already been reverted.');
        }

        DB::transaction(function () use ($orderId, $dealer, $company, $user, $request, $edit, $reason) {
            $beforeJson = json_encode([
                'current_state' => 'before_revert',
            ]);

            $revertId = DB::table('order_edit_reverts')->insertGetId([
                'order_edit_id' => $edit->id,
                'reverted_by' => $user->id ?? 0,
                'reverted_at' => now(),
                'ip' => $request->ip(),
                'reason' => $reason,
                'before_json' => $beforeJson,
                'after_json' => '{}',
            ]);

            // Restore from before_json
            $beforeData = json_decode($edit->before_json, true);
            if (isset($beforeData['order'])) {
                $oldOrder = $beforeData['order'];
                DB::table('user_sales_order')
                    ->where('order_id', $orderId)
                    ->update([
                        'retailer_id' => $oldOrder['retailer_id'] ?? null,
                        'location_id' => $oldOrder['location_id'] ?? null,
                        'user_id' => $oldOrder['user_id'] ?? null,
                        'discount' => $oldOrder['discount'] ?? 0,
                        'total_sale_value' => $oldOrder['total_sale_value'] ?? 0,
                        'amount' => $oldOrder['amount'] ?? 0,
                    ]);
            }

            // Restore details
            if (isset($beforeData['details'])) {
                foreach ($beforeData['details'] as $detail) {
                    DB::table('user_sales_order_details')
                        ->where('id', $detail['id'])
                        ->update([
                            'product_id' => $detail['product_id'],
                            'case_quantity' => $detail['case_quantity'],
                            'scheme_qty' => $detail['scheme_qty'],
                            'rate' => $detail['rate'],
                            'case_rate' => $detail['case_rate'],
                            'quantity' => $detail['quantity'],
                        ]);
                }
            }

            // Restore payment
            if (isset($beforeData['payment']) && $beforeData['payment']) {
                $oldPay = $beforeData['payment'];
                DB::table('van_sale_payment_details')
                    ->where('order_id', $orderId)
                    ->update([
                        'cash_amount' => $oldPay['cash_amount'] ?? null,
                        'online_amount' => $oldPay['online_amount'] ?? null,
                        'cheque_amount' => $oldPay['cheque_amount'] ?? 0,
                        'adujment_amount' => $oldPay['adujment_amount'] ?? null,
                        'credit_amount' => $oldPay['credit_amount'] ?? null,
                        'retailer_id' => $oldPay['retailer_id'] ?? null,
                    ]);
            }

            // Update revert after_json
            $afterOrder = DB::table('user_sales_order')->where('order_id', $orderId)->first();
            DB::table('order_edit_reverts')
                ->where('id', $revertId)
                ->update(['after_json' => json_encode(['order' => (array) $afterOrder])]);

            $orderRow = DB::table('user_sales_order')
                ->where('order_id', $orderId)
                ->where('dealer_id', $dealer)
                ->where('company_id', $company)
                ->first();
            if (!$orderRow) return $this->fail('Order not found.', 404);

            // Write revert logs
            DB::table('order_edit_logs')->insert([
                'order_edit_id' => $edit->id,
                'action' => 'revert',
                'revert_id' => $revertId,
                'table_name' => 'user_sales_order',
                'row_id' => (string) ($orderRow->id ?? $orderId),
                'field_name' => 'revert',
                'old_value' => 'edited',
                'new_value' => 'reverted',
                'created_at' => now(),
            ]);
        });

        return response()->json(['status' => true, 'message' => 'Order reverted successfully.']);
    }

    public function retailerWiseSaleEditData(Request $request, string $orderId)
    {
        ['dealer_id' => $dealer, 'company_id' => $company] = $this->scope($request);

        // ── LOG: Entry ────────────────────────────────────────────────
        \Log::info('[editData] START', [
            'dealer_id'  => $dealer,
            'company_id' => $company,
            'order_id'   => $orderId,
            'user_id'    => $request->user()->id ?? null,
            'ip'         => $request->ip(),
        ]);

        $tStart = microtime(true);

        $order = DB::table('user_sales_order as o')
            ->join('retailer as r', 'r.id', '=', 'o.retailer_id')
            ->leftJoin('user_sales_order_extra_details as e', 'e.order_id', '=', 'o.order_id')
            ->where('o.order_id', $orderId)
            ->where('o.dealer_id', $dealer)
            ->where('o.company_id', $company)
            ->select('o.*', 'r.name as retailer_name', 'r.location_id as retailer_location_id', 'e.van_sale_order_id')
            ->first();

        if (!$order) {
            \Log::warning('[editData] Order not found', [
                'dealer_id'  => $dealer,
                'company_id' => $company,
                'order_id'   => $orderId,
            ]);
            return $this->fail('Order not found.', 404);
        }

        \Log::info('[editData] Order found', [
            'order_id'            => $order->order_id,
            'retailer_id'         => $order->retailer_id,
            'retailer_name'       => $order->retailer_name ?? null,
            'user_id'             => $order->user_id,
            'company_id'          => $order->company_id,
            'date'                => $order->date,
            'discount'            => $order->discount,
            'total_sale_value'    => $order->total_sale_value,
            'amount'              => $order->amount,
            'van_sale_order_id'   => $order->van_sale_order_id ?? null,
            'has_payment_flag'    => property_exists($order, 'credit_amount') ? $order->credit_amount : null,
        ]);

        // Details — lenient company_id match (legacy NULL rows) + cp.quantity_per_case for QPC
        $details = DB::table('user_sales_order_details as sod')
            ->join('catalog_product as cp', 'cp.id', '=', 'sod.product_id')
            ->where('sod.order_id', $orderId)
            ->where(function ($q) use ($company) {
                $q->where('sod.company_id', $company)->orWhereNull('sod.company_id');
            })
            ->orderBy('sod.id')
            ->select(
                'sod.id',
                'sod.id as detail_id',
                'sod.product_id',
                'cp.name as sku',
                'cp.quantity_per_case',
                'cp.quantity_per_case as qpc',
                'sod.case_quantity',
                'sod.case_quantity as order_qty',
                'sod.case_rate',
                'sod.rate',
                'sod.quantity',
                'sod.scheme_qty',
                'sod.scheme_qty as free_qty',
                'sod.product_discount'
            )
            ->get();

        \Log::info('[editData] Details loaded', [
            'order_id'      => $orderId,
            'count'         => $details->count(),
            'sum_case_qty'  => $details->sum('case_quantity'),
            'sum_pcs_qty'   => $details->sum('quantity'),
            'sum_free_qty'  => $details->sum('scheme_qty'),
            'first_line'    => $details->first() ? [
                'id'             => $details->first()->id,
                'product_id'     => $details->first()->product_id,
                'sku'            => $details->first()->sku,
                'qpc'            => $details->first()->qpc,
                'case_quantity'  => $details->first()->case_quantity,
                'quantity'       => $details->first()->quantity,
                'rate'           => $details->first()->rate,
                'case_rate'      => $details->first()->case_rate,
            ] : null,
        ]);

        $payment = DB::table('van_sale_payment_details')
            ->where('order_id', $orderId)
            ->where('company_id', $company)
            ->first();

        \Log::info('[editData] Payment', [
            'order_id'     => $orderId,
            'has_payment'  => (bool) $payment,
            'cash_amount'  => $payment->cash_amount ?? null,
            'online_amount'=> $payment->online_amount ?? null,
            'cheque_amount'=> $payment->cheque_amount ?? null,
            'adujment_amt' => $payment->adujment_amount ?? null,
            'credit_amount'=> $payment->credit_amount ?? null,
            'amount_total' => $payment->amount ?? null,
        ]);

        // Edit eligibility
        $alreadyEdited = DB::table('order_edits')
            ->where('company_id', $company)
            ->where('order_id', $orderId)
            ->exists();

        $orderDate = \Carbon\Carbon::parse($order->date);
        $daysOld   = $orderDate->diffInDays(now(), true);
        $editable  = !$alreadyEdited && $daysOld <= 45;

        $reason = null;
        if ($alreadyEdited) {
            $reason = 'Order has already been edited.';
        } elseif ($daysOld > 45) {
            $reason = 'Order is older than 45 days.';
        }

        \Log::info('[editData] Eligibility', [
            'order_id'       => $orderId,
            'already_edited' => $alreadyEdited,
            'order_date'     => $orderDate->toDateString(),
            'days_old'       => $daysOld,
            'editable'       => $editable,
            'reason'         => $reason,
        ]);

        // Retailer options
        $retailers = DB::table('retailer')
            ->join('dealer_location_rate_list', 'dealer_location_rate_list.location_id', '=', 'retailer.location_id')
            ->where('dealer_location_rate_list.dealer_id', $dealer)
            ->where('retailer.company_id', $company)
            ->select('retailer.id', 'retailer.name')
            ->groupBy('retailer.id')
            ->orderBy('retailer.name')
            ->get();

        // SKU options
        $skus = DB::table('catalog_product as cp')
            ->join('catalog_2 as c2', 'c2.id', '=', 'cp.catalog_id')
            ->select('cp.id', 'cp.name as sku', 'c2.name as product')
            ->where('cp.company_id', $company)
            ->orderBy('cp.name')
            ->get();

        // Order By users
        $users = DB::table('person')
            ->join('dealer_location_rate_list', 'dealer_location_rate_list.user_id', '=', 'person.id')
            ->where('dealer_location_rate_list.dealer_id', $dealer)
            ->where('person.company_id', $company)
            ->select('person.id', DB::raw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name) as name"))
            ->orderBy('first_name')
            ->get();

        \Log::info('[editData] Options loaded', [
            'retailers_count' => $retailers->count(),
            'skus_count'      => $skus->count(),
            'users_count'     => $users->count(),
            'retailers_first3'=> $retailers->take(3)->pluck('name')->all(),
            'users_first3'    => $users->take(3)->pluck('name')->all(),
            'current_retailer_in_list' => $retailers->contains('id', $order->retailer_id),
            'current_user_in_list'     => $users->contains('id', $order->user_id),
        ]);

        // Van load options
        $vanLoads = [];
        if ($order->van_sale_order_id) {
            $vanLoads = DB::table('ss_van_sales_order')
                ->where('dealer_id', $dealer)
                ->where('company_id', $company)
                ->select('order_id', 'sale_date', 'vehicle_number')
                ->orderByDesc('sale_date')
                ->get();
        }

        $elapsedMs = round((microtime(true) - $tStart) * 1000, 2);

        \Log::info('[editData] SUCCESS', [
            'order_id'    => $orderId,
            'editable'    => $editable,
            'reason'      => $reason,
            'details_cnt' => $details->count(),
            'has_payment' => (bool) $payment,
            'van_loads'   => count($vanLoads),
            'elapsed_ms'  => $elapsedMs,
        ]);

        return $this->ok([
            'order'     => $order,
            'details'   => $details,
            'payment'   => $payment,
            'editable'  => $editable,
            'reason'    => $reason,
            'retailers' => $retailers,
            'skus'      => $skus,
            'users'     => $users,
            'vanLoads'  => $vanLoads,
        ]);
    }

    public function retailerWise(Request $request)
    {
        ['dealer_id' => $dealer] = $this->scope($request);
        [$from, $to] = $this->dateRange($request);

        $orders = $this->retailerOrders($dealer, $from, $to);
        if ($orders->isEmpty()) return $this->ok(['products' => [], 'rows' => []]);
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

    private function retailerOrders(int $dealer, string $from, string $to)
    {
        return DB::table('user_sales_order as o')
            ->join('retailer as r', 'r.id', '=', 'o.retailer_id')
            ->leftJoin('dealer as d', 'd.id', '=', 'o.dealer_id')
            ->leftJoin('location_7 as l', 'l.id', '=', 'r.location_id')
            ->leftJoin('location_6 as l6', 'l6.id', '=', 'l.location_6_id')
            ->leftJoin('user_sales_order_extra_details as e', 'e.order_id', '=', 'o.order_id')
            ->where('o.dealer_id', $dealer)
            ->whereBetween('o.date', [$from, $to])
            ->orderBy('o.date')->orderBy('o.time')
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
