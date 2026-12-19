<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerOkx\Service\OkxBroker;

class WexampleSymfonyRemoteMarketBrokerOkxExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        // What `url` falls back to when OKX_API_URL is not set.
        $container->setParameter('wexample_symfony_remote_market_broker_okx.default_url', OkxBroker::DEFAULT_URL);
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_key', $config['api_key']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_secret', $config['api_secret']);
        $container->setParameter('wexample_symfony_remote_market_broker_okx.api_passphrase', $config['api_passphrase']);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(OkxBroker::class)
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));
    }
}
