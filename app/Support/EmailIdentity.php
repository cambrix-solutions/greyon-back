<?php

namespace App\Support;

/**
 * Compare email addresses the way Google account identity works for Gmail.
 *
 * Gmail (and googlemail.com) ignore dots in the local part and treat +tags as
 * the same mailbox, and Google OAuth always returns the account's primary
 * address. Invites may have been sent to an alias, so staff matching must
 * fold those forms before comparing.
 *
 * Non-Gmail domains stay exact (after lowercase + trim).
 */
class EmailIdentity
{
    public static function normalize(string $email): string
    {
        $email = strtolower(trim($email));

        if ($email === '' || ! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);

        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = explode('+', $local, 2)[0];
            $local = str_replace('.', '', $local);

            return $local.'@gmail.com';
        }

        return $email;
    }

    public static function matches(string $a, string $b): bool
    {
        $left = self::normalize($a);
        $right = self::normalize($b);

        return $left !== '' && $left === $right;
    }
}
