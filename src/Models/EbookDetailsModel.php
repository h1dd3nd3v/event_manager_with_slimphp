<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EbookDetailsModel extends Model
{
    protected $table = 'ebook_details';

    protected $fillable = [
        'name',
        'email',
        'phone',
        'newsletter_signup',
    ];

    protected $casts = [
        'newsletter_signup' => 'boolean',
    ];
}
