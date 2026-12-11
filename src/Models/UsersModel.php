<?php

declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsersModel extends Model
{
    protected $table = 'users';

    protected $fillable = [
        'username',
        'password',
        'email',
        'must_change_password'
    ];

    protected $casts = [
        'must_change_password' => 'boolean',
    ];
}