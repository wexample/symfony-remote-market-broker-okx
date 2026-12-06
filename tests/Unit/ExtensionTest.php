<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyRemoteMarketBrokerOkx\DependencyInjection\WexampleSymfonyRemoteMarketBrokerOkxExtension;
use Wexample\SymfonyRemoteMarketBrokerOkx\Service\OkxBroker;

class ExtensionTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['OKX_API_URL'], $_SERVER['OKX_API_KEY']);
    }

    public function testTheAddressAndTheKeyComeFromTheEnvironment(): void
    {
        $_SERVER['OKX_API_URL'] = 'https://eea.okx.com';
        $_SERVER['OKX_API_KEY'] = 'from-env';

        $broker = $this->built();

        $this->assertSame('https://eea.okx.com', $this->read($broker, 'url'));
        $this->assertSame('from-env', $this->read($broker, 'apiKey'));
    }

    public function testWithoutItsVariableTheAddressIsTheDefaultOne(): void
    {
        $this->assertSame(OkxBroker::DEFAULT_URL, $this->read($this->built(), 'url'));
    }

    private function built(): OkxBroker
    {
        $container = new ContainerBuilder();
        (new WexampleSymfonyRemoteMarketBrokerOkxExtension())->load([], $container);
        $container->getDefinition(OkxBroker::class)->setPublic(true);
        $container->compile(true);

        return $container->get(OkxBroker::class);
    }

    private function read(object $broker, string $property): mixed
    {
        return (new \ReflectionProperty($broker, $property))->getValue($broker);
    }
}
