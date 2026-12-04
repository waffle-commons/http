<?php

declare(strict_types=1);

// Overrides function_exists() in the Uri namespace so the code path of a runtime
// without the intl extension can be exercised.
namespace Waffle\Commons\Http {
    use WaffleTests\Commons\Http\UriHostWithoutIntlTest;

    function function_exists(string $function): bool
    {
        if (UriHostWithoutIntlTest::$intlAbsent && 'idn_to_ascii' === $function) {
            return false;
        }

        return \function_exists($function);
    }
}

namespace WaffleTests\Commons\Http {
    use InvalidArgumentException;
    use Waffle\Commons\Http\Uri;

    final class UriHostWithoutIntlTest extends AbstractTestCase
    {
        public static bool $intlAbsent = false;

        #[\Override]
        protected function setUp(): void
        {
            parent::setUp();
            self::$intlAbsent = true;
        }

        #[\Override]
        protected function tearDown(): void
        {
            self::$intlAbsent = false;
            parent::tearDown();
        }

        public function testANonAsciiHostIsRefusedWithoutIntl(): void
        {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('needs the intl extension');

            new Uri('http://h.example/')->withHost('bücher.example');
        }

        public function testAnAsciiHostIsNormalisedWithoutIntl(): void
        {
            static::assertSame('localhost', new Uri('http://%6cocalhost/')->getHost());
        }
    }
}
