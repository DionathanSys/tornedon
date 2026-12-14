<?php

namespace App\Http\Controllers;

use App\Models\BankAccountConnection;
use App\Models\BankSlip;
use App\Models\IntegraBancosIssuer;
use App\Models\PixCharge;
use App\Services\Financial\Banking\BankSlipWebhookService;
use App\Services\Financial\Banking\Providers\IntegraBancosProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IntegraBancosIssuerWebhookController extends Controller
{
    public function __invoke(Request $request, IntegraBancosIssuer $issuer, BankSlipWebhookService $service): JsonResponse
    {
        $token = $issuer->credentials['webhook_token'] ?? '';
        if (blank($token) || ! hash_equals($token, (string) $request->header('X-Webhook-Token'))) {
            return response()->json(['ok' => false], 401);
        }
        // A registration test can arrive before any bank has been configured.
        $identity = new BankAccountConnection(['company_id' => $issuer->company_id, 'integra_bancos_issuer_id' => $issuer->id]);
        if (! (new IntegraBancosProvider($identity))->validateWebhook($identity, $request->all(), $request->getContent())) {
            return response()->json(['ok' => false], 401);
        }
        if ($request->input('evento') === 'TESTE') {
            return response()->json(['ok' => true]);
        }
        $identification = $request->input('identificacao');
        if (! is_string($identification) || $identification === '') {
            return response()->json(['ok' => false], 422);
        }
        $connections = $issuer->connections()->select('id');
        $slips = BankSlip::withTrashed()->where('company_id', $issuer->company_id)
            ->whereIn('bank_account_connection_id', clone $connections)->where('provider_identification', $identification)->pluck('bank_account_connection_id');
        $pix = PixCharge::withTrashed()->where('company_id', $issuer->company_id)
            ->whereIn('bank_account_connection_id', clone $connections)->where('provider_identification', $identification)->pluck('bank_account_connection_id');
        $ids = $slips->merge($pix)->unique();
        if ($slips->count() + $pix->count() !== 1 || $ids->count() !== 1) {
            return response()->json(['ok' => false], 422);
        }
        $connection = $issuer->connections()->findOrFail($ids->first());
        $event = $service->ingest($connection, $request->all(), $request->getContent());

        return response()->json(['ok' => $event !== null], $event ? 200 : 422);
    }
}
