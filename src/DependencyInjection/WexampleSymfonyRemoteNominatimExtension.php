<?php

namespace Wexample\SymfonyRemoteNominatim\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyGeo\Interface\GeocoderInterface;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\DependencyInjection\WexampleSymfonyRemoteExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteNominatim\Service\NominatimClient;

class WexampleSymfonyRemoteNominatimExtension extends AbstractWexampleSymfonyExtension
{
    /**
     * The public instance's policy, one request a second, as a quota of
     * symfony-remote: counted in the app's storage, so across every process
     * of the app. The app says otherwise under
     * `wexample_symfony_remote.rate_limits.nominatim`.
     */
    public function prepend(ContainerBuilder $container): void
    {
        parent::prepend($container);

        WexampleSymfonyRemoteExtension::prependRateLimits($container, [
            NominatimClient::KEY => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 second'],
        ]);
    }

    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_nominatim.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_nominatim.user_agent', $config['user_agent']);
        $container->setParameter('wexample_symfony_remote_nominatim.email', $config['email']);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(NominatimClient::class)
            ->setArgument('$rateLimiter', WexampleSymfonyRemoteExtension::getRateLimiterReference(NominatimClient::KEY))
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));

        // Without a URL there is no geocoder: GeocodingService then locates nothing
        // and fails nowhere, rather than calling a client that can only throw.
        if ($config['url']) {
            $container->setAlias(GeocoderInterface::class, NominatimClient::class);
        }
    }
}
