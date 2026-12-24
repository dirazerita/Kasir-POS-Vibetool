<?php

namespace App\Models;

class Chat extends Base
{
    protected $table = 'chats';

    protected $casts = [
        'bot' => 'boolean',
        'unread' => 'integer',
        'last_at' => 'datetime',
        'window_until' => 'datetime',
    ];
}
