<?php

declare(strict_types=1);

namespace App\Routes;

use App\Controllers\EbookDetailsController;
use Slim\App;

return function (App $app): void {
    $app->post('/ebook-details', [EbookDetailsController::class, 'create_ebook_details']);
};
