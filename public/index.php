<?php
declare(strict_types=1);

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Dotenv\Dotenv;
use Tuupola\Middleware\CorsMiddleware;

require __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();

$app = AppFactory::create();

$app->add(function (Request $request, $handler): Response {

    $allowedOrigins = [
        'http://localhost:5173',
        'http://localhost:5174',

        // Local network
        // 'http://100.115.149.56:5173',
        // 'http://10.195.128.9:5173',
        // 'http://10.195.128.9',

        // Replace with your deployed frontend
        'https://aaa.mysankofa.org',
        'https://admindashboard.mysankofa.org',
        'https://dashboard.mysankofa.org',
        'https://www.mysankofa.org',
        'https://mysankofa.org',
        'https://update2.mysankofa.org'
    ];
    $configuredOrigins = trim((string) ($_ENV['CORS_ORIGINS'] ?? getenv('CORS_ORIGINS') ?: ''));
    if ($configuredOrigins !== '') {
        foreach (array_filter(array_map('trim', explode(',', $configuredOrigins))) as $configuredOrigin) {
            $parts = parse_url(trim($configuredOrigin));
            if (
                is_array($parts)
                && isset($parts['scheme'], $parts['host'])
                && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            ) {
                $normalizedOrigin = strtolower($parts['scheme']) . '://' . $parts['host'];
                if (isset($parts['port'])) {
                    $normalizedOrigin .= ':' . $parts['port'];
                }
                $allowedOrigins[] = $normalizedOrigin;
            }
        }
    }
    $allowedOrigins = array_values(array_unique($allowedOrigins));

    $origin = $request->getHeaderLine('Origin');

    // Handle preflight requests
    if ($request->getMethod() === 'OPTIONS') {

        $response = new \Slim\Psr7\Response();

        if (in_array($origin, $allowedOrigins, true)) {
            return $response
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Credentials', 'true')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                ->withHeader(
                    'Access-Control-Allow-Headers',
                    'Origin, X-Requested-With, Content-Type, Accept, Authorization'
                )
                ->withHeader('Access-Control-Max-Age', '86400');
        }

        return $response;
    }

    $response = $handler->handle($request);

    if (in_array($origin, $allowedOrigins, true)) {
        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Credentials', 'true')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
            ->withHeader(
                'Access-Control-Allow-Headers',
                'Origin, X-Requested-With, Content-Type, Accept, Authorization'
            );
    }

    return $response;
});

require __DIR__ . '/../src/database.php';

$app->addBodyParsingMiddleware();

$app->get('/', function (Request $request, Response $response) {
    $response->getBody()->write("Hello world!");
    return $response;
});

(require __DIR__ . '/../src/routes.php')($app);

$app->run();