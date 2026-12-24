<?php

namespace App\Models;

class User extends Synced
{
    protected $table = 'users';

    protected $hidden = ['business_id', 'deleted_at', 'password', 'pin_key', 'pin_salt', 'pin_check'];

    protected $casts = [
        'outlet_ids' => 'array',
        'active' => 'boolean',
        'password' => 'hashed',
        'pin_key' => 'encrypted',
    ];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function can_do(string $perm): bool
    {
        return $this->active && in_array($perm, $this->role?->permissions ?? [], true);
    }

    /** Daftar outlet kosong berarti semua outlet. */
    public function allows_outlet(string $outletId): bool
    {
        return empty($this->outlet_ids) || in_array($outletId, $this->outlet_ids, true);
    }

    /** @return string[] */
    public function outlets(): array
    {
        return empty($this->outlet_ids) ? Outlet::pluck('id')->all() : $this->outlet_ids;
    }

    public function setPin(string $pin): void
    {
        $this->pin_salt = bin2hex(random_bytes(16));
        $key = \App\Support\Pin::key($pin, $this->pin_salt);
        $this->pin_key = $key;
        $this->pin_check = hash('sha256', $key);
    }
}
