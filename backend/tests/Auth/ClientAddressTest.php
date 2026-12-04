<?php

declare(strict_types=1);

namespace Wohnpilot\Tests\Auth;

use PDO;
use PHPUnit\Framework\TestCase;
use Wohnpilot\Auth\ClientAddress;
use Wohnpilot\Auth\KioskDevices;
use Wohnpilot\Auth\LoginFailed;

/** Who failed attempts count for, and the limits on guessing a kiosk code. */
final class ClientAddressTest extends TestCase
{
    public function testIpv6CountsPerSlash64(): void
    {
        self::assertSame('192.0.2.7', ClientAddress::of('192.0.2.7'));
        self::assertSame('192.0.2.7', ClientAddress::of('::ffff:192.0.2.7'));
        self::assertSame('2001:db8:1:2::/64', ClientAddress::of('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        self::assertSame(ClientAddress::of('2001:db8:1:2::1'), ClientAddress::of('2001:db8:1:2:ffff::9'), 'any address of the same /64');
        self::assertNotSame(ClientAddress::of('2001:db8:1:2::1'), ClientAddress::of('2001:db8:1:3::1'));
        self::assertSame('unknown', ClientAddress::of('unknown'));
    }

    public function testKioskCodesCannotBeGuessedFromManyAddresses(): void
    {
        $devices = new KioskDevices(new PDO('sqlite::memory:'), static fn (): int => 1_800_000_000);
        $code = $devices->createCode('christian')['code'];
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < KioskDevices::MAX_ATTEMPTS_ALL; $i++) {
            self::assertNull($devices->pair($wrong, 'Tablet', "198.51.100.$i"));
        }

        $this->expectException(LoginFailed::class);
        $devices->pair($code, 'Tablet', '203.0.113.1');
    }
}
