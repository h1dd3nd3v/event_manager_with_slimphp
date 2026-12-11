<?php

declare(strict_types=1);

namespace App\Routes;

use App\Controllers\EmailController;
use App\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    $app->group('/emails', function (RouteCollectorProxy $group): void {
        $group->post('/test', [EmailController::class, 'test'])
            ->add(new AuthMiddleware());
    });
};
