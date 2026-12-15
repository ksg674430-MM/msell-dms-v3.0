<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VoiceAbbreviationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->list((int) $request->user()->company_id)]);
    }

    public function items(Request $request): JsonResponse
    {
        $rows = DB::select(
            "SELECT cp.id, cp.itemcode, COALESCE(NULLIF(cv.product_name, ''), cp.name) AS name, COALESCE(cv.c2_name, '') AS category
               FROM catalog_product cp
               LEFT JOIN catalog_view cv ON cv.product_id = cp.id
              WHERE cp.company_id = ? AND cp.status = 1
              ORDER BY cp.name ASC",
            [(int) $request->user()->company_id]
        );

        return response()->json(['status' => true, 'rows' => collect($rows)->unique('id')->values()->all()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id'   => ['required', 'integer', 'min:1'],
            'abbreviation' => ['nullable', 'string', 'max:50'],
        ]);

        $user      = $request->user();
        $companyId = (int) $user->company_id;
        $productId = (int) $data['product_id'];
        $abbr      = trim(preg_replace('/\s+/', ' ', (string) ($data['abbreviation'] ?? '')));
        $key       = strtolower(preg_replace('/[^a-z0-9]/i', '', $abbr));

        $product = DB::table('catalog_product')->where('id', $productId)->where('company_id', $companyId)->first(['id']);
        if (!$product) {
            return response()->json(['status' => false, 'message' => 'Item not found.'], 422);
        }

        if ($abbr === '') {
            DB::table('dms_item_abbreviations')->where('company_id', $companyId)->where('product_id', $productId)->delete();
            return response()->json(['status' => true, 'message' => 'Abbreviation removed.', 'data' => $this->list($companyId)]);
        }

        if (strlen($key) < 2) {
            return response()->json(['status' => false, 'message' => 'Abbreviation needs at least 2 letters or digits.'], 422);
        }

        $taken = DB::table('dms_item_abbreviations as a')
            ->leftJoin('catalog_product as cp', 'cp.id', '=', 'a.product_id')
            ->where('a.company_id', $companyId)
            ->where('a.abbr_key', $key)
            ->where('a.product_id', '<>', $productId)
            ->first(['cp.name']);
        if ($taken) {
            return response()->json(['status' => false, 'message' => "\"{$abbr}\" is already used for {$taken->name}."], 422);
        }

        try {
            DB::table('dms_item_abbreviations')->updateOrInsert(
                ['company_id' => $companyId, 'product_id' => $productId],
                ['abbreviation' => $abbr, 'abbr_key' => $key, 'updated_by' => (int) $user->getAuthIdentifier(), 'updated_at' => now()]
            );
        } catch (QueryException $e) {
            return response()->json(['status' => false, 'message' => "\"{$abbr}\" is already used for another item."], 422);
        }

        return response()->json(['status' => true, 'message' => 'Abbreviation saved.', 'data' => $this->list($companyId)]);
    }

    private function list(int $companyId): array
    {
        return DB::table('dms_item_abbreviations')
            ->where('company_id', $companyId)
            ->get(['product_id', 'abbreviation'])
            ->map(fn ($r) => ['product_id' => (string) $r->product_id, 'abbreviation' => $r->abbreviation])
            ->all();
    }
}
