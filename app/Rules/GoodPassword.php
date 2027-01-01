<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class GoodPassword implements ValidationRule
{
    /**
     * Validate that a password meets "Good" or "Strong" strength:
     * at least 8 characters and at least 2 of 3 character classes
     * (uppercase & lowercase letters, numbers, symbols).
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $password = (string) $value;

        // Let Laravel's min:8 rule handle the short-password message cleanly.
        if (mb_strlen($password) < 8) {
            return;
        }

        $hasMixedCase = preg_match('/[A-Z]/', $password) && preg_match('/[a-z]/', $password);
        $hasNumber = (bool) preg_match('/[0-9]/', $password);
        $hasSymbol = (bool) preg_match('/[^A-Za-z0-9]/', $password);

        $criteriaMet = ($hasMixedCase ? 1 : 0) + ($hasNumber ? 1 : 0) + ($hasSymbol ? 1 : 0);

        if ($criteriaMet < 2) {
            $fail('Password must be Good or Strong (at least 8 characters and include at least 2 of: uppercase & lowercase letters, numbers, or symbols).');
        }
    }
}
