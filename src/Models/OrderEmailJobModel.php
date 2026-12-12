<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderEmailJobModel extends Model
{
    protected $table = 'order_email_jobs';
    protected $primaryKey = 'id';

    protected $fillable = [
        'order_id',
        'email_type',
        'recipient_email',
        'status',
        'attempts',
        'sent_at',
        'error_message',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'sent_at' => 'datetime',
    ];
}
