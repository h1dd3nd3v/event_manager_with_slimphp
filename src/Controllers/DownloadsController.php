<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\EbookDownloadTokenModel;
use App\Models\OrdersModel;
use App\Models\PublishingModel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

class DownloadsController
{
    public function ebook(Request $request, Response $response, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $this->textResponse($response, 'Invalid or expired download link.', 404);
        }

        try {
            $download = EbookDownloadTokenModel::query()
                ->where('download_token', $token)
                ->first();

            if ($download === null || strtotime((string) $download->expires_at) <= time()) {
                return $this->textResponse($response, 'Invalid or expired download link.', 404);
            }

            $order = OrdersModel::query()
                ->where('order_id', $download->order_id)
                ->where('payment_status', 'paid')
                ->where('product_format', 'ebook')
                ->first();
            if ($order === null) {
                return $this->textResponse($response, 'Download unavailable for this order.', 403);
            }

            $entry = PublishingModel::query()
                ->where('delivery_key', $download->delivery_key)
                ->first();
            if ($entry === null || empty($entry->url)) {
                return $this->textResponse($response, 'The eBook is temporarily unavailable.', 404);
            }

            $download->download_count = (int) $download->download_count + 1;
            $download->save();

            return $response
                ->withHeader('Location', (string) $entry->url)
                ->withStatus(302);
        } catch (Throwable $error) {
            error_log('Failed to process eBook download: ' . get_class($error) . ': ' . $error->getMessage());
            return $this->textResponse($response, 'Unable to process download.', 500);
        }
    }

    private function textResponse(
        Response $response,
        string $message,
        int $status
    ): Response {
        $response->getBody()->write($message);
        return $response
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withStatus($status);
    }
}
