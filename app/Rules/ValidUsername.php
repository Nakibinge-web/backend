<?php

namespace App\Rules;

use App\Models\UsedUsername;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidUsername implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null)
    {
    }

    /**
     * Validate username format and permanent global uniqueness:
     * - 3 to 30 characters
     * - Letters, numbers, and special characters are all accepted (plain letters without
     *   numbers/special characters are also accepted)
     * - No whitespace or control characters
     * - Once a username has been used, no one can use it again
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return;
        }

        $length = mb_strlen($raw);
        if ($length < 3 || $length > 30) {
            // Let Laravel's min:3 / max:30 rules report length errors without duplication.
            return;
        }

        if (!preg_match('/^[^\s\x00-\x1F\x7F]+$/u', $raw)) {
            $fail('Username cannot contain spaces. Letters, numbers, and special characters are allowed.');
            return;
        }

        if (UsedUsername::isUnavailable($raw, $this->ignoreUserId)) {
            $fail('This username has already been used and cannot be reused. Please choose a different username.');
        }
    }
}
