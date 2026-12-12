<?php

use Slim\App;

return function (App $app) {
    (require __DIR__ . "/Routes/UserRoutes.php")($app);
    (require __DIR__ . "/Routes/EventsRoutes.php")($app);
    (require __DIR__ . "/Routes/StripeRoutes.php")($app);
    (require __DIR__ . "/Routes/OrderRoutes.php")($app);
    (require __DIR__ . "/Routes/PublishingRoutes.php")($app);
    (require __DIR__ . "/Routes/RoyalHonoreesRoutes.php")($app);
    (require __DIR__ . "/Routes/EbookDetailsRoutes.php")($app);
    (require __DIR__ . "/Routes/EmailRoutes.php")($app);
    $app->get('/downloads/{token}', [\App\Controllers\DownloadsController::class, 'ebook']);
};