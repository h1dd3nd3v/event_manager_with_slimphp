<?php

declare(strict_types=1);

namespace App\Routes;

use Slim\App;
use App\Controllers\UsersController;
use App\Middleware\AuthMiddleware;
use Slim\Routing\RouteCollectorProxy;

return function (App $app) {
    $app->group('/users', function (RouteCollectorProxy $group) {
        $group->post('', [UsersController::class, 'create_user'])
            ->add(new AuthMiddleware());
        $group->post('/login', [UsersController::class, 'login_user']);
        $group->get('/me', [UsersController::class, 'get_current_user'])
            ->add(new AuthMiddleware());
        $group->patch('/password', [UsersController::class, 'update_password'])
            ->add(new AuthMiddleware());
    });
};