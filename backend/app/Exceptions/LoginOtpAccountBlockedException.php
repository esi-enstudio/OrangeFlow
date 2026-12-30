<?php

namespace App\Exceptions;

use RuntimeException;

class LoginOtpAccountBlockedException extends RuntimeException
{
    public const MESSAGE = 'This account is blocked after too many incorrect sign-in codes. Contact a super admin to unblock it.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
