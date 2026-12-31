<?php

namespace App\Exceptions;

use RuntimeException;

class AccountDeactivatedException extends RuntimeException
{
    public const MESSAGE = 'This account has been deactivated. Contact a super admin to reactivate it.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
