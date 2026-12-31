<?php

namespace App\Services;

use App\Contracts\LoginOtpDelivery;
use App\Exceptions\LoginOtpDeliveryException;
use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class EmailLoginOtpDelivery implements LoginOtpDelivery
{
    public function send(User $user, string $code): void
    {
        if (
            ! app()->environment('testing')
            && in_array(config('mail.default'), ['log', 'array'], true)
        ) {
            throw new LoginOtpDeliveryException(
                'Email OTP delivery requires a configured mail transport.',
            );
        }

        Mail::to($user->email)->send(new LoginOtpMail(
            code: $code,
            recipientName: $user->name,
            supportEmail: (string) config('mail.from.address'),
        ));
    }
}
