<?php

declare(strict_types=1);

namespace Fixture\Phpstan {
    use kissj\Settings\EnvSettings;
    use Psr\Container\ContainerInterface;

    class ServiceReadingEnvSettings
    {
        public function isDebug(ContainerInterface $container): bool
        {
            return EnvSettings::fromContainer($container)->debug;
        }

        public function buildFromArray(): EnvSettings
        {
            return EnvSettings::fromArray([], '.env');
        }
    }
}

namespace Tests\Unit\Phpstan\data {
    use kissj\Settings\EnvSettings;
    use Psr\Container\ContainerInterface;

    function readEnvSettingsInTest(ContainerInterface $container): EnvSettings
    {
        return EnvSettings::fromContainer($container);
    }
}
