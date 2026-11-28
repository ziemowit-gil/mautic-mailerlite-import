<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    // Import/ to zwykłe klasy (obiekty wartości, klient API) — nie usługi kontenera.
    $excludes = array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Import']);

    $services->load('MauticPlugin\\MauticMailerLiteImportBundle\\', '../')
        ->exclude('../{'.implode(',', $excludes).'}');
};
