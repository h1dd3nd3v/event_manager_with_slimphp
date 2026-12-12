<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EbookDownloadTokenModel extends Model
{
    protected $table = 'ebook_download_tokens';
    protected $primaryKey = 'id';

    protected $fillable = [
        'order_id',
        'delivery_key',
        'download_token',
        'expires_at',
        'download_count',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'download_count' => 'integer',
    ];
}
