<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\StripeEventsModel;
use App\Models\OrdersModel;
use App\Services\OrderEmailService;
use App\Utilities\ShippingCountries;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Stripe\StripeClient;
use Throwable;

class StripeController
{
    public function cancelled(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $body = $request->getParsedBody();
        $sessionId = $query['session_id'] ?? (is_array($body) ? ($body['session_id'] ?? null) : null);

        if (!is_string($sessionId) || !preg_match('/^cs_(?:test|live)_[A-Za-z0-9]+$/', $sessionId)) {
            return $this->jsonResponse($response, [
                'error' => 'A valid Checkout Session ID is required.',
            ], 400);
        }

        try {
            $order = OrdersModel::query()
                ->where('checkout_session_id', $sessionId)
                ->first();
            if ($order === null) {
                return $this->jsonResponse($response, [
                    'error' => 'Checkout Session was not found.',
                ], 404);
            }

            if ($order->payment_status === 'pending') {
                $order->payment_status = 'cancelled';
                $order->save();
            }

            if ($order->customer_email === null || $order->customer_email === '') {
                $secretKey = $_ENV['STRIPE_SECRET_KEY'] ?? '';
                if ($secretKey !== '') {
                    $stripe = new StripeClient($secretKey);
                    $session = $stripe->checkout->sessions->retrieve($sessionId);
                    $order->customer_email = $session->customer_details->email
                        ?? $session->customer_email
                        ?? $order->customer_email;
                    $order->customer_name = $session->customer_details->name
                        ?? $session->customer_details->first_name
                        ?? $order->customer_name;
                    $order->save();
                }
            }

            $emailService = new OrderEmailService();
            $emailService->enqueue(
                $order->order_id,
                'checkout_cancelled',
                $order->customer_email
            );
            $emailService->enqueue(
                $order->order_id,
                'admin_failure_notification'
            );
            $emailService->processPending($order->order_id);

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Checkout cancellation recorded.',
            ]);
        } catch (Throwable $error) {
            error_log('Failed to record checkout cancellation: ' . get_class($error) . ': ' . $error->getMessage());
            return $this->jsonResponse($response, [
                'error' => 'Unable to record checkout cancellation.',
            ], 500);
        }
    }
    public function create_checkout_session(Request $request, Response $response): Response
    {
        $secretKey = $_ENV['STRIPE_SECRET_KEY'];
        $priceId = $_ENV['STRIPE_PRICE_ID'];
        $domain = rtrim($_ENV['DOMAIN'], '/');

        $missingVariables = [];
        foreach ([
            'STRIPE_SECRET_KEY' => $secretKey,
            'STRIPE_PRICE_ID' => $priceId,
            'DOMAIN' => $domain,
        ] as $name => $value) {
            if ($value === '') {
                $missingVariables[] = $name;
            }
        }

        if ($missingVariables !== []) {
            $message = 'Missing required environment variable(s): ' . implode(', ', $missingVariables) . '.';
            error_log('Stripe Checkout configuration error: ' . $message);
            return $this->jsonResponse($response, ['error' => $message], 500);
        }

        if (
            !filter_var($domain, FILTER_VALIDATE_URL)
            || !in_array(parse_url($domain, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            $message = 'Invalid DOMAIN: set it to an absolute http or https URL.';
            error_log('Stripe Checkout configuration error: ' . $message);
            return $this->jsonResponse($response, [
                'error' => $message,
            ], 500);
        }

        try {
            $stripe = new StripeClient($secretKey);
            $session = $stripe->checkout->sessions->create([
                'mode' => 'payment',
                'billing_address_collection' => 'auto',
                'phone_number_collection' => [
                    'enabled' => true,
                ],
                'automatic_tax' => [
                    'enabled' => false,
                ],
                'allow_promotion_codes' => false,
                'submit_type' => 'auto',
                'shipping_address_collection' => [
                    'allowed_countries' => ShippingCountries::allowed(),
                ],
                'name_collection' => [
                    'individual' => [
                        'enabled' => true,
                        'optional' => true,
                    ],
                ],
                'line_items' => [
                    [
                        'price' => $priceId,
                        'quantity' => 1,
                    ],
                ],
                'success_url' => $domain . '/checkout/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $domain . '/checkout/cancelled',
            ]);

            if (empty($session->url)) {
                throw new \RuntimeException('Stripe did not return a Checkout URL.');
            }

            try {
                StripeEventsModel::logCheckoutSession($session);
            } catch (Throwable $error) {
                error_log(
                    'Stripe Checkout session was created but could not be logged: '
                    . get_class($error) . ': ' . $error->getMessage()
                );

                return $this->jsonResponse($response, [
                    'error' => 'Checkout was created, but its record could not be saved.',
                    'session_id' => $session->id,
                ], 500);
            }

            return $this->jsonResponse($response, ['url' => $session->url]);
        } catch (Throwable $error) {
            error_log(
                'Failed to create Stripe Checkout session: '
                . get_class($error) . ': ' . $error->getMessage()
            );
            return $this->stripeErrorResponse(
                $response,
                'Unable to create the Stripe Checkout session.',
                $error
            );
        }
    }

    public function checkout_session(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $sessionId = $query['session_id'] ?? null;

        if (
            !is_string($sessionId)
            || !preg_match('/^cs_(?:test|live)_[A-Za-z0-9]+$/', $sessionId)
        ) {
            return $this->jsonResponse($response, [
                'error' => 'A valid Checkout Session ID is required.',
            ], 400);
        }

        try {
            $event = StripeEventsModel::query()
                ->where('checkout_session_id', $sessionId)
                ->orderByDesc('stripe_created_at')
                ->first();

            if ($event === null) {
                return $this->jsonResponse($response, [
                    'error' => 'No saved record was found for this Checkout Session.',
                ], 404);
            }

            return $this->jsonResponse($response, [
                'sessionId' => $event->checkout_session_id,
                'status' => $event->payload['status']
                    ?? $event->payload['data']['object']['status']
                    ?? null,
                'paymentStatus' => $event->payment_status,
                'amountTotal' => $event->amount_total,
                'currency' => $event->currency,
            ]);
        } catch (Throwable $error) {
            error_log(
                'Failed to read Stripe Checkout session record: '
                . get_class($error) . ': ' . $error->getMessage()
            );
            return $this->jsonResponse($response, [
                'error' => 'Unable to read the Checkout Session record.',
            ], 500);
        }
    }

    public function checkout_events(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $page = $this->positiveInteger($query['page'] ?? null, 1);
        $perPage = min($this->positiveInteger($query['per_page'] ?? null, 20), 100);

        try {
            $events = StripeEventsModel::query()
                ->select([
                    'id',
                    'stripe_event_id',
                    'type',
                    'livemode',
                    'checkout_session_id',
                    'payment_intent_id',
                    'customer_email',
                    'amount_total',
                    'currency',
                    'payment_status',
                    'stripe_created_at',
                    'received_at',
                    'processing_status',
                ])
                ->whereNotNull('checkout_session_id')
                ->orderByDesc('stripe_created_at')
                ->paginate($perPage, ['*'], 'page', $page);

            return $this->jsonResponse($response, [
                'data' => $events->items(),
                'pagination' => [
                    'currentPage' => $events->currentPage(),
                    'perPage' => $events->perPage(),
                    'total' => $events->total(),
                    'lastPage' => $events->lastPage(),
                ],
            ]);
        } catch (Throwable $error) {
            error_log(
                'Failed to read Stripe Checkout event records: '
                . get_class($error) . ': ' . $error->getMessage()
            );
            return $this->jsonResponse($response, [
                'error' => 'Unable to read Checkout event records.',
            ], 500);
        }
    }

    private function positiveInteger($value, int $default): int
    {
        if (!is_string($value) && !is_int($value)) {
            return $default;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validated === false ? $default : $validated;
    }

    private function stripeErrorResponse(
        Response $response,
        string $message,
        Throwable $error
    ): Response {
        $payload = ['error' => $message];

        if (filter_var($_ENV['APP_DEBUG'], FILTER_VALIDATE_BOOLEAN)) {
            $payload['details'] = get_class($error) . ': ' . $error->getMessage();
        }

        return $this->jsonResponse($response, $payload, 500);
    }

    private function jsonResponse(
        Response $response,
        array $payload,
        int $status = 200
    ): Response {
        $response->getBody()->write((string) json_encode($payload));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
