<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;

class WexampleSymfonyRemoteMarketBrokerOkxExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_key', $config['api_key']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_secret', $config['api_secret']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_passphrase', $config['api_passphrase']);

        $this->loadConfig(
            __DIR__,
            $container
        );
    }
}
