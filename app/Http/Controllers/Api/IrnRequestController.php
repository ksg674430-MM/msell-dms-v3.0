<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RequiresAdmin;
use App\Http\Controllers\Controller;
use App\Services\EInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class IrnRequestController extends Controller
{
    use RequiresAdmin;

    private const STATUS = [0 => 'pending', 1 => 'approved', 2 => 'rejected'];

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        if ((int) $user->company_id !== self::ERP_COMPANY) {
            return response()->json(['status' => true, 'data' => ['available' => false, 'state' => 'none']]);
        }
        $row = DB::table('dms_irn_requests')->where('company_id', self::ERP_COMPANY)->where('dealer_id', (int) $user->dealer_id)->first(['status']);

        return response()->json(['status' => true, 'data' => ['available' => !$this->admin($request), 'state' => $row ? self::STATUS[(int) $row->status] : 'none']]);
    }

    public function raise(Request $request): JsonResponse
    {
        $user = $request->user();
        if ((int) $user->company_id !== self::ERP_COMPANY || $this->admin($request)) {
            return $this->erpOnly();
        }
        $dealerId = (int) $user->dealer_id;
        $dealer = DB::table('dealer')->where('id', $dealerId)->where('company_id', self::ERP_COMPANY)
            ->first(['id', 'name', 'dealer_code', 'tin_no', 'email', 'landline', 'other_numbers', 'address', 'pin_no']);
        if (!$dealer) {
            return response()->json(['status' => false, 'message' => 'Distributor not found.'], 404);
        }

        $existing = DB::table('dms_irn_requests')->where('company_id', self::ERP_COMPANY)->where('dealer_id', $dealerId)->value('status');
        if ($existing !== null && (int) $existing === 1) {
            return response()->json(['status' => false, 'message' => 'You are already allowed to generate IRN.'], 409);
        }

        $now = now('Asia/Kolkata')->format('Y-m-d H:i:s');
        DB::table('dms_irn_requests')->updateOrInsert(
            ['company_id' => self::ERP_COMPANY, 'dealer_id' => $dealerId],
            ['status' => 0, 'requested_at' => $now, 'decided_at' => null, 'decided_by' => null]
        );

        $to = trim((string) config('services.irn_request.to'));
        $ctx = ['dealer_id' => $dealerId, 'dealer_code' => $dealer->dealer_code];
        if ($to === '') {
            Log::warning('IRN request saved, mail not sent: IRN_REQUEST_MAIL_TO is empty', $ctx);
            return response()->json(['status' => true, 'message' => 'Request saved. The approval mail is not configured yet, so the admin will see it in the admin panel.']);
        }

        $emails = fn ($list) => collect($list)
            ->flatMap(fn ($e) => preg_split('/[\s,;]+/', strtolower(trim((string) $e))))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL));

        $own = $emails(collect([$dealer->email])->merge(DB::table('dealer_person_login')->where('dealer_id', $dealerId)->pluck('email')));
        if ($own->isEmpty()) {
            Log::warning('IRN request: distributor has no valid email to CC', $ctx + ['dealer_email' => $dealer->email]);
        }

        $cc = $own
            ->merge($emails(DB::table('dealer_location_rate_list as dl')->join('person as p', 'p.id', '=', 'dl.user_id')
                ->where('dl.dealer_id', $dealerId)->where('dl.company_id', self::ERP_COMPANY)->where('p.status', 1)
                ->distinct()->pluck('p.email')))
            ->reject(fn ($e) => $e === strtolower($to))
            ->unique()->values()->all();

        $body = implode("\n", [
            'Dear Sir,',
            '',
            'The distributor below has raised a request to generate IRN (e-invoice) for their invoices in DMS.',
            '',
            'Distributor: ' . $dealer->name,
            'Code: ' . $dealer->dealer_code,
            'GSTIN: ' . ($dealer->tin_no ?: '-'),
            'Phone: ' . (($dealer->landline ?: $dealer->other_numbers) ?: '-'),
            'Email: ' . ($dealer->email ?: '-'),
            'Address: ' . trim($dealer->address . ' ' . $dealer->pin_no),
            'Requested on: ' . date('d-m-Y h:i A', strtotime($now)),
            '',
            'Please approve the request from the Admin Panel (IRN Requests).',
            '',
            'Regards,',
            'DMS',
        ]);

        try {
            Mail::mailer('noreply')->raw($body, function ($m) use ($to, $cc, $dealer) {
                $m->from(config('mail.mailers.noreply.username'), 'DMS')->to($to)->subject('Request to generate IRN - ' . $dealer->name . ' (' . $dealer->dealer_code . ')');
                if ($cc) $m->cc($cc);
            });
        } catch (\Throwable $e) {
            Log::error('IRN request mail failed: ' . $e->getMessage(), $ctx + ['to' => $to, 'cc' => $cc, 'exception' => $e]);
            return response()->json(['status' => true, 'message' => 'Request saved, but the mail could not be sent. The admin will still see it in the admin panel.']);
        }

        Log::info('IRN request mail sent', $ctx + ['to' => $to, 'cc' => $cc]);
        return response()->json(['status' => true, 'message' => 'Your request to generate IRN has been sent for approval.']);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if (!$ctx = $this->admin($request)) return $this->adminDenied();
        if (!$ctx->erp) return $this->erpOnly();

        $rows = DB::table('dms_irn_requests as r')
            ->join('dealer as d', 'd.id', '=', 'r.dealer_id')
            ->where('r.company_id', self::ERP_COMPANY)
            ->orderBy('r.status')->orderByDesc('r.requested_at')
            ->get(['r.id', 'r.status', 'r.requested_at', 'r.decided_at', 'r.gstin', 'r.api_username', 'd.name', 'd.dealer_code', 'd.tin_no', 'd.email'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'state' => self::STATUS[(int) $r->status],
                'requested_at' => $r->requested_at,
                'decided_at' => $r->decided_at,
                'dealer_name' => $r->name,
                'dealer_code' => $r->dealer_code,
                'gstin' => $r->gstin ?: (strlen(trim((string) $r->tin_no)) === 15 ? strtoupper(trim((string) $r->tin_no)) : ''),
                'email' => $r->email,
                'api_username' => $r->api_username,
            ]);

        return response()->json(['status' => true, 'rows' => $rows]);
    }

    public function adminDecide(Request $request, int $id, string $action): JsonResponse
    {
        if (!$ctx = $this->admin($request)) return $this->adminDenied();
        if (!$ctx->erp) return $this->erpOnly();

        $row = DB::table('dms_irn_requests as r')->join('dealer as d', 'd.id', '=', 'r.dealer_id')
            ->where('r.id', $id)->where('r.company_id', self::ERP_COMPANY)->first(['r.id', 'r.status', 'd.tin_no']);
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Request not found.'], 404);
        }

        $now = now('Asia/Kolkata')->format('Y-m-d H:i:s');
        if ($action === 'reject') {
            DB::table('dms_irn_requests')->where('id', $id)->update(['status' => 2, 'decided_at' => $now, 'decided_by' => $ctx->dealer_id]);
            return response()->json(['status' => true, 'message' => 'Request rejected.']);
        }

        $v = Validator::make($request->all(), [
            'gstin' => ['required', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'api_username' => ['required', 'string', 'max:100'],
            'api_password' => ['required', 'string', 'max:100'],
        ], ['gstin.regex' => 'Enter a valid 15-character GSTIN.']);
        if ($v->fails()) {
            return response()->json(['status' => false, 'message' => $v->errors()->first()], 422);
        }

        DB::table('dms_irn_requests')->where('id', $id)->update([
            'status' => 1,
            'gstin' => strtoupper($request->input('gstin')),
            'api_username' => trim($request->input('api_username')),
            'api_password' => Crypt::encryptString($request->input('api_password')),
            'decided_at' => $now,
            'decided_by' => $ctx->dealer_id,
        ]);

        return response()->json(['status' => true, 'message' => 'Request approved. The distributor can now generate IRN.']);
    }

    public function generate(Request $request, string $id, EInvoiceService $einvoice): JsonResponse
    {
        $user = $request->user();
        $dealerId = (int) $user->dealer_id;
        $access = DB::table('dms_irn_requests')->where('company_id', self::ERP_COMPANY)->where('dealer_id', $dealerId)->where('status', 1)
            ->first(['gstin', 'api_username', 'api_password']);
        if ((int) $user->company_id !== self::ERP_COMPANY || !$access) {
            return response()->json(['status' => false, 'message' => 'You are not allowed to generate IRN. Raise a request from your profile menu.'], 403);
        }

        $challan = DB::table('challan_order')->where('id', $id)->where('ch_dealer_id', $dealerId)->first();
        if (!$challan) {
            return response()->json(['status' => false, 'message' => 'Invoice not found.'], 404);
        }

        $result = $einvoice->generate($challan, $access->gstin, $access->api_username, Crypt::decryptString($access->api_password), (int) $user->company_id, $dealerId);

        return response()->json($result, $result['status'] ? 200 : 422);
    }
}
