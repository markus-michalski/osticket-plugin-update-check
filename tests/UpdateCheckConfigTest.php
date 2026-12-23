<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/OsTicketStubs.php';
require_once dirname(__DIR__) . '/config.php';

/**
 * osTicket reads size and maximum length only from a field's "configuration"
 * array; without it a text field is limited to 30 characters.
 */
#[CoversNothing]
class UpdateCheckConfigTest extends TestCase
{
    #[Test]
    #[DataProvider('fieldSizes')]
    public function fieldSizeAndLengthAreSetInTheConfiguration(string $name, int $size, int $length): void
    {
        $options = (new \UpdateCheckConfig())->getOptions()[$name]->options;

        $this->assertSame(['size' => $size, 'length' => $length], $options['configuration'] ?? null);
        $this->assertArrayNotHasKey('size', $options);
        $this->assertArrayNotHasKey('maxlength', $options);
    }

    /**
     * osTicket applies its password policy to a password field without its own
     * validator, which rejects values longer than 128 characters.
     */
    #[Test]
    public function tokenIsNotValidatedAsAPassword(): void
    {
        $options = (new \UpdateCheckConfig())->getOptions()['github_token']->options;

        $this->assertSame('noop', $options['validator'] ?? null);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function fieldSizes(): iterable
    {
        yield 'check interval' => ['cache_ttl', 5, 4];
        yield 'GitHub token' => ['github_token', 50, 255];
    }
}
