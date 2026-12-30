<?php

namespace App\Contracts;

use App\Models\User;

interface LoginOtpDelivery
{
    public function send(User $user, string $code): void;
}
