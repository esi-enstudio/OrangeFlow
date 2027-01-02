<?php

namespace App\Http\Requests\Concerns;

use App\Enums\BillingCycle;
use App\Support\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesPlanInput
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function planRules(?int $ignorePlanId = null, bool $updating = false): array
    {
        $slugRules = $updating
            ? ['sometimes', 'required', 'string', 'max:255']
            : ['required', 'string', 'max:255'];

        $slugRules[] = 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
        $slugRules[] = $ignorePlanId === null
            ? Rule::unique('plans', 'slug')
            : Rule::unique('plans', 'slug')->ignore($ignorePlanId);

        return [
            'name' => $updating
                ? ['sometimes', 'required', 'string', 'max:255']
                : ['required', 'string', 'max:255'],
            'slug' => $slugRules,
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_popular' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'prices' => ['sometimes', 'array', 'list', 'max:3'],
            'prices.*' => ['required', 'array'],
            'prices.*.billing_cycle' => [
                'required',
                'string',
                Rule::enum(BillingCycle::class),
                'distinct',
            ],
            'prices.*.price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'prices.*.discount' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'prices.*.duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'feature_ids' => ['sometimes', 'array', 'list'],
            'feature_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('features', 'id'),
            ],
            'limits' => ['sometimes', 'array', 'max:50'],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
        ];
    }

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
        try {
            return Money::normalize((string) $value);
        } catch (\ValueError) {
            return null;
        }
    }
}
