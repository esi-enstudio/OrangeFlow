<?php

namespace App\Support;

final class PlanLimitWarnings
{
    /**
     * @param  array<string, mixed>  $currentLimits
     * @param  array<string, mixed>  $targetLimits
     * @return array<int, array{key: string, current_limit: int, target_limit: int, message: string}>
     */
    public static function compare(array $currentLimits, array $targetLimits): array
    {
        $warnings = [];

        foreach ($currentLimits as $key => $currentLimit) {
            if (! is_string($key) || $currentLimit === null || ! array_key_exists($key, $targetLimits)) {
                continue;
            }

            $targetLimit = $targetLimits[$key];

            if ($targetLimit === null) {
                continue;
            }

            $current = (int) $currentLimit;
            $target = (int) $targetLimit;

            if ($target < $current) {
                $warnings[] = [
                    'key' => $key,
                    'current_limit' => $current,
                    'target_limit' => $target,
                    'message' => "The target plan limits {$key} below {$current}.",
                ];
            }
        }

        return $warnings;
    }
}
