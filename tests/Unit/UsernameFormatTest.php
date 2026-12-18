<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Scanner\UsernameFormat;
use PHPUnit\Framework\TestCase;

final class UsernameFormatTest extends TestCase
{
    public function test_punctuation_rules_are_specific_to_the_module_and_mode(): void
    {
        foreach (['medal', 'donatealerts', 'chaturbate', 'x', 'px500', 'pedsovet', 'livejasmin', 'xhamster'] as $key) {
            self::assertTrue(UsernameFormat::unsupported('username', $key, 'test.name'), $key);
            self::assertSame(in_array($key, ['medal', 'donatealerts', 'chaturbate', 'x', 'px500'], true),
                UsernameFormat::unsupported('username', $key, 'test-name'), $key);
            self::assertFalse(UsernameFormat::unsupported('username', $key, 'Test_01'), $key);
            self::assertFalse(UsernameFormat::unsupported('email', $key, 'test.name@example.test'), $key);
        }

        foreach (['adultism', 'facebook', 'linktree'] as $key) {
            self::assertFalse(UsernameFormat::unsupported('username', $key, 'test.name'), $key);
        }
    }

    public function test_x_accepts_short_legacy_handles_but_rejects_invalid_characters_and_length(): void
    {
        self::assertFalse(UsernameFormat::unsupported('username', 'x', 'A'));
        self::assertFalse(UsernameFormat::unsupported('username', 'x', str_repeat('a', 15)));
        foreach (['', 'a b', '@name', "name\n", str_repeat('a', 16)] as $target) {
            self::assertTrue(UsernameFormat::unsupported('username', 'x', $target));
        }
    }
}
