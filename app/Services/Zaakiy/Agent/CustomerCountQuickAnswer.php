<?php

namespace App\Services\Zaakiy\Agent;

final class CustomerCountQuickAnswer
{
    /**
     * Only recognize complete, unfiltered English count requests. Everything
     * else goes through the normal planner, including conversational follow-ups.
     */
    public static function metric(string $message): ?string
    {
        $message = strtolower(trim($message));
        $message = preg_replace('/[?.!]+$/', '', $message) ?? $message;
        $message = preg_replace('/\s+/', ' ', $message) ?? $message;

        $subject = '(?:(active) )?(customers?|owners?|tenants?|vendors?)';
        $patterns = [
            "/^how many {$subject}(?: are there| do we have)?$/",
            "/^(?:show|give me|what is) (?:the )?{$subject} count$/",
            "/^(?:show|give me) (?:the )?count of {$subject}$/",
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message, $matches) === 1) {
                $subject = rtrim($matches[2], 's').'s';

                return (! empty($matches[1]) ? 'active_' : '')
                    .($subject === 'customers' && empty($matches[1]) ? 'total_customers' : $subject);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $metrics */
    public static function format(string $metric, array $metrics): ?string
    {
        $labels = [
            'total_customers' => 'customers',
            'active_customers' => 'active customers',
            'owners' => 'owners',
            'active_owners' => 'active owners',
            'tenants' => 'tenants',
            'active_tenants' => 'active tenants',
            'vendors' => 'vendors',
            'active_vendors' => 'active vendors',
        ];
        if (! isset($labels[$metric]) || ! isset($metrics[$metric]) || ! is_int($metrics[$metric]) || $metrics[$metric] < 0) {
            return null;
        }

        $label = $metrics[$metric] === 1 ? rtrim($labels[$metric], 's') : $labels[$metric];

        return number_format($metrics[$metric]).' '.$label.' in the active branch.';
    }
}
