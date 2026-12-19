<?php

declare(strict_types=1);

namespace kissj\Skautis;

use kissj\Telemetry\Sentry\SkautisSpanListener;
use Skautis\Config;
use Skautis\SessionAdapter\SessionAdapter;
use Skautis\Skautis;
use Skautis\User;
use Skautis\Wsdl\WebService;
use Skautis\Wsdl\WebServiceFactory;
use Skautis\Wsdl\WsdlManager;

readonly class SkautisFactory
{
    public function __construct(
        private bool $isTestMode,
        private SkautisSpanListener $spanListener,
    ) {
    }

    public function getSkautis(string $appId): Skautis
    {
        $config = new Config($appId, $this->isTestMode, true, true);
        $wsdlManager = new WsdlManager(new WebServiceFactory(), $config);
        $wsdlManager->addWebServiceListener((string) WebService::EVENT_SUCCESS, $this->spanListener);
        $wsdlManager->addWebServiceListener((string) WebService::EVENT_FAILURE, $this->spanListener);
        $user = new User($wsdlManager, new SessionAdapter());

        return new Skautis($wsdlManager, $user);
    }
}
