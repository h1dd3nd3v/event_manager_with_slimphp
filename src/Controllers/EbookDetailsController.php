<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\EbookDetailsModel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

class EbookDetailsController
{
    public function create_ebook_details(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();

        $name = is_array($body) && is_string($body['name'] ?? null)
            ? trim($body['name'])
            : '';
        $email = is_array($body) && is_string($body['email'] ?? null)
            ? trim($body['email'])
            : '';
        $phone = is_array($body) && is_string($body['phone'] ?? null)
            ? trim($body['phone'])
            : '';
        $newsletterSignup = is_array($body)
            ? ($body['newsletter_signup'] ?? null)
            : null;

        if (preg_match('/\A.{1,255}\z/u', $name) !== 1) {
            return $this->jsonResponse($response, [
                'error' => 'A name of 1 to 255 characters is required.',
            ], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            return $this->jsonResponse($response, [
                'error' => 'A valid email address of no more than 255 characters is required.',
            ], 400);
        }

        if ($phone === '' || strlen($phone) > 32) {
            return $this->jsonResponse($response, [
                'error' => 'A phone number of 1 to 32 characters is required.',
            ], 400);
        }

        if (
            $newsletterSignup === true
            || $newsletterSignup === 1
            || $newsletterSignup === '1'
            || $newsletterSignup === 'true'
        ) {
            $newsletterSignup = true;
        } elseif (
            $newsletterSignup === false
            || $newsletterSignup === 0
            || $newsletterSignup === '0'
            || $newsletterSignup === 'false'
        ) {
            $newsletterSignup = false;
        } else {
            return $this->jsonResponse($response, [
                'error' => 'newsletter_signup must be a boolean.',
            ], 400);
        }

        try {
            $ebookDetails = EbookDetailsModel::create([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'newsletter_signup' => $newsletterSignup,
            ]);

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'eBook request details saved successfully.',
                'data' => [
                    'id' => $ebookDetails->id,
                ],
            ], 201);
        } catch (Throwable $error) {
            error_log(
                'Failed to save eBook request details: '
                . get_class($error) . ': ' . $error->getMessage()
            );

            return $this->jsonResponse($response, [
                'error' => 'Unable to save eBook request details.',
            ], 500);
        }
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
