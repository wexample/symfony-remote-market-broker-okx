<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_okx');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue('%env(default:wexample_symfony_remote_market_broker_okx.default_url:OKX_API_URL)%')->info('Where the API of OKX answers, default the OKX_API_URL environment variable, else https://www.okx.com: https://eea.okx.com for an account opened in the European Economic Area, whose key www.okx.com does not know.')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::OKX_API_KEY)%')->info('A read-only API key; empty, the broker reads Unconfigured.')->end()
                ->scalarNode('api_secret')->defaultValue('%env(default::OKX_API_SECRET)%')->info('Its secret.')->end()
                ->scalarNode('api_passphrase')->defaultValue('%env(default::OKX_API_PASSPHRASE)%')->info('The passphrase chosen with the key.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
