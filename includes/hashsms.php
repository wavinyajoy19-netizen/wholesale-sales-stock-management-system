
<?php

require_once __DIR__ . '/hashsms_config.php';

/**
 * Normalize Kenyan mobile numbers.
 *
 * Examples:
 * 0712345678  -> 254712345678
 * 254712345678 -> 254712345678
 * +254712345678 -> 254712345678
 * 07422 70877 -> 254742270877
 */
function normalizeKenyanPhone(string $phone): string
{
    // Remove spaces, plus signs, hyphens and other non-digit characters.
    $phone = preg_replace('/\D/', '', $phone);

    if ($phone === '') {
        return '';
    }

    // Convert local Kenyan format to international format.
    if (str_starts_with($phone, '0')) {
        $phone = '254' . substr($phone, 1);
    }

    return $phone;
}

/**
 * Send one SMS through HashBack.
 *
 * Returns the provider response without exposing the API key.
 */
function sendHashSms(string $phone, string $message): array
{
    if (!defined('HASHSMS_API_KEY') || HASHSMS_API_KEY === '') {
        return [
            'success' => false,
            'error' => 'SMS API key is not configured.'
        ];
    }

    if (trim($phone) === '' || trim($message) === '') {
        return [
            'success' => false,
            'error' => 'Phone number and message are required.'
        ];
    }

    // Normalize the phone number.
    $phone = normalizeKenyanPhone($phone);

    // Validate Kenyan mobile number format.
    if (!preg_match('/^254[17]\d{8}$/', $phone)) {
        return [
            'success' => false,
            'error' => 'Invalid Kenyan mobile phone number.'
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'error' => 'PHP cURL extension is not enabled.'
        ];
    }

    $payload = [
        'to' => $phone,
        'message' => trim($message)
    ];

    $ch = curl_init(HASHSMS_API_URL);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . HASHSMS_API_KEY,
            'Content-Type: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        return [
            'success' => false,
            'error' => 'SMS connection failed: ' . $curlError
        ];
    }

    $result = json_decode($response, true);

    if (
        $httpCode >= 200 &&
        $httpCode < 300 &&
        is_array($result) &&
        !empty($result['success'])
    ) {
        return [
            'success' => true,
            'message_id' => $result['id'] ?? null,
            'status' => $result['status'] ?? 'accepted'
        ];
    }

    return [
        'success' => false,
        'error' => $result['message'] ?? 'HashBack rejected the SMS request.',
        'http_code' => $httpCode
    ];
}
