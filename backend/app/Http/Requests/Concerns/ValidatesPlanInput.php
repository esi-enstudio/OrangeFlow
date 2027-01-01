<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

trait ValidatesPlanInput
{
    protected function preparePlanInput(): void
    {
        $input = [];

        if (is_string($this->input('name'))) {
            $input['name'] = trim($this->input('name'));
        }

        if (is_string($this->input('slug'))) {
            $input['slug'] = strtolower(trim($this->input('slug')));
        }

        if (is_string($this->input('description'))) {
            $description = trim($this->input('description'));
            $input['description'] = $description === '' ? null : $description;
        }

        $prices = $this->input('prices');

        if (is_array($prices)) {
            foreach ($prices as $index => $price) {
                if (is_array($price) && is_string($price['billing_cycle'] ?? null)) {
                    $prices[$index]['billing_cycle'] = strtolower(trim($price['billing_cycle']));
                }
            }

            $input['prices'] = $prices;
        }

        $this->merge($input);
    }

    protected function validatePlanBusinessRules(Validator $validator): void
    {
        $prices = $this->input('prices');

        if (is_array($prices)) {
            foreach ($prices as $index => $price) {
                if (! is_array($price)) {
                    continue;
                }

                $priceValue = $price['price'] ?? null;
                $discountValue = $price['discount'] ?? null;

                if (! is_numeric($priceValue) || ! is_numeric($discountValue)) {
                    continue;
                }

                $normalizedPrice = $this->normalizeMoneyForComparison($priceValue);
                $normalizedDiscount = $this->normalizeMoneyForComparison($discountValue);

                if (
                    $normalizedPrice !== null
                    && $normalizedDiscount !== null
                    && bccomp($normalizedDiscount, $normalizedPrice, 2) === 1
                ) {
                    $validator->errors()->add(
                        "prices.{$index}.discount",
                        'The discount may not be greater than the price.',
                    );
                }
            }
        }

        $limits = $this->input('limits');

        if (is_array($limits)) {
            foreach (array_keys($limits) as $key) {
                if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,99}$/', $key) !== 1) {
                    $validator->errors()->add(
                        "limits.{$key}",
                        'The limit key must use lowercase letters, numbers, and underscores.',
                    );
                }
            }
        }
    }

    private function normalizeMoneyForComparison(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        if (str_starts_with($normalized, '+')) {
            $normalized = substr($normalized, 1);
        }

        if (str_starts_with($normalized, '.')) {
            $normalized = '0'.$normalized;
        } elseif (str_starts_with($normalized, '-.')) {
            $normalized = '-0'.substr($normalized, 1);
        }

        try {
            return bcadd($normalized, '0', 2);
        } catch (\ValueError) {
            return null;
        }
    }
}
