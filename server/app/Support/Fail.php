<?php

namespace App\Support;

/** Kesalahan yang pesannya boleh dibaca pengguna. */
class Fail extends \RuntimeException
{
    public function __construct(string $message, public int $status = 422, public array $extra = [])
    {
        parent::__construct($message);
    }

    public function render()
    {
        return response()->json(['message' => $this->getMessage()] + $this->extra, $this->status);
    }

    public function report(): bool
    {
        return true; // tidak perlu masuk log
    }
}
