<?php

namespace Wexample\SymfonyRemoteMarketBrokerMexc\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerMexc\Service\MexcBroker;

class WexampleSymfonyRemoteMarketBrokerMexcExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_mexc.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_mexc.api_key', $config['api_key']);
        $container->setParameter('wexample_symfony_remote_market_broker_mexc.api_secret', $config['api_secret']);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(MexcBroker::class)
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));
    }
}
