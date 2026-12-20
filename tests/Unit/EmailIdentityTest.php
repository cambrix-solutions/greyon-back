<?php

namespace Tests\Unit;

use App\Support\EmailIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmailIdentityTest extends TestCase
{
    #[DataProvider('normalizeCases')]
    public function test_normalize(string $input, string $expected): void
    {
        $this->assertSame($expected, EmailIdentity::normalize($input));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function normalizeCases(): array
    {
        return [
            'trim and lower' => ['  Ada@Example.COM ', 'ada@example.com'],
            'gmail plus tag' => ['rernvirak5+greyon-prod@gmail.com', 'rernvirak5@gmail.com'],
            'gmail dots' => ['re.rn.virak5@gmail.com', 'rernvirak5@gmail.com'],
            'googlemail folds to gmail' => ['R.E.R+tag@googlemail.com', 'rer@gmail.com'],
            'non-gmail keeps plus and dots' => ['dara+hotel@example.com', 'dara+hotel@example.com'],
            'empty' => ['  ', ''],
        ];
    }

    public function test_matches_gmail_aliases_and_rejects_other_mailboxes(): void
    {
        $this->assertTrue(EmailIdentity::matches(
            'rernvirak5+greyon-prod@gmail.com',
            'rernvirak5@gmail.com'
        ));
        $this->assertTrue(EmailIdentity::matches(
            'rer.nvirak5@googlemail.com',
            'rernvirak5@gmail.com'
        ));
        $this->assertFalse(EmailIdentity::matches(
            'rernvirak5@gmail.com',
            'other.person@gmail.com'
        ));
        $this->assertFalse(EmailIdentity::matches(
            'dara+hotel@example.com',
            'dara@example.com'
        ));
        $this->assertTrue(EmailIdentity::matches(
            'Dara@Example.com',
            'dara@example.com'
        ));
    }
}
