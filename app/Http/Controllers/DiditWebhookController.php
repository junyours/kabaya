<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessDiditWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DiditWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $payload = $request->getContent();
        $signature = $request->header('X-Signature-V2');

        if (!$this->isValidSignature($payload, $signature)) {
            Log::warning('Didit webhook: Invalid signature');

            return response()->json([
                'success' => false,
                'message' => 'Invalid signature',
            ], 401);
        }

        $data = json_decode($payload, true);

        if (!is_array($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid payload',
            ], 400);
        }

        if (empty($data['vendor_data'])) {
            return response()->json([
                'success' => false,
                'message' => 'Missing vendor_data',
            ], 400);
        }

        try {
            ProcessDiditWebhook::dispatch($data)
                ->onQueue('didit-webhooks');

            Log::info('Didit webhook queued', [
                'event_id' => data_get($data, 'event_id'),
                'session_id' => data_get($data, 'session_id'),
                'user_id' => data_get($data, 'vendor_data'),
                'status' => data_get($data, 'status'),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Webhook received and queued',
            ], 200);

        } catch (\Throwable $e) {
            Log::error('Didit webhook queue dispatch failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to queue webhook',
            ], 500);
        }
    }

    private function isValidSignature(
        string $payload,
        ?string $signature
    ): bool {
        $secret = config('services.didit.webhook_secret');

        if (!$signature || !$secret) {
            return false;
        }

        $expected = hash_hmac('sha256', $payload, $secret);

        return hash_equals($expected, $signature);
    }
}
