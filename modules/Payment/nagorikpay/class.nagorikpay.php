<?php
/**
 * NagorikPay Payment Module for HostBill
 *
 * Accept payments through NagorikPay (bKash, Nagad, Rocket, Upay and bank).
 * The customer is redirected to the NagorikPay checkout page; HostBill is
 * notified through a signed webhook, and the payment is verified
 * server-to-server before it is applied to the invoice.
 */
class nagorikpay extends PaymentModule
{
    protected $details = [
        'name' => 'NagorikPay',
        'version' => '1.0.0',
        'description' => 'Accept bKash, Nagad, Rocket, Upay and bank payments through NagorikPay.'
    ];

    protected $configuration = [
        'api_key' => [
            'value' => '',
            'type' => 'password',
            'default' => false,
            'description' => 'API Key (your NagorikPay brand API key)'
        ],
        'webhook_secret' => [
            'value' => '',
            'type' => 'password',
            'default' => false,
            'description' => 'Webhook Secret (optional; leave blank to verify signatures with the API key)'
        ],
        'usd_rate' => [
            'value' => '110',
            'type' => 'input',
            'default' => false,
            'description' => 'USD Rate (USD to BDT, used only for non-BDT invoices)'
        ]
    ];

    private static $create_url = 'https://secure-pay.nagorikpay.com/api/payment/create';
    private static $verify_url = 'https://api.nagorikpay.com/api/transaction/verify';

    /**
     * Create a NagorikPay payment and show the redirect button/link.
     */
    public function drawForm()
    {
        $amount_bdt = $this->toBdt($this->amount);
        $callback_url = $this->callback_url;
        $return_url = isset($this->return_url) ? $this->return_url : $callback_url;

        $payload = [
            'cus_name' => trim($this->clientdetails['firstname'] . ' ' . $this->clientdetails['lastname']),
            'cus_email' => $this->clientdetails['email'],
            'amount' => round($amount_bdt, 2),
            'success_url' => $return_url,
            'cancel_url' => $return_url,
            'webhook_url' => $callback_url,
            'metadata' => [
                'invoice_id' => (string) $this->invoiceid,
                'amount' => (string) round($this->amount, 2),
                'currency' => $this->currency,
                'amount_bdt' => (string) round($amount_bdt, 2)
            ]
        ];

        $response = $this->apiPost(self::$create_url, $payload);
        if (empty($response['payment_url'])) {
            $this->logActivity([
                'result' => 'Error',
                'output' => 'NagorikPay payment could not be created for invoice #' . $this->invoiceid
            ]);
            return '<p>NagorikPay payment could not be created. Please try again.</p>';
        }

        $url = htmlspecialchars($response['payment_url'], ENT_QUOTES, 'UTF-8');
        return '<form action="' . $url . '" method="get">'
            . '<input type="submit" value="Pay with NagorikPay" class="btn btn-primary" />'
            . '</form>'
            . '<script>document.currentScript.previousElementSibling.submit();</script>';
    }

    /**
     * Handle the NagorikPay webhook: verify the HMAC signature, verify the
     * transaction server-to-server, and check the invoice reference and the
     * paid BDT amount before applying the payment. Idempotent: HostBill
     * ignores a transaction_id that was already recorded.
     */
    public function callback()
    {
        $raw_body = file_get_contents('php://input');
        if (!$this->verifySignature($raw_body)) {
            $this->logActivity(['result' => 'Error', 'output' => 'NagorikPay webhook signature verification failed']);
            return;
        }

        $transaction_id = isset($_POST['transactionId']) ? $_POST['transactionId'] : null;
        if (!$transaction_id || !isset($_POST['status']) || $_POST['status'] !== 'completed') {
            return;
        }

        $verified = $this->verifyTransaction($transaction_id);
        if (!$verified || strtolower(isset($verified['status']) ? $verified['status'] : '') !== 'completed') {
            $this->logActivity(['result' => 'Error', 'output' => 'NagorikPay transaction not completed: ' . $transaction_id]);
            return;
        }

        $metadata = $this->metadataArray($verified);
        $invoice_id = isset($metadata['invoice_id']) ? (int) $metadata['invoice_id'] : 0;
        $amount = isset($metadata['amount']) ? (float) $metadata['amount'] : 0;
        $amount_bdt = isset($metadata['amount_bdt']) ? (float) $metadata['amount_bdt'] : 0;
        $paid_bdt = isset($verified['amount']) ? (float) $verified['amount'] : 0;

        if (!$invoice_id || $amount <= 0 || $amount_bdt <= 0 || $paid_bdt + 0.01 < $amount_bdt) {
            $this->logActivity(['result' => 'Error', 'output' => 'NagorikPay amount/invoice mismatch for transaction ' . $transaction_id]);
            return;
        }

        $this->addTransaction([
            'invoice_id' => $invoice_id,
            'amount' => $amount,
            'transaction_id' => $transaction_id,
            'fee' => 0
        ]);
        $this->logActivity(['result' => 'Success', 'output' => 'NagorikPay payment applied to invoice #' . $invoice_id]);
    }

    private function toBdt($amount)
    {
        if (strtoupper((string) $this->currency) === 'BDT') {
            return (float) $amount;
        }
        $rate = (float) $this->configuration['usd_rate']['value'];
        return (float) $amount * ($rate > 0 ? $rate : 110);
    }

    private function verifySignature($raw_body)
    {
        $timestamp = $this->header('X-NagorikPay-Timestamp');
        $signature = $this->header('X-NagorikPay-Signature');
        $key = $this->configuration['webhook_secret']['value'] ?: $this->configuration['api_key']['value'];

        if (!$timestamp || !$signature || !$key || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw_body, $key);
        return hash_equals($expected, $signature);
    }

    private function verifyTransaction($transaction_id)
    {
        $response = $this->apiPost(self::$verify_url, ['transaction_id' => $transaction_id]);
        return isset($response['data']) && is_array($response['data']) ? $response['data'] : null;
    }

    private function metadataArray($verified)
    {
        $metadata = isset($verified['metadata']) ? $verified['metadata'] : [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        return is_array($metadata) ? $metadata : [];
    }

    private function apiPost($url, array $payload)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-KEY: ' . $this->configuration['api_key']['value']
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $decoded = json_decode((string) $body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function header($name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? $_SERVER[$key] : null;
    }
}
