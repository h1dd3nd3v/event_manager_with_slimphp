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
        $name = htmlspecialchars((string) ($order->customer_name ?: 'MySankofa Customer'), ENT_QUOTES, 'UTF-8');
        $product = htmlspecialchars((string) $order->product_name, ENT_QUOTES, 'UTF-8');

        $subject = 'MySankofa order update';
        $message = 'Your MySankofa order has been updated.';
        $downloadUrl = null;

        if ($job->email_type === 'payment_confirmation') {
            $subject = 'Payment confirmation - ' . $order->product_name;
            $message = 'Thank you, ' . $name . '. Your payment for ' . $product
                . ' was successful.';
        } elseif ($job->email_type === 'ebook_delivery') {
            $subject = 'Your MySankofa eBook is ready';
            $downloadUrl = $this->createDownloadUrl($order);
            $message = 'Thank you, ' . $name . '. Your eBook is ready.'
                . ($downloadUrl ? ' Download it here: ' . $downloadUrl : '');
        } elseif ($job->email_type === 'paperback_confirmation') {
            $subject = 'Paperback order confirmed - ' . $order->product_name;
            $message = 'Thank you, ' . $name . '. Your paperback order is confirmed.'
                . ' We will prepare it for shipping.';
        } elseif ($job->email_type === 'payment_failed') {
            $subject = 'Payment failed - ' . $order->product_name;
            $message = 'We could not complete payment for ' . $product
                . '. Please try checkout again.';
        } elseif ($job->email_type === 'checkout_expired') {
            $subject = 'Checkout expired - ' . $order->product_name;
            $message = 'Your MySankofa checkout for ' . $product
                . ' has expired. You may start a new checkout when ready.';
        } elseif ($job->email_type === 'checkout_cancelled') {
            $subject = 'Checkout cancelled - ' . $order->product_name;
            $message = 'Your MySankofa checkout for ' . $product
                . ' was cancelled. You have not been charged.';
        } elseif ($job->email_type === 'checkout_creation_failed') {
            $subject = 'Unable to start MySankofa checkout';
            $message = 'We could not start checkout for ' . $product
                . '. Please try again or contact support.';
        } elseif ($job->email_type === 'admin_payment_notification') {
            $subject = 'New paid MySankofa order';
            $message = 'A payment was received for order ' . $order->order_id
                . ' - ' . $order->product_name . '.';
        } elseif ($job->email_type === 'admin_failure_notification') {
            $subject = 'MySankofa checkout failure';
            $message = 'Checkout/order ' . $order->order_id
                . ' failed or expired. Current status: ' . $order->payment_status . '.';
        }

        $htmlMessage = nl2br($message);
        $html = '<div style="font-family:Arial,sans-serif;color:#333;">'
            . '<h1 style="color:#173f35;">MySankofa</h1>'
            . '<p>' . $htmlMessage . '</p>';
        if ($downloadUrl !== null) {
            $html .= '<p><a href="' . htmlspecialchars($downloadUrl, ENT_QUOTES, 'UTF-8')
                . '" style="display:inline-block;padding:12px 20px;background:#59336e;color:#fff;text-decoration:none;">'
                . 'Download eBook</a></p>';
        }
        $html .= '<p>Warm regards,<br><strong>The MySankofa Team</strong></p></div>';

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => strip_tags(str_replace('<br>', "\n", $html)),
        ];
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
