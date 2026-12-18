<?php

declare(strict_types=1);

namespace Xaraya\Tests\Support;

use DateTimeImmutable;
use RuntimeException;
use Xaraya\Kernel\App;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Kernel\Auth\User;

/** Plays the authenticator app: RFC 6238 codes worked out here, not with the library under test. */
final class Codes
{
    public static function at(string $secret, DateTimeImmutable|int $when): string
    {
        $bits = '';
        foreach (str_split($secret) as $letter) {
            $bits .= sprintf('%05b', strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $letter));
        }
        $key = implode('', array_map(static fn(string $byte): string => chr((int) bindec($byte)), str_split(substr($bits, 0, 8 * intdiv(strlen($bits), 8)), 8)));
        $hash = hash_hmac('sha1', pack('J', intdiv(is_int($when) ? $when : $when->getTimestamp(), 30)), $key, true);
        $word = unpack('N', $hash, ord($hash[19]) & 0xF);

        return sprintf('%06d', ($word === false ? 0 : $word[1] & 0x7FFFFFFF) % 1_000_000);
    }

    /** Six digits that are not a code around $when. */
    public static function wrong(string $secret, DateTimeImmutable $when): string
    {
        $near = array_map(static fn(int $i): string => self::at($secret, $when->getTimestamp() + 30 * $i), range(-3, 3));
        for ($code = 0; in_array(sprintf('%06d', $code), $near, true); $code++) {
        }

        return sprintf('%06d', $code);
    }

    /**
     * Turns the step on with the code of $when.
     *
     * @return array{secret: string, codes: list<string>}
     */
    public static function turnOn(App $app, User $user, DateTimeImmutable $when): array
    {
        $steps = $app->container()->get(SecondStep::class);
        $secret = $steps->newSecret();

        return ['secret' => $secret, 'codes' => $steps->turnOn($user, $secret, self::at($secret, $when), $when) ?? throw new RuntimeException('Not turned on')];
    }
}
