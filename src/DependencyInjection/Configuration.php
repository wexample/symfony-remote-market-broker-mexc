<?php

namespace Wexample\SymfonyRemoteMarketBrokerMexc\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerMexc\Service\MexcBroker;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_mexc');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(MexcBroker::DEFAULT_URL)->info('Where the spot API of MEXC answers.')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::MEXC_API_KEY)%')->info('A read-only API key; empty, the account reads Unconfigured — fees and prices are read all the same.')->end()
                ->scalarNode('api_secret')->defaultValue('%env(default::MEXC_API_SECRET)%')->info('Its secret.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
