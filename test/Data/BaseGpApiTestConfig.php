<?php

namespace GlobalPayments\Api\Tests\Data;

use GlobalPayments\Api\Entities\CustomWebProxy;
use GlobalPayments\Api\Entities\Enums\DataResidency;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\GpApi\AccessTokenInfo;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\Api\Utils\Logging\RequestConsoleLogger;

class BaseGpApiTestConfig
{
    const APP_ID = 'ju9LDqNIxUgY2NeQPgwqc0fLbq3AcJCL';
    const APP_KEY = 'KYYh3YJwyfzqjWNa';
    const VISA_APP_ID = ""; #gitleaks:allow
    const VISA_APP_KEY = ""; #gitleaks:allow
    const APAC_APP_ID = '16Br1RfjChBrsFnWlu7NGIp9LKm2MWWFyGg3SU3UfEl3voA2';
    const APAC_APP_KEY = 'xV9wnRLmi8qPqvMZoxAH9S0RtoQlodCYuvCboVYUohW6DObtcrYL1uj4YOZilKyu';
    const PARTNER_SOLUTION_APP_ID = 'A1feRdMmEB6m0Y1aQ65H0bDi9ZeAEB2t';
    const PARTNER_SOLUTION_APP_KEY = '5jPt1OpB6LLitgi7';

    const LINKS_APP_ID = "X2QS2alAbhURA3NLwr73pNicdoPijJEp";
    const LINKS_APP_KEY = "G9LAdbGX38AuC17T";

    const MITC_UPA_APP_ID = 'aCgePu6PqA8sDdkjLYgmrHs89JAXvbvO';
    const MITC_UPA_APP_KEY = 'DY0ZeWiUCHACK7dz';

    const EU_APP_ID = 'QlI6DivlPcXboV1AAG3NGtf340bJO6A34SqUa5REJojQMzat';
    const EU_APP_KEY = 'G3Gdx6biXAXgJJFaMnuLo0hlBCCMH18rCXnPzySl37nwctMAmrV1EykuXi6GQCrh';
    const EU_CTP_APP_ID = 'Q3GX8Q0eY70hoRedigufpFadVgC4vZ5irPzxdifAAI26VxT2'; #gitleaks:allow
    const EU_CTP_APP_KEY = 'EGTR7u6uqVuiQqHYDBDjqGJRu1TW7ZVMRYczYZhtx5xAzOxkGLODFRzOGBbbjVza'; #gitleaks:allow

    public static string $appId = self::APP_ID;
    public static string $appKey = self::APP_KEY; #gitleaks:allow

    private static bool $logEnabled = true;
    private static bool $dynamicHeaderEnabled = false;
    private static bool $permissionsEnabled = false;
    private static bool $webProxyEnabled = false;

    public static function gpApiSetupConfig($channel): GpApiConfig
    {
        $config = new GpApiConfig();
        $config->appId = self::$appId;
        $config->appKey = self::$appKey;
        $config->environment = Environment::TEST;
        $config->channel = $channel;
        $config->country = 'US';
        $config->accessTokenInfo = new AccessTokenInfo();
        $config->accessTokenInfo->riskAssessmentAccountName = 'EOS_RiskAssessment';

        $config->challengeNotificationUrl = "https://ensi808o85za.x.pipedream.net/";
        $config->methodNotificationUrl = "https://ensi808o85za.x.pipedream.net/";
        $config->statusUrl = "https://ensi808o85za.x.pipedream.net/";
        $config->merchantContactUrl = "https://ensi808o85za.x.pipedream.net/";

        if (self::$logEnabled) {
            $config->requestLogger = new RequestConsoleLogger();
        }

        if (self::$dynamicHeaderEnabled) {
            $config->dynamicHeaders = [
                'x-gp-platform' => 'prestashop;version=1.7.2',
                'x-gp-extension' => 'coccinet;version=2.4.1',
            ];
        }

        if (self::$permissionsEnabled) {
            $config->permissions = ['TRN_POST_Authorize'];
        }

        if (self::$webProxyEnabled) {
            $config->webProxy = new CustomWebProxy('127.0.0.1:8866');
        }

        return $config;
    }

    public static function gpApiSetupConfigEuCtp(string $channel): GpApiConfig
    {
        $config = new GpApiConfig();
        $config->appId = self::EU_CTP_APP_ID;
        $config->appKey = self::EU_CTP_APP_KEY;
        $config->environment = Environment::TEST;
        $config->dataResidency = DataResidency::EU;
        $config->channel = $channel;
        $config->country = 'US';
        $config->accessTokenInfo = new AccessTokenInfo();
        $config->accessTokenInfo->transactionProcessingAccountName = 'GPECOM_Transaction_Processing_CNP';

        return $config;
    }

    static function resetGpApiConfig()
    {
        ServicesContainer::removeConfiguration();
        self::$appId = self::APP_ID;
        self::$appKey = self::APP_KEY;
    }

    public static function useApacCredentials(): void
    {
        self::$appId = self::APAC_APP_ID;
        self::$appKey = self::APAC_APP_KEY;
    }
}