<?php

namespace App\Rules;

use Illuminate\Validation\Rules\Password;

/**
 * The one password rule for every place a person chooses a password:
 * profile change, first-login change, reset by emailed link, and accounts
 * created by staff. At least 8 characters with upper and lower case, a
 * number and a symbol (the same rule the forms show).
 */
class StrongPassword
{
    public static function rule(): Password
    {
        return Password::min(8)->mixedCase()->numbers()->symbols();
    }
}
