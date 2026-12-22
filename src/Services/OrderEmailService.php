<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EbookDownloadTokenModel;
use App\Models\OrderEmailJobModel;
use App\Models\OrdersModel;
use App\Models\PublishingModel;
use Throwable;

class OrderEmailService
{
    public function enqueue(
        string $orderId,
        string $emailType,
        ?string $recipientEmail = null
    ): void {
        if ($recipientEmail !== null && !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            $recipientEmail = null;
        }

        if ($recipientEmail === null && str_starts_with($emailType, 'customer_') === false
            && $emailType !== 'payment_confirmation'
            && $emailType !== 'ebook_delivery'
            && $emailType !== 'paperback_confirmation'
            && $emailType !== 'checkout_cancelled'
            && $emailType !== 'payment_failed'
            && $emailType !== 'checkout_expired'
            && $emailType !== 'checkout_creation_failed'
        ) {
            return;
        }

        OrderEmailJobModel::query()->insertOrIgnore([
            'order_id' => $orderId,
            'email_type' => $emailType,
            'recipient_email' => $recipientEmail,
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function processPending(string $orderId): void
    {
        $jobs = OrderEmailJobModel::query()
            ->where('order_id', $orderId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        foreach ($jobs as $job) {
            try {
                if (str_starts_with($job->email_type, 'admin_')) {
                    $adminEmails = array_values(array_filter(array_map(
                        'trim',
                        explode(',', (string) ($_ENV['MAIL_ADMIN_EMAILS'] ?? ''))
                    ), static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL)));

                    if ($adminEmails === []) {
                        $job->status = 'failed';
                        $job->error_message = 'MAIL_ADMIN_EMAILS is not configured.';
                        $job->attempts = (int) $job->attempts + 1;
                        $job->save();
                        continue;
                    }

                    $order = OrdersModel::query()->where('order_id', $orderId)->first();
                    if ($order === null) {
                        throw new \RuntimeException('Order was not found.');
                    }
                    $payload = $this->buildPayload($job, $order);
                    foreach ($adminEmails as $adminEmail) {
                        (new MailerService())->send(
                            $adminEmail,
                            'MySankofa Admin',
                            $payload['subject'],
                            $payload['html'],
                            $payload['text']
                        );
                    }

                    $job->status = 'sent';
                    $job->sent_at = gmdate('Y-m-d H:i:s');
                    $job->error_message = null;
                    $job->attempts = (int) $job->attempts + 1;
                    $job->save();
                    continue;
                }

                if ($job->recipient_email === null || $job->recipient_email === '') {
                    $job->status = 'failed';
                    $job->error_message = 'No customer email address was available.';
                    $job->attempts = (int) $job->attempts + 1;
                    $job->save();
                    continue;
                }

                $order = OrdersModel::query()->where('order_id', $orderId)->first();
                if ($order === null) {
                    throw new \RuntimeException('Order was not found.');
                }

                $payload = $this->buildPayload($job, $order);
                (new MailerService())->send(
                    $job->recipient_email,
                    (string) ($order->customer_name ?: 'MySankofa Customer'),
                    $payload['subject'],
                    $payload['html'],
                    $payload['text']
                );

                $job->status = 'sent';
                $job->sent_at = gmdate('Y-m-d H:i:s');
                $job->error_message = null;
                $job->attempts = (int) $job->attempts + 1;
                $job->save();
            } catch (Throwable $error) {
                $job->status = 'pending';
                $job->error_message = $error->getMessage();
                $job->attempts = (int) $job->attempts + 1;
                $job->save();
                error_log(
                    'Failed to process order email job '
                    . $job->id . ': ' . get_class($error) . ': ' . $error->getMessage()
                );
            }
        }
    }

    private function buildPayload(
        OrderEmailJobModel $job,
        OrdersModel $order
    ): array {
        $rawName = (string) ($order->customer_name ?: 'MySankofa Customer');
        $rawProduct = (string) $order->product_name;
        $rawEmail = (string) ($order->customer_email ?: 'Not provided');
        $name = htmlspecialchars($rawName, ENT_QUOTES, 'UTF-8');
        $product = htmlspecialchars($rawProduct, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars($rawEmail, ENT_QUOTES, 'UTF-8');
        $price = htmlspecialchars($this->formatAmount($order), ENT_QUOTES, 'UTF-8');

        $subject = 'MySankofa order update';
        $title = 'Order Update';
        $message = 'Your MySankofa order has been updated.';
        $statusLabel = strtoupper((string) $order->payment_status);
        $statusText = 'UPDATE';
        $statusColor = '#59336e';
        $statusBackground = '#f3eef5';
        $icon = 'i';
        $downloadUrl = null;
        $actionUrl = rtrim((string) ($_ENV['DOMAIN'] ?? 'https://mysankofa.org'), '/');
        $actionLabel = 'VISIT MY SANKOFA';

        if ($job->email_type === 'payment_confirmation') {
            $subject = 'Payment confirmation - ' . $order->product_name;
            $title = 'Payment Successful!';
            $message = 'Thank you for your purchase, ' . $rawName
                . '. Your payment has been successfully received.';
            $statusLabel = 'PAID';
            $statusText = 'PAID';
            $statusColor = '#21834c';
            $statusBackground = '#e8f3eb';
            $icon = '&#10003;';
        } elseif ($job->email_type === 'ebook_delivery') {
            $subject = 'Your MySankofa eBook is ready';
            $title = 'Your eBook is Ready';
            $message = 'Thank you for your purchase, ' . $rawName
                . '. Your eBook is ready to download.';
            $statusLabel = 'PAID';
            $statusText = 'DELIVERY READY';
            $statusColor = '#21834c';
            $statusBackground = '#e8f3eb';
            $icon = '&#10003;';
            $downloadUrl = $this->createDownloadUrl($order);
            if ($downloadUrl !== null) {
                $actionUrl = $downloadUrl;
                $actionLabel = 'DOWNLOAD EBOOK';
            }
        } elseif ($job->email_type === 'paperback_confirmation') {
            $subject = 'Paperback order confirmed - ' . $order->product_name;
            $title = 'Paperback Order Confirmed';
            $message = 'Thank you for your purchase, ' . $rawName
                . '. Your paperback order is confirmed and we will prepare it for shipping.';
            $statusLabel = 'PAID';
            $statusText = 'ORDER CONFIRMED';
            $statusColor = '#21834c';
            $statusBackground = '#e8f3eb';
            $icon = '&#10003;';
        } elseif ($job->email_type === 'payment_failed') {
            $subject = 'Payment failed - ' . $order->product_name;
            $title = 'Payment Not Completed';
            $message = 'We could not complete payment for ' . $rawProduct
                . '. Please try checkout again.';
            $statusLabel = 'FAILED';
            $statusText = 'PAYMENT FAILED';
            $statusColor = '#9b2c2c';
            $statusBackground = '#fdeaea';
            $icon = '!';
        } elseif ($job->email_type === 'checkout_expired') {
            $subject = 'Checkout expired - ' . $order->product_name;
            $title = 'Checkout Expired';
            $message = 'Your MySankofa checkout for ' . $rawProduct
                . ' has expired. You may start a new checkout when ready.';
            $statusLabel = 'EXPIRED';
            $statusText = 'CHECKOUT EXPIRED';
            $statusColor = '#76551d';
            $statusBackground = '#fff8e8';
            $icon = '!';
        } elseif ($job->email_type === 'checkout_cancelled') {
            $subject = 'Checkout cancelled - ' . $order->product_name;
            $title = 'Checkout Cancelled';
            $message = 'Your MySankofa checkout for ' . $rawProduct
                . ' was cancelled. You have not been charged.';
            $statusLabel = 'CANCELLED';
            $statusText = 'NOT CHARGED';
            $statusColor = '#76551d';
            $statusBackground = '#fff8e8';
            $icon = '!';
        } elseif ($job->email_type === 'checkout_creation_failed') {
            $subject = 'Unable to start MySankofa checkout';
            $title = 'Unable to Start Checkout';
            $message = 'We could not start checkout for ' . $rawProduct
                . '. Please try again or contact support.';
            $statusLabel = 'FAILED';
            $statusText = 'CHECKOUT UNAVAILABLE';
            $statusColor = '#9b2c2c';
            $statusBackground = '#fdeaea';
            $icon = '!';
        } elseif ($job->email_type === 'admin_payment_notification') {
            $subject = 'New paid MySankofa order';
            $title = 'New Payment Received';
            $message = 'A payment was received for order ' . $order->order_id
                . ' - ' . $rawProduct . '.';
            $statusLabel = 'PAID';
            $statusText = 'PAID';
            $statusColor = '#21834c';
            $statusBackground = '#e8f3eb';
            $icon = '&#10003;';
        } elseif ($job->email_type === 'admin_failure_notification') {
            $subject = 'MySankofa checkout failure';
            $title = 'Checkout or Order Failure';
            $message = 'Checkout/order ' . $order->order_id
                . ' failed or expired. Current status: '
                . strtoupper((string) $order->payment_status) . '.';
            $statusLabel = strtoupper((string) $order->payment_status);
            $statusText = 'ADMIN ALERT';
            $statusColor = '#9b2c2c';
            $statusBackground = '#fdeaea';
            $icon = '!';
        }

        $templatePath = __DIR__ . '/../Templates/checkout_notification.html';
        $html = file_get_contents($templatePath);
        if ($html === false) {
            throw new \RuntimeException('Unable to load the checkout notification email template.');
        }

        $values = [
            '{{customer_name}}' => $name,
            '{{customer_email}}' => $email,
            '{{product_name}}' => $product,
            '{{product_price}}' => $price,
            '{{status_title}}' => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            '{{status_message}}' => htmlspecialchars($message, ENT_QUOTES, 'UTF-8'),
            '{{status_icon}}' => $icon,
            '{{status_label}}' => htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8'),
            '{{status_text}}' => htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8'),
            '{{status_color}}' => $statusColor,
            '{{status_background}}' => $statusBackground,
            '{{action_url}}' => htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8'),
            '{{action_label}}' => htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8'),
        ];
        $html = str_replace(array_keys($values), array_values($values), $html);

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => strip_tags(str_replace('<br>', "\n", $html)),
        ];
    }

    private function formatAmount(OrdersModel $order): string
    {
        $currency = strtoupper((string) ($order->currency ?: 'USD'));
        $symbols = [
            'USD' => '$',
            'GBP' => '£',
            'EUR' => '€',
            'CAD' => 'CA$',
            'AUD' => 'A$',
            'GHS' => 'GH₵',
        ];
        $amount = number_format(((int) $order->amount_total) / 100, 2, '.', ',');
        return ($symbols[$currency] ?? $currency . ' ') . $amount;
    }

    private function createDownloadUrl(OrdersModel $order): ?string
    {
        $deliveryKey = $order->product_format === 'ebook'
            ? $this->deliveryKeyForBook($order)
            : null;
        if ($deliveryKey === null) {
            return null;
        }

        $entry = PublishingModel::query()
            ->where('delivery_key', $deliveryKey)
            ->first();
        if ($entry === null || empty($entry->url)) {
            return null;
        }

        if (str_starts_with((string) $entry->url, 'storage://')) {
            $fileId = filter_var(substr((string) $entry->url, 10), FILTER_VALIDATE_INT);
            if ($fileId === false) {
                return null;
            }
            $storage = new EbookStorageClient();
            if (!$storage->isConfigured()) {
                return null;
            }
            $result = $storage->createDownloadLink((int) $fileId);
            $link = $result['download_link']['url'] ?? null;
            return is_string($link) && $link !== '' ? $link : null;
        }

        $tokenRow = EbookDownloadTokenModel::query()
            ->where('order_id', $order->order_id)
            ->where('delivery_key', $deliveryKey)
            ->first();

        $ttlHours = max(1, (int) ($_ENV['EBOOK_DOWNLOAD_TTL_HOURS'] ?? 48));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttlHours * 3600));

        if ($tokenRow === null) {
            $tokenRow = EbookDownloadTokenModel::create([
                'order_id' => $order->order_id,
                'delivery_key' => $deliveryKey,
                'download_token' => bin2hex(random_bytes(32)),
                'expires_at' => $expiresAt,
                'download_count' => 0,
            ]);
        } elseif (strtotime($tokenRow->expires_at) <= time()) {
            $tokenRow->download_token = bin2hex(random_bytes(32));
            $tokenRow->expires_at = $expiresAt;
            $tokenRow->save();
        }

        $apiUrl = rtrim(
            (string) ($_ENV['API_URL'] ?? 'https://event-manager-with-slimphp.onrender.com'),
            '/'
        );
        return $apiUrl . '/downloads/' . rawurlencode($tokenRow->download_token);
    }

    private function deliveryKeyForBook(OrdersModel $order): ?string
    {
        $metadata = (string) $order->product_name;
        if (str_contains(strtolower($metadata), 'part two')) {
            return 'part_two';
        }
        if (str_contains(strtolower($metadata), 'collection')) {
            return 'collection';
        }
        if (str_contains(strtolower($metadata), 'part one')) {
            return 'part_one';
        }
        return null;
    }
}
