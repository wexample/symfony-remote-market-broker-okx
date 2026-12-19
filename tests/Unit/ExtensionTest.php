<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBrokerOkx\DependencyInjection\WexampleSymfonyRemoteMarketBrokerOkxExtension;
use Wexample\SymfonyRemoteMarketBrokerOkx\Service\OkxBroker;

class ExtensionTest extends TestCase
{
    use RemoteTestCaseTrait;

    private const array VARIABLES = ['OKX_API_URL', 'OKX_API_KEY'];

    /** @var array<string, string|false> what the machine holds, given back after the test */
    private array $held = [];

    protected function setUp(): void
    {
        // The machine's own variables must neither answer nor be shown by a failing test.
        foreach (self::VARIABLES as $name) {
            $this->held[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            false === $this->held[$name] ? putenv($name) : putenv($name.'='.$this->held[$name]);
        }
    }

    public function testTheAddressAndTheKeyComeFromTheEnvironment(): void
    {
        $_ENV['OKX_API_URL'] = 'https://eea.okx.com';
        $_ENV['OKX_API_KEY'] = 'from-env';

        $broker = $this->built();

        $this->assertSame('https://eea.okx.com', $this->read($broker, 'url'));
        $this->assertSame('from-env', $this->read($broker, 'apiKey'));
    }

    public function testWithoutItsVariableTheAddressIsTheDefaultOne(): void
    {
        $this->assertSame(OkxBroker::DEFAULT_URL, $this->read($this->built(), 'url'));
    }

    public function testItsOptionsAreTheBundles(): void
    {
        $broker = $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerOkxExtension(), OkxBroker::class, ['options' => ['timeout' => 20]]);

        $this->assertEquals(new ClientOptions(timeout: 20), $this->read($broker, 'options'));
    }

    private function built(): OkxBroker
    {
        return $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerOkxExtension(), OkxBroker::class);
    }

    private function read(object $broker, string $property): mixed
    {
        return (new \ReflectionProperty($broker, $property))->getValue($broker);
    }
}
