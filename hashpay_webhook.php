
<?php

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/hashpay_config.php';
require_once __DIR__ . '/includes/hashsms.php';

header('Content-Type: text/plain; charset=utf-8');

// Read the original request body.
$rawBody = file_get_contents('php://input');

$signature = $_SERVER['HTTP_X_HASHPAY_SIGNATURE'] ?? '';

$expectedSignature = 'sha256=' . hash_hmac(
    'sha256',
    $rawBody,
    HASHPAY_WEBHOOK_SECRET
);

// Verify HashPay's signature.
if (!hash_equals($expectedSignature, $signature)) {
    http_response_code(401);
    exit('Invalid signature');
}

// Decode the payment notification.
$payload = json_decode($rawBody, true);

if (!is_array($payload)) {
    http_response_code(400);
    exit('Invalid JSON');
}

// Confirm successful payment for our account.
if (
    ($payload['event'] ?? '') !== 'payment.success' ||
    (string)($payload['ResponseCode'] ?? '') !== '0' ||
    ($payload['AccountID'] ?? '') !== HASHPAY_ACCOUNT_ID
) {
    http_response_code(200);
    exit('Event ignored');
}

// Extract payment details.
$reference = trim(
    (string)($payload['TransactionReference'] ?? '')
);

$transactionId = trim(
    (string)($payload['TransactionID'] ?? '')
);

$transactionReceipt = trim(
    (string)($payload['TransactionReceipt'] ?? '')
);

$checkoutId = trim(
    (string)($payload['CheckoutRequestID'] ?? '')
);

$transactionAmount = $payload['TransactionAmount'] ?? null;

// Validate payment information.
if (
    $reference === '' ||
    $transactionId === '' ||
    $transactionReceipt === '' ||
    !is_numeric($transactionAmount)
) {
    http_response_code(400);
    exit('Missing payment information');
}

// Compare money using cents.
function amountInCents($amount): int
{
    return (int) round((float)$amount * 100);
}

try {

    $pdo->beginTransaction();

    // Find and lock the pending sale.
    $stmt = $pdo->prepare(
        "SELECT *
         FROM hashpay_pending_sales
         WHERE reference = ?
         FOR UPDATE"
    );

    $stmt->execute([$reference]);

    $pendingSale = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pendingSale) {
        $pdo->commit();

        http_response_code(200);
        exit('Pending sale not found');
    }

    // Prevent duplicate payment processing.
    if (
        in_array(
            $pendingSale['status'],
            ['paid', 'paid_needs_review'],
            true
        )
    ) {
        $pdo->commit();

        http_response_code(200);
        exit('Payment already processed');
    }

    // Check that the received amount matches the sale.
    if (
        amountInCents($transactionAmount) !==
        amountInCents($pendingSale['total_amount'])
    ) {

        $stmt = $pdo->prepare(
            "UPDATE hashpay_pending_sales
             SET status = 'paid_needs_review',
                 transaction_id = ?,
                 transaction_receipt = ?,
                 checkout_id = ?,
                 paid_at = NOW()
             WHERE id = ?"
        );

        $stmt->execute([
            $transactionId,
            $transactionReceipt,
            $checkoutId,
            $pendingSale['id']
        ]);

        $pdo->commit();

        http_response_code(200);
        exit('Payment requires amount review');
    }

    // Load pending sale items.
    $stmt = $pdo->prepare(
        "SELECT *
         FROM hashpay_pending_items
         WHERE pending_sale_id = ?
         ORDER BY product_id ASC"
    );

    $stmt->execute([$pendingSale['id']]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new Exception(
            'Pending sale has no items'
        );
    }

    $products = [];

    // Lock and check product stock.
    foreach ($items as $item) {

        $stmt = $pdo->prepare(
            "SELECT id, product_name, quantity
             FROM products
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$item['product_id']]);

        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$product ||
            (int)$product['quantity'] <
            (int)$item['quantity']
        ) {

            $stmt = $pdo->prepare(
                "UPDATE hashpay_pending_sales
                 SET status = 'paid_needs_review',
                     transaction_id = ?,
                     transaction_receipt = ?,
                     checkout_id = ?,
                     paid_at = NOW()
                 WHERE id = ?"
            );

            $stmt->execute([
                $transactionId,
                $transactionReceipt,
                $checkoutId,
                $pendingSale['id']
            ]);

            $pdo->commit();

            http_response_code(200);
            exit(
                'Payment received but stock requires review'
            );
        }

        $products[$item['product_id']] = $product;
    }

    // Generate receipt number.
    $receiptNumber =
        'HP-' .
        date('YmdHis') .
        '-' .
        strtoupper(bin2hex(random_bytes(3)));

    // Record completed sale.
    $stmt = $pdo->prepare(
        "INSERT INTO sales
         (
            receipt_number,
            user_id,
            total_amount,
            customer_id,
            payment_method,
            mpesa_reference,
            amount_paid,
            balance
         )
         VALUES (?, ?, ?, ?, 'hashpay', ?, ?, 0)"
    );

    $stmt->execute([
        $receiptNumber,
        $pendingSale['user_id'],
        $pendingSale['total_amount'],
        $pendingSale['customer_id'],
        $transactionReceipt,
        $pendingSale['total_amount']
    ]);

    $saleId = (int)$pdo->lastInsertId();

    // Record sale items and deduct stock.
    foreach ($items as $item) {

        $product = $products[$item['product_id']];

        $quantity = (int)$item['quantity'];

        $previousQuantity =
            (int)$product['quantity'];

        $newQuantity =
            $previousQuantity - $quantity;

        $unitPrice =
            (float)$item['unit_price'];

        $buyingPrice =
            (float)$item['buying_price_at_sale'];

        $subtotal =
            (float)$item['subtotal'];

        // Insert sale item.
        $stmt = $pdo->prepare(
            "INSERT INTO sale_items
             (
                sale_id,
                product_id,
                quantity,
                unit_price,
                subtotal,
                buying_price_at_sale
             )
             VALUES (?, ?, ?, ?, ?, ?)"
        );

        $stmt->execute([
            $saleId,
            $item['product_id'],
            $quantity,
            $unitPrice,
            $subtotal,
            $buyingPrice
        ]);

        // Update product stock.
        $stmt = $pdo->prepare(
            "UPDATE products
             SET quantity = ?
             WHERE id = ?"
        );

        $stmt->execute([
            $newQuantity,
            $item['product_id']
        ]);

        // Record stock movement.
        $stmt = $pdo->prepare(
            "INSERT INTO stock_movements
             (
                product_id,
                movement_type,
                quantity,
                previous_quantity,
                new_quantity,
                notes,
                user_id,
                unit_buying_price,
                total_cost
             )
             VALUES (?, 'stock_out', ?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->execute([
            $item['product_id'],
            $quantity,
            $previousQuantity,
            $newQuantity,
            'HashPay sale ' . $receiptNumber,
            $pendingSale['user_id'],
            $buyingPrice,
            $buyingPrice * $quantity
        ]);
    }

    // Mark pending sale as paid.
    $stmt = $pdo->prepare(
        "UPDATE hashpay_pending_sales
         SET status = 'paid',
             transaction_id = ?,
             transaction_receipt = ?,
             checkout_id = ?,
             paid_at = NOW()
         WHERE id = ?"
    );

    $stmt->execute([
        $transactionId,
        $transactionReceipt,
        $checkoutId,
        $pendingSale['id']
    ]);

    // Save the sale and stock changes.
    $pdo->commit();

    /*
     * SMS CONFIRMATION
     * This section runs only after the payment
     * and sale have been successfully committed.
     */

    try {

        // Claim the SMS to prevent duplicate sending.
        $stmt = $pdo->prepare(
            "UPDATE hashpay_pending_sales
             SET sms_status = 'sending'
             WHERE id = ?
             AND sms_status = 'pending'"
        );

        $stmt->execute([
            $pendingSale['id']
        ]);

        // Continue only if this request claimed the SMS.
        if ($stmt->rowCount() === 1) {

            $phone = '';

            // Get customer phone number.
            if (!empty($pendingSale['customer_id'])) {

                $stmt = $pdo->prepare(
                    "SELECT phone
                     FROM customers
                     WHERE id = ?
                     LIMIT 1"
                );

                $stmt->execute([
                    $pendingSale['customer_id']
                ]);

                $customer = $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if ($customer) {
                    $phone = trim(
                        (string)($customer['phone'] ?? '')
                    );
                }
            }

            // No phone number available.
            if ($phone === '') {

                $stmt = $pdo->prepare(
                    "UPDATE hashpay_pending_sales
                     SET sms_status = 'no_phone'
                     WHERE id = ?"
                );

                $stmt->execute([
                    $pendingSale['id']
                ]);

            } else {

                // Prepare payment confirmation message.
                $smsMessage =
                    "Payment received. " .
                    "Receipt: " . $receiptNumber .
                    ". Amount: KSh " .
                    number_format(
                        (float)$pendingSale['total_amount'],
                        2
                    ) .
                    ". M-PESA Ref: " .
                    $transactionReceipt .
                    ". Thank you.";

                // Send SMS using HashBack.
                $smsResult = sendHashSms(
                    $phone,
                    $smsMessage
                );

                if (!empty($smsResult['success'])) {

                    // Record successful API acceptance.
                    $stmt = $pdo->prepare(
                        "UPDATE hashpay_pending_sales
                         SET sms_status = 'sent',
                             sms_message_id = ?
                         WHERE id = ?"
                    );

                    $stmt->execute([
                        $smsResult['message_id'] ?? null,
                        $pendingSale['id']
                    ]);

                } else {

                    // Log failure without reversing payment.
                    error_log(
                        'HashBack SMS failed: ' .
                        ($smsResult['error'] ??
                        'Unknown error')
                    );

                    $stmt = $pdo->prepare(
                        "UPDATE hashpay_pending_sales
                         SET sms_status = 'failed'
                         WHERE id = ?"
                    );

                    $stmt->execute([
                        $pendingSale['id']
                    ]);
                }
            }
        }

    } catch (Throwable $smsError) {

        // SMS failure must not reverse a completed sale.
        error_log(
            'Payment confirmation SMS error: ' .
            $smsError->getMessage()
        );

        try {

            $stmt = $pdo->prepare(
                "UPDATE hashpay_pending_sales
                 SET sms_status = 'failed'
                 WHERE id = ?
                 AND sms_status = 'sending'"
            );

            $stmt->execute([
                $pendingSale['id']
            ]);

        } catch (Throwable $statusError) {

            error_log(
                'Could not update SMS status: ' .
                $statusError->getMessage()
            );
        }
    }

    http_response_code(200);
    exit('Payment processed successfully');

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'HashPay webhook error: ' .
        $e->getMessage()
    );

    http_response_code(500);
    exit('Webhook processing failed');
}
