<?php

namespace App\Http\Requests\Concerns;

trait NormalizesPaymentMethodInput
{
    protected function normalizePaymentMethodInput(): void
    {
        $input = [];

        if (is_string($this->input('name'))) {
            $input['name'] = trim($this->input('name'));
        }

        if (is_string($this->input('payment_type'))) {
            $input['payment_type'] = strtolower(trim($this->input('payment_type')));
        }

        if (is_string($this->input('account_number'))) {
            $input['account_number'] = trim($this->input('account_number'));
        }

        if (is_string($this->input('account_type'))) {
            $input['account_type'] = trim($this->input('account_type'));
        }

        if (is_string($this->input('instructions'))) {
            $instructions = trim($this->input('instructions'));
            $input['instructions'] = $instructions === '' ? null : $instructions;
        }

        $this->merge($input);
    }
}
