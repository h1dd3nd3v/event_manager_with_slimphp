<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\MailerService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

class EmailController
{
    public function sendUserCredentials(
        string $recipientEmail,
        string $firstName,
        string $username,
        string $password
    ): bool {
        try {
            $templatePath = __DIR__ . '/../Templates/user_credentials.html';
            $html = file_get_contents($templatePath);
            if ($html === false) {
                throw new \RuntimeException('Unable to load the user credentials email template.');
            }

            $loginUrl = trim((string) ($_ENV['MAIL_LOGIN_URL'] ?? $_ENV['DOMAIN'] ?? 'https://mysankofa.org'));
            if (!filter_var($loginUrl, FILTER_VALIDATE_URL)) {
                $loginUrl = 'https://mysankofa.org';
            }
            $parts = parse_url($loginUrl);
            $query = [];
            if (isset($parts['query']) && is_string($parts['query'])) {
                parse_str($parts['query'], $query);
            }
            $query['change_password'] = 'true';

            $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
            $host = $parts['host'] ?? '';
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $path = $parts['path'] ?? '';
            $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
            $loginUrl = $scheme . $host . $port . $path . '?' . http_build_query($query) . $fragment;

            $supportEmail = trim((string) ($_ENV['MAIL_SUPPORT_EMAIL'] ?? ''));
            $supportLink = 'support team';
            if (filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
                $supportLink = '<a href="mailto:' . htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8')
                    . '" style="color:#59336e;">support team</a>';
            }

            $host = parse_url($loginUrl, PHP_URL_HOST);
            $websiteLabel = is_string($host) && $host !== '' ? 'www.' . $host : 'MySankofa';

            $values = [
                '{{first_name}}' => htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8'),
                '{{username}}' => htmlspecialchars($username, ENT_QUOTES, 'UTF-8'),
                '{{password}}' => htmlspecialchars($password, ENT_QUOTES, 'UTF-8'),
                '{{login_url}}' => htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8'),
                '{{support_link}}' => $supportLink,
                '{{website_label}}' => htmlspecialchars($websiteLabel, ENT_QUOTES, 'UTF-8'),
            ];
            $html = str_replace(array_keys($values), array_values($values), $html);

            $text = "Welcome, {$firstName}!\n\n"
                . "Your MySankofa account has been created.\n\n"
                . "Website: {$loginUrl}\n"
                . "Username: {$username}\n"
                . "Temporary password: {$password}\n\n"
                . "Please change your temporary password immediately after your first login.";

            (new MailerService())->send(
                $recipientEmail,
                $firstName !== '' ? $firstName : $username,
                'Welcome to MySankofa - Your Login Details',
                $html,
                $text
            );

            return true;
        } catch (Throwable $error) {
            error_log(
                'Failed to send user credentials email to '
                . $recipientEmail . ': ' . get_class($error) . ': ' . $error->getMessage()
            );
            return false;
        }
    }

    public function test(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $email = is_array($body) ? trim((string) ($body['email'] ?? '')) : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonResponse($response, [
                'error' => 'A valid email address is required.',
            ], 400);
        }

        try {
            (new MailerService())->send(
                $email,
                'MySankofa Test Recipient',
                'MySankofa email configuration test',
                '<h1>Email configuration working</h1><p>This test message was sent by the MySankofa API.</p>',
                'Email configuration working. This test message was sent by the MySankofa API.'
            );

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Test email sent.',
            ]);
        } catch (InvalidArgumentException $error) {
            return $this->jsonResponse($response, ['error' => $error->getMessage()], 400);
        } catch (Throwable $error) {
            error_log('Failed to send test email: ' . get_class($error) . ': ' . $error->getMessage());
            return $this->jsonResponse($response, [
                'error' => 'Unable to send test email.',
            ], 500);
        }
    }

    private function jsonResponse(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
