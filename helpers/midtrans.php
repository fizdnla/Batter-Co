<?php

declare(strict_types=1);

function midtransConfig(): array
{
    $serverKey = trim((string) getenv('MIDTRANS_SERVER_KEY'));
    if ($serverKey === '') {
        throw new RuntimeException('MIDTRANS_SERVER_KEY belum dikonfigurasi.');
    }
    $signatureKey = trim((string) getenv('MIDTRANS_SIGNATURE_KEY'));
    if ($signatureKey === '') {
        $signatureKey = $serverKey;
    }

    if (!function_exists('curl_init') || !function_exists('openssl_digest')) {
        throw new RuntimeException('Ekstensi PHP cURL dan OpenSSL harus diaktifkan.');
    }

    $productionSetting = getenv('MIDTRANS_IS_PRODUCTION') ?: 'false';
    $isProduction = filter_var(
        $productionSetting,
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    );
    if ($isProduction === null) {
        throw new RuntimeException('MIDTRANS_IS_PRODUCTION harus bernilai true atau false.');
    }

    return [
        'server_key' => $serverKey,
        'signature_key' => $signatureKey,
        'is_production' => $isProduction,
        'snap_base_url' => $isProduction
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com',
        'api_base_url' => $isProduction
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com',
    ];
}

function midtransApiRequest(
    string $baseUrl,
    string $method,
    string $path,
    ?array $payload = null,
    int $timeoutSeconds = 15
): array
{
    $config = midtransConfig();
    $curl = curl_init($baseUrl . $path);
    if ($curl === false) {
        throw new RuntimeException('Tidak dapat memulai koneksi ke Midtrans.');
    }

    $headers = ['Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $config['server_key'] . ':',
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
    ];

    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $options[CURLOPT_POSTFIELDS] = $json;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }

    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($responseBody === false) {
        throw new RuntimeException('Koneksi ke Midtrans gagal: ' . $curlError);
    }

    try {
        $response = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Midtrans mengembalikan respons yang tidak valid.', 0, $e);
    }

    if (!is_array($response)) {
        throw new RuntimeException('Format respons Midtrans tidak valid.');
    }

    if ($statusCode < 200 || $statusCode >= 300) {
        if ($statusCode === 401) {
            throw new RuntimeException(
                'Midtrans HTTP 401: Server Key ditolak. Periksa MIDTRANS_SERVER_KEY dan MIDTRANS_IS_PRODUCTION.'
            );
        }

        $errorMessage = is_array($response['error_messages'] ?? null)
            ? implode('; ', $response['error_messages'])
            : 'Permintaan ditolak.';
        throw new RuntimeException("Midtrans HTTP {$statusCode}: {$errorMessage}");
    }

    return $response;
}

function midtransCreateSnapTransaction(
    string $orderId,
    int $grossAmount,
    array $customer,
    string $finishUrl
): array {
    $config = midtransConfig();
    $response = midtransApiRequest(
        $config['snap_base_url'],
        'POST',
        '/snap/v1/transactions',
        [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],
            'customer_details' => [
                'first_name' => (string) ($customer['nama'] ?? ''),
                'email' => (string) ($customer['email'] ?? ''),
                'phone' => (string) ($customer['no_telp'] ?? ''),
            ],
            'callbacks' => [
                'finish' => $finishUrl,
            ],
        ]
    );

    if (empty($response['token']) || empty($response['redirect_url'])) {
        throw new RuntimeException('Midtrans tidak mengembalikan tautan pembayaran.');
    }

    $redirect = parse_url((string) $response['redirect_url']);
    $expectedHost = parse_url($config['snap_base_url'], PHP_URL_HOST);
    if (
        !is_array($redirect)
        || ($redirect['scheme'] ?? '') !== 'https'
        || ($redirect['host'] ?? '') !== $expectedHost
    ) {
        throw new RuntimeException('Midtrans mengembalikan host tautan pembayaran yang tidak valid.');
    }

    return [
        'token' => (string) $response['token'],
        'redirect_url' => (string) $response['redirect_url'],
    ];
}

function midtransGetTransactionStatus(string $orderId): array
{
    $config = midtransConfig();
    return midtransApiRequest(
        $config['api_base_url'],
        'GET',
        '/v2/' . rawurlencode($orderId) . '/status',
        null,
        5
    );
}

function midtransCancelTransaction(string $orderId): array
{
    $config = midtransConfig();
    try {
        return midtransApiRequest(
            $config['api_base_url'],
            'POST',
            '/v2/' . rawurlencode($orderId) . '/cancel',
            []
        );
    } catch (Throwable $e) {
        $status = midtransGetTransactionStatus($orderId);
        if (in_array(($status['transaction_status'] ?? ''), ['cancel', 'expire', 'deny'], true)) {
            return $status;
        }

        throw $e;
    }
}

function midtransAmountToInteger(mixed $amount): ?int
{
    $amount = trim((string) $amount);
    if (!preg_match('/^\d+(?:\.0+)?$/', $amount)) {
        return null;
    }

    $integer = strstr($amount, '.', true);
    return (int) ($integer === false ? $amount : $integer);
}
