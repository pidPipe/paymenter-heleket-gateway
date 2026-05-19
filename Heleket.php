<?php

namespace Paymenter\Extensions\Gateways\Heleket;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

#[ExtensionMeta(
    name: 'Heleket',
    description: 'Accept crypto payments via Heleket payment gateway.',
    version: '1.0.0',
    author: 'Paymenter',
    url: 'https://heleket.com',
    icon: 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iODAiIGhlaWdodD0iODAiIHZpZXdCb3g9IjAgMCA4MCA4MCIgZmlsbD0ibm9uZSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj4KPHBhdGggZD0iTTQuOTk5OTggNTVMMzAgNjcuNUwyMS4yNSA1Ni4yNUwzMS4yNSAyOC43NUg0Ni4yNUw1Ni4yNSA1Ny41TDQ2LjI1IDY3LjVMMzUgNzguNzVMNzMuNzUgNjBMNTIuNSAwTDQ2LjI1IDE2LjI1SDMyLjVMMjUgMEw0Ljk5OTk4IDU1WiIgZmlsbD0iI0YyMTgxOCIvPgo8L3N2Zz4K'
)]
class Heleket extends Gateway
{
    private const API_BASE = 'https://api.heleket.com';

    // -------------------------------------------------------------------------
    // Boot: register routes
    // -------------------------------------------------------------------------

    public function boot(): void
    {
        require __DIR__ . '/routes.php';
    }

    // -------------------------------------------------------------------------
    // Configuration fields shown in Paymenter admin panel
    // -------------------------------------------------------------------------

    public function getConfig($values = []): array
    {
        return [
            [
                'name'        => 'merchant_uuid',
                'label'       => 'Merchant UUID',
                'type'        => 'text',
                'description' => 'Your Merchant UUID from the Heleket merchant cabinet (Settings section).',
                'required'    => true,
            ],
            [
                'name'        => 'api_key',
                'label'       => 'API Key (Payments)',
                'type'        => 'text',
                'description' => 'API key used to sign payment requests. Found in Heleket merchant cabinet under API keys.',
                'required'    => true,
            ],
            [
                'name'        => 'invoice_lifetime',
                'label'       => 'Invoice Lifetime (seconds)',
                'type'        => 'text',
                'default'     => '3600',
                'description' => 'How long the payment link stays active. Min: 300, Max: 43200. Default: 3600 (1 hour).',
                'required'    => false,
            ],
            [
                'name'        => 'accuracy_payment_percent',
                'label'       => 'Underpayment Tolerance (%)',
                'type'        => 'text',
                'default'     => '0',
                'description' => 'Accept invoices paid within this % below the requested amount (0–5). Example: 1 means 99% of the amount is enough.',
                'required'    => false,
            ],
            [
                'name'        => 'subtract',
                'label'       => 'Pass Fee to Customer (%)',
                'type'        => 'text',
                'default'     => '0',
                'description' => 'Percentage of the Heleket processing fee passed on to the customer (0–100). 100 means customer pays all fees.',
                'required'    => false,
            ],
            [
                'name'        => 'is_payment_multiple',
                'label'       => 'Allow Top-Up on Underpayment',
                'type'        => 'checkbox',
                'default'     => true,
                'description' => 'If enabled, customers can send the missing amount in another transaction when they underpay. If disabled, the invoice is finalized on the first received payment and the customer cannot top up.',
                'required'    => false,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Create a Heleket invoice and redirect the customer to the hosted page
    // -------------------------------------------------------------------------

    public function pay(Invoice $invoice, $total): string
    {
        $orderId  = 'PM-' . $invoice->id;
        $lifetime = (int) ($this->config('invoice_lifetime') ?: 3600);
        $lifetime = max(300, min(43200, $lifetime));

        $accuracy = (float) ($this->config('accuracy_payment_percent') ?: 0);
        $accuracy = max(0, min(5, $accuracy));

        $subtract = (int) ($this->config('subtract') ?: 0);
        $subtract = max(0, min(100, $subtract));

        $payload = [
            'amount'                    => number_format((float) $total, 2, '.', ''),
            'currency'                  => $invoice->currency_code,
            'order_id'                  => $orderId,
            'url_callback'              => route('extensions.gateways.heleket.webhook'),
            'url_success'               => route('invoices.show', $invoice),
            'url_return'                => route('invoices.show', $invoice),
            // Allow customer to top up if they underpay the invoice in one transaction.
            // Without this, Heleket finalizes the invoice on first payment and the
            // customer cannot send the missing amount. Configurable in admin settings.
            'is_payment_multiple'       => (bool) ($this->config('is_payment_multiple') ?? true),
            'lifetime'                  => $lifetime,
            'accuracy_payment_percent'  => $accuracy,
        ];

        if ($subtract > 0) {
            $payload['subtract'] = $subtract;
        }

        $response = $this->apiRequest('/v1/payment', $payload);

        // Record a processing transaction so Paymenter shows the payment as pending
        ExtensionHelper::addProcessingPayment(
            $invoice->id,
            'Heleket',
            (float) $total,
            null,
            $response['result']['uuid']
        );

        return $response['result']['url'];
    }

    // -------------------------------------------------------------------------
    // Webhook handler — called by Heleket on every status change
    // -------------------------------------------------------------------------

    public function webhook(Request $request): \Illuminate\Http\JsonResponse
    {
        $raw = $request->getContent();

        if (empty($raw)) {
            return response()->json(['error' => 'Empty body'], 400);
        }

        $data = json_decode($raw, true);

        if (! is_array($data)) {
            return response()->json(['error' => 'Invalid JSON'], 400);
        }

        // ------------------------------------------------------------------
        // 1. Signature verification
        // ------------------------------------------------------------------
        if (! $this->verifyWebhookSign($data)) {
            Log::warning('Heleket webhook: invalid signature', [
                'order_id' => $data['order_id'] ?? null,
            ]);
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        // ------------------------------------------------------------------
        // 2. Extract fields
        // ------------------------------------------------------------------
        $orderIdRaw    = $data['order_id']          ?? null;
        $status        = $data['status']             ?? null;
        $uuid          = $data['uuid']               ?? null;
        $paymentAmount = (float) ($data['payment_amount'] ?? 0);
        $commission    = (float) ($data['commission']     ?? 0);

        if (! $orderIdRaw || ! $status) {
            return response()->json(['error' => 'Missing required fields'], 400);
        }

        // ------------------------------------------------------------------
        // 3. Resolve Paymenter invoice from order_id (format: PM-{invoice_id})
        // ------------------------------------------------------------------
        $invoiceId = (int) str_replace('PM-', '', $orderIdRaw);
        $invoice   = Invoice::find($invoiceId);

        if (! $invoice) {
            // Return 200 so Heleket doesn't keep retrying for deleted invoices
            Log::info('Heleket webhook: invoice not found', ['order_id' => $orderIdRaw]);
            return response()->json(['status' => 'invoice_not_found']);
        }

        // ------------------------------------------------------------------
        // 3a. Idempotency guard — if this UUID is already recorded as a
        //     finalized transaction (succeeded/failed), don't re-process.
        //     Prevents duplicate service activation / failure dispatch when
        //     Heleket retries a webhook it has already delivered successfully.
        // ------------------------------------------------------------------
        if ($uuid) {
            $existing = \App\Models\InvoiceTransaction::query()
                ->where('transaction_id', $uuid)
                ->first();

            if ($existing && in_array($existing->status->value ?? $existing->status, ['succeeded', 'failed'], true)) {
                Log::info('Heleket webhook: duplicate received, already finalized', [
                    'invoice_id'      => $invoice->id,
                    'uuid'            => $uuid,
                    'existing_status' => $existing->status->value ?? $existing->status,
                    'incoming_status' => $status,
                ]);
                return response()->json(['status' => 'already_processed']);
            }
        }

        // ------------------------------------------------------------------
        // 4. Process status
        // ------------------------------------------------------------------
        switch ($status) {

            // --- Successful payment (exact or overpaid) -------------------
            case 'paid':
            case 'paid_over':
                ExtensionHelper::addPayment(
                    $invoice->id,
                    'Heleket',
                    $paymentAmount,
                    $commission ?: null,
                    $uuid
                );

                if ($status === 'paid_over') {
                    Log::info('Heleket webhook: overpayment received', [
                        'invoice_id'     => $invoice->id,
                        'payment_amount' => $paymentAmount,
                        'commission'     => $commission,
                        'currency'       => $data['payer_currency'] ?? null,
                    ]);
                }
                break;

            // --- In progress: transaction seen but not yet confirmed -------
            case 'process':
            case 'confirm_check':
            case 'check':
            case 'wrong_amount_waiting':
                ExtensionHelper::addProcessingPayment(
                    $invoice->id,
                    'Heleket',
                    $paymentAmount,
                    null,
                    $uuid
                );
                break;

            // --- Underpayment (final, no further payment expected) ---------
            case 'wrong_amount':
                ExtensionHelper::addFailedPayment(
                    $invoice->id,
                    'Heleket',
                    $paymentAmount,
                    null,
                    $uuid
                );
                Log::warning('Heleket webhook: underpayment (wrong_amount)', [
                    'invoice_id'      => $invoice->id,
                    'paid_amount'     => $paymentAmount,
                    'invoice_total'   => $invoice->total,
                    'payer_currency'  => $data['payer_currency'] ?? null,
                    'txid'            => $data['txid']           ?? null,
                ]);
                break;

            // --- Payment failed / cancelled / system error ----------------
            case 'fail':
            case 'cancel':
            case 'system_fail':
                ExtensionHelper::addFailedPayment(
                    $invoice->id,
                    'Heleket',
                    $paymentAmount,
                    null,
                    $uuid
                );
                break;

            // --- AML lock: funds blocked by Heleket risk system -----------
            case 'locked':
                ExtensionHelper::addFailedPayment(
                    $invoice->id,
                    'Heleket',
                    $paymentAmount,
                    null,
                    $uuid
                );
                Log::warning('Heleket webhook: AML lock — manual review required', [
                    'invoice_id'     => $invoice->id,
                    'payment_amount' => $paymentAmount,
                    'payer_currency' => $data['payer_currency'] ?? null,
                    'from_address'   => $data['from']           ?? null,
                    'txid'           => $data['txid']           ?? null,
                ]);
                break;

            // --- Refunds (no Paymenter-native handling) --------------------
            case 'refund_process':
                Log::info('Heleket webhook: refund initiated', [
                    'invoice_id' => $invoice->id,
                    'uuid'       => $uuid,
                ]);
                break;

            case 'refund_paid':
                Log::info('Heleket webhook: refund completed', [
                    'invoice_id'     => $invoice->id,
                    'payment_amount' => $paymentAmount,
                    'uuid'           => $uuid,
                ]);
                break;

            case 'refund_fail':
                Log::warning('Heleket webhook: refund failed — manual intervention required', [
                    'invoice_id' => $invoice->id,
                    'uuid'       => $uuid,
                ]);
                break;

            // --- Unknown status -------------------------------------------
            default:
                Log::info('Heleket webhook: unknown status received', [
                    'status'     => $status,
                    'invoice_id' => $invoice->id,
                    'uuid'       => $uuid,
                ]);
                break;
        }

        // Heleket expects HTTP 200 to confirm delivery
        return response()->json(['status' => 'ok']);
    }

    // -------------------------------------------------------------------------
    // Private: build and execute a signed API request to Heleket
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     * @throws \RuntimeException
     */
    private function apiRequest(string $endpoint, array $data = []): array
    {
        $json = empty($data) ? '' : json_encode($data);
        $sign = md5(base64_encode($json) . $this->config('api_key'));

        // Send the exact same JSON body we signed (Http::post with array would
        // re-encode and could produce a different byte sequence).
        $response = Http::withHeaders([
            'merchant'     => $this->config('merchant_uuid'),
            'sign'         => $sign,
            'Content-Type' => 'application/json',
        ])->withBody($json, 'application/json')
          ->post(self::API_BASE . $endpoint);

        if (! $response->successful()) {
            throw new \RuntimeException(
                'Heleket API error ' . $response->status() . ': ' . $response->body()
            );
        }

        $result = $response->json();

        if (($result['state'] ?? 1) !== 0) {
            throw new \RuntimeException(
                'Heleket API returned error state: ' . json_encode($result)
            );
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Private: verify the signature that Heleket attaches to webhooks
    //
    // Per Heleket docs:
    //   $hash = md5(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $apiPaymentKey)
    //
    // The "sign" field is removed before re-encoding. Key order is preserved
    // from the original payload — DO NOT sort. PHP escapes forward slashes by
    // default, which matches Heleket's serialisation.
    // -------------------------------------------------------------------------

    private function verifyWebhookSign(array $data): bool
    {
        $receivedSign = $data['sign'] ?? null;

        if (! is_string($receivedSign) || $receivedSign === '') {
            return false;
        }

        // Remove the sign field before re-computing
        unset($data['sign']);

        $expectedSign = md5(
            base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $this->config('api_key')
        );

        return hash_equals($expectedSign, $receivedSign);
    }
}
