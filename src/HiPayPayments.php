<?php

declare(strict_types=1);

namespace HiPay\Payment;

use Composer\InstalledVersions;
use HiPay\Fullservice\Exception\UnexpectedValueException;
use HiPay\Payment\PaymentMethod\Alma3X;
use HiPay\Payment\PaymentMethod\Alma4X;
use HiPay\Payment\PaymentMethod\ApplePay;
use HiPay\Payment\PaymentMethod\BancomatPay;
use HiPay\Payment\PaymentMethod\Bancontact;
use HiPay\Payment\PaymentMethod\Bizum;
use HiPay\Payment\PaymentMethod\CreditCard;
use HiPay\Payment\PaymentMethod\Giropay;
use HiPay\Payment\PaymentMethod\GooglePay;
use HiPay\Payment\PaymentMethod\Ideal;
use HiPay\Payment\PaymentMethod\Klarna;
use HiPay\Payment\PaymentMethod\Mbway;
use HiPay\Payment\PaymentMethod\Multibanco;
use HiPay\Payment\PaymentMethod\Mybank;
use HiPay\Payment\PaymentMethod\PaymentMethodInterface;
use HiPay\Payment\PaymentMethod\Paypal;
use HiPay\Payment\PaymentMethod\Przelewy24;
use HiPay\Payment\PaymentMethod\SepaDirectDebit;
use HiPay\Payment\PaymentMethod\Sofort;
use HiPay\Payment\PaymentMethod\Twint;
use HiPay\Payment\Service\ImageImportService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageEntity;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

/**
 * @infection-ignore-all
 */
class HiPayPayments extends Plugin
{
    /**
     * Plugin ID.
     */
    private string $pluginId;

    private const PARAMS = [
        'CAPTURE_MODE' => 'HiPayPayments.config.captureMode',
        'HIPAY_ENVIRONMENT' => 'HiPayPayments.config.environment',
        'OPERATION_MODE' => 'HiPayPayments.config.operationMode',
        'LOG_DEBUG' => 'HiPayPayments.config.debugMode',
        // PRODUCTION
        'PRIVATE_LOGIN_PRODUCTION' => 'HiPayPayments.config.publicLoginProduction',
        'PRIVATE_PASSWORD_PRODUCTION' => 'HiPayPayments.config.privatePasswordProduction',
        'PUBLIC_LOGIN_PRODUCTION' => 'HiPayPayments.config.privateLoginProduction',
        'PUBLIC_PASSWORD_PRODUCTION' => 'HiPayPayments.config.publicPasswordProduction',
        'PASSPHRASE_PRODUCTION' => 'HiPayPayments.config.passphraseProduction',
        'HASH_PRODUCTION' => 'HiPayPayments.config.hashProduction',
        // PRODUCTION APPLE PAY
        'PUBLIC_APPLEPAY_LOGIN_PRODUCTION' => 'HiPayPayments.config.publicApplePayLoginProduction',
        'PUBLIC_APPLEPAY_PASSWORD_PRODUCTION' => 'HiPayPayments.config.publicApplePayPasswordProduction',
        'PRIVATE_APPLEPAY_LOGIN_PRODUCTION' => 'HiPayPayments.config.privateApplePayLoginProduction',
        'PRIVATE_APPLEPAY_PASSWORD_PRODUCTION' => 'HiPayPayments.config.privateApplePayPasswordProduction',
        'APPLEPAY_PASSPHRASE_PRODUCTION' => 'HiPayPayments.config.applePayPassphraseProduction',
        'HASH_PRODUCTION_APPLEPAY' => 'HiPayPayments.config.hashProductionApplePay',
        // STAGE
        'PRIVATE_LOGIN_STAGE' => 'HiPayPayments.config.privateLoginStage',
        'PRIVATE_PASSWORD_STAGE' => 'HiPayPayments.config.privatePasswordStage',
        'PUBLIC_LOGIN_STAGE' => 'HiPayPayments.config.publicLoginStage',
        'PUBLIC_PASSWORD_STAGE' => 'HiPayPayments.config.publicPasswordStage',
        'PASSPHRASE_STAGE' => 'HiPayPayments.config.passphraseStage',
        'HASH_STAGE' => 'HiPayPayments.config.hashStage',
        // STAGE APPLE PAY
        'PUBLIC_APPLEPAY_LOGIN_STAGE' => 'HiPayPayments.config.publicApplePayLoginStage',
        'PUBLIC_APPLEPAY_PASSWORD_STAGE' => 'HiPayPayments.config.publicApplePayPasswordStage',
        'PRIVATE_APPLEPAY_LOGIN_STAGE' => 'HiPayPayments.config.privateApplePayLoginStage',
        'PRIVATE_APPLEPAY_PASSWORD_STAGE' => 'HiPayPayments.config.privateApplePayPasswordStage',
        'APPLEPAY_PASSPHRASE_STAGE' => 'HiPayPayments.config.applePayPassphraseStage',
        'HASH_STAGE_APPLEPAY' => 'HiPayPayments.config.hashStageApplePay',
    ];

    private const PAYMENT_METHODS = [
        Alma3X::class,
        Alma4X::class,
        ApplePay::class,
        BancomatPay::class,
        Bancontact::class,
        Bizum::class,
        CreditCard::class,
        Giropay::class,
        GooglePay::class,
        Ideal::class,
        Paypal::class,
        Mbway::class,
        Multibanco::class,
        Mybank::class,
        Przelewy24::class,
        SepaDirectDebit::class,
        Sofort::class,
        Twint::class,
    ];

    private string $paymentMethodRepoName = 'payment_method.repository';

    /**
     * Get the plugin name.
     */
    public static function getModuleName(): string
    {
        $path = explode('\\', __CLASS__);

        return array_pop($path);
    }

    /**
     * Get the plugin version.
     */
    public static function getModuleVersion(): string
    {
        $content = file_get_contents(__DIR__ . '/../composer.json');
        if (!$content) {
            return '';
        }

        $composer = json_decode($content);

        return $composer->version;
    }

    /**
     * Get Shopware version.
     */
    public static function getShopwareVersion(): ?string
    {
        if (InstalledVersions::isInstalled('shopware/core')) {
            return InstalledVersions::getVersion('shopware/core');
        }

        return null;
    }

    public function install(InstallContext $context): void
    {
        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            $this->addPaymentMethod($paymentMethod, $context->getContext());
        }

        $this->addDefaultParameters($context->getContext());
    }

    public function update(UpdateContext $context): void
    {
        if (version_compare($context->getCurrentPluginVersion(), '3.5.0', '<')) {
            $this->refreshPaymentMethodImage(Przelewy24::class, $context->getContext());
        }

        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            if ($this->addPaymentMethod($paymentMethod, $context->getContext())) {
                $this->setPaymentMethodIsActive(false, $paymentMethod, $context->getContext(), 'media', true);
            }
        }
    }

    public function uninstall(UninstallContext $context): void
    {
        // Only set the payment method to inactive when uninstalling. Removing the payment method would
        // cause data consistency issues, since the payment method might have been used in several orders

        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            $this->setPaymentMethodIsActive(
                false,
                $paymentMethod,
                $context->getContext()
            );
        }
    }

    public function activate(ActivateContext $context): void
    {
        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            $this->addPaymentMethod($paymentMethod, $context->getContext());
            $isActive = $paymentMethod::isActiveByDefault();
            $this->setPaymentMethodIsActive(
                $isActive,
                $paymentMethod,
                $context->getContext(),
                'media',
                !$isActive
            );
        }
        parent::activate($context);
    }

    public function deactivate(DeactivateContext $context): void
    {
        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            $this->setPaymentMethodIsActive(
                false,
                $paymentMethod,
                $context->getContext()
            );
        }
        parent::deactivate($context);
    }

    /**
     * Add an HiPay payment method.
     *
     * @throws UnexpectedValueException
     * @throws ServiceCircularReferenceException
     * @throws ServiceNotFoundException
     */
    private function addPaymentMethod(
        string $classname,
        Context $context
    ): bool {
        // Check implementation
        if (!is_subclass_of($classname, PaymentMethodInterface::class)) {
            throw new UnexpectedValueException('The payment method "' . $classname . '" must implement interface "' . PaymentMethodInterface::class . '"');
        }

        // Payment method exists already
        if ($this->getPaymentMethodId($classname, $context)) {
            return false;
        }

        if (!isset($this->pluginId)) {
            /** @var PluginIdProvider $pluginIdProvider */
            $pluginIdProvider = $this->container->get(PluginIdProvider::class);
            $this->pluginId = $pluginIdProvider->getPluginIdByBaseClass(
                static::class,
                $context
            );
        }

        $translations = [];
        foreach ($this->getLanguages($context) as $lang) {
            $translations[] = [
                'languageId' => $lang['id'],
                'name' => $classname::getName($lang['code']) ?? $classname::getName('en-GB'),
                'description' => $classname::getDescription($lang['code']) ?? $classname::getDescription('en-GB'),
                'customFields' => $classname::addDefaultCustomFields(),
            ];
        }

        $paymentMethod = [
            'handlerIdentifier' => $classname,
            'translations' => $translations,
            'afterOrderEnabled' => true,
            'pluginId' => $this->pluginId,
            'salesChannels' => $this->getSalesChannelIds($context),
            'position' => $classname::getPosition(),
            'technicalName' => $classname::getTechnicalName(),
        ];

        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get($this->paymentMethodRepoName);
        $paymentRepository->create([$paymentMethod], $context);

        return true;
    }

    /**
     * Activate or Desactivate a payment Method.
     *
     * @throws ServiceCircularReferenceException
     * @throws ServiceNotFoundException
     */
    private function setPaymentMethodIsActive(
        bool $active,
        string $classname,
        Context $context,
        string $directory = 'media',
        bool $applyDefaults = false
    ): void {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get($this->paymentMethodRepoName);

        $paymentMethodId = $this->getPaymentMethodId($classname, $context);

        // Payment does not even exist, so nothing to (de-)activate here
        if (!$paymentMethodId) {
            return;
        }

        $paymentMethod = [
            'id' => $paymentMethodId,
            'active' => $active,
        ];

        if ($active || $applyDefaults) {
            $filename = $classname::getImage();
            if ($filename && $mediaId = $this->addImageToPaymentMethod($filename, $directory, $context)) {
                $paymentMethod['mediaId'] = $mediaId;
            }

            if ($rule = $this->getRule($classname, $context)) {
                $paymentMethod['availabilityRule'] = $rule;
            }
        }

        $paymentRepository->update([$paymentMethod], $context);
    }

    /**
     * Return the PaymentMethodId if exists.
     *
     * @throws ServiceCircularReferenceException
     * @throws ServiceNotFoundException
     */
    private function getPaymentMethodId(string $classname, Context $context): ?string
    {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get($this->paymentMethodRepoName);

        // Fetch ID for update
        $paymentCriteria = (new Criteria())
            ->addFilter(new EqualsFilter('handlerIdentifier', $classname))
            ->setLimit(1);

        return $paymentRepository
            ->searchIds($paymentCriteria, $context)
            ->firstId();
    }

    /**
     * Get all sales channel id.
     *
     * @return array<string,array<string,string>>
     */
    private function getSalesChannelIds(Context $context): array
    {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('sales_channel.repository');

        return $paymentRepository
            ->searchIds(new Criteria(), $context)
            ->getData();
    }

    /**
     * Get All installed language with locale code.
     *
     * @return array<string,array<string,mixed>>
     */
    private function getLanguages(Context $context): array
    {
        $langMap = [];
        /** @var EntityRepository $languageRepository */
        $languageRepository = $this->container->get('language.repository');

        $criteria = (new Criteria())->addAssociation('locale');
        $languages = $languageRepository
            ->search($criteria, $context)
            ->getEntities();

        /** @var LanguageEntity $language */
        foreach ($languages as $language) {
            $langMap[$language->getLocale()->getCode()] = [
                'code' => $language->getLocale()->getCode(),
                'id' => $language->getId(),
            ];
        }

        return $langMap;
    }

    /**
     * Replace the image of an existing payment method by the one shipped with the plugin.
     */
    private function refreshPaymentMethodImage(string $classname, Context $context, string $directory = 'media'): void
    {
        $filename = $classname::getImage();
        $paymentMethodId = $this->getPaymentMethodId($classname, $context);

        if (!$filename || !$paymentMethodId) {
            return;
        }

        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get($this->paymentMethodRepoName);

        /** @var ImageImportService $imageImportService */
        $imageImportService = $this->container->get(ImageImportService::class);

        $imageImportService->removeImage($filename, 'payment_method', $context);

        if ($mediaId = $this->addImageToPaymentMethod($filename, $directory, $context)) {
            $paymentRepository->update([['id' => $paymentMethodId, 'mediaId' => $mediaId]], $context);
        }
    }

    private function addImageToPaymentMethod(string $filename, string $directory, Context $context): ?string
    {
        /** @var ImageImportService $imageImportService */
        $imageImportService = $this->container->get(ImageImportService::class);

        return $imageImportService->addImageToMediaFromFile($filename, $directory, 'payment_method', $context);
    }

    /**
     * Add environment variable as configuration values.
     */
    private function addDefaultParameters(Context $context): void
    {
        $validParams = [];
        $deleteKeys = [];
        foreach (self::PARAMS as $envName => $paramName) {
            if ($value = $_ENV[$envName] ?? null) {
                $deleteKeys[] = $paramName;
                $validParams[] = [
                    'configurationKey' => $paramName,
                    'configurationValue' => $paramName === self::PARAMS['LOG_DEBUG'] ? boolval($value) : $value,
                ];
            }
        }

        /** @var EntityRepository $systemConfigRepository */
        $systemConfigRepository = $this->container->get(
            'system_config.repository'
        );

        // Delete default fields when set by env vars
        $critera = new Criteria();
        $critera->addFilter(
            new EqualsAnyFilter('configurationKey', $deleteKeys)
        );
        $ids = $systemConfigRepository->searchIds($critera, $context);

        if ($ids->getTotal()) {
            $systemConfigRepository->delete(
                array_values($ids->getData()),
                $context
            );
        }

        $systemConfigRepository->create($validParams, $context);
    }

    /**
     * Add the rule for the payement method.
     *
     * @return array<string,mixed>|null
     */
    private function getRule(string $classname, Context $context): ?array
    {
        if (!$classname::hasDefaultAvailabilityRule()) {
            return null;
        }

        /** @var EntityRepository */
        $ruleRepo = $this->container->get('rule.repository');
        $ruleCriteria = (new Criteria())
            ->addFilter(new ContainsFilter('customFields', $classname::getProductCode()))
            ->setLimit(1);

        $countries = $classname::getCountries();
        $currencies = $classname::getCurrencies();
        $minAmount = $classname::getMinAmount();
        $maxAmount = $classname::getMaxAmount();

        // No rule
        if (!$countries && !$currencies && !$minAmount && !$maxAmount) {
            return null;
        }

        $conditions = [[
            'id' => $andId = Uuid::randomHex(),
            'type' => 'andContainer',
            'position' => 0,
        ]];

        if ($countries) {
            $filter = new OrFilter();
            foreach ($countries as $country) {
                $filter->addQuery(new EqualsFilter('iso', $country));
            }

            /** @var EntityRepository */
            $countryRepo = $this->container->get('country.repository');
            $countryIds = $countryRepo->searchIds((new Criteria())->addFilter($filter), $context)->getIds();

            if (!empty($countryIds)) {
                $conditions[] = [
                    'type' => 'customerBillingCountry',
                    'position' => 1,
                    'value' => ['operator' => Rule::OPERATOR_EQ, 'countryIds' => $countryIds],
                    'parentId' => $andId,
                ];
            }
        }

        if ($currencies) {
            $filter = new OrFilter();
            foreach ($currencies as $currency) {
                $filter->addQuery(new EqualsFilter('isoCode', $currency));
            }

            /** @var EntityRepository */
            $currencyRepo = $this->container->get('currency.repository');
            $currencyIds = $currencyRepo->searchIds((new Criteria())->addFilter($filter), $context)->getIds();

            if (!empty($currencyIds)) {
                $conditions[] = [
                    'type' => 'currency',
                    'position' => 0,
                    'value' => ['operator' => Rule::OPERATOR_EQ, 'currencyIds' => $currencyIds],
                    'parentId' => $andId,
                ];
            }
        }

        if ($minAmount) {
            $conditions[] = [
                'type' => 'cartCartAmount',
                'position' => 1,
                'value' => ['operator' => Rule::OPERATOR_GTE, 'amount' => $minAmount],
                'parentId' => $andId,
            ];
        }

        if ($maxAmount) {
            $conditions[] = [
                'type' => 'cartCartAmount',
                'position' => 1,
                'value' => ['operator' => Rule::OPERATOR_LTE, 'amount' => $maxAmount],
                'parentId' => $andId,
            ];
        }

        $ruleData = [
            'name' => $classname::getName('en-GB') . ' rule',
            'priority' => 1,
            'customFields' => ['hipay-payment' => $classname::getProductCode()],
            'conditions' => $conditions,
        ];

        // Check if rule already exists
        $ruleCriteria->addAssociation('conditions');
        /** @var RuleEntity|null $existingRule */
        $existingRule = $ruleRepo->search($ruleCriteria, $context)->first();
        if ($existingRule) {
            $ruleId = $existingRule->getId();

            // Delete old conditions first
            /** @var EntityRepository */
            $ruleConditionRepo = $this->container->get('rule_condition.repository');
            $oldConditions = $existingRule->getConditions();
            if ($oldConditions && $oldConditions->count() > 0) {
                $conditionsToDelete = [];
                foreach ($oldConditions as $condition) {
                    $conditionsToDelete[] = ['id' => $condition->getId()];
                }
                $ruleConditionRepo->delete($conditionsToDelete, $context);
            }

            // Update existing rule with new conditions
            $ruleData['id'] = $ruleId;
            $ruleRepo->update([$ruleData], $context);
            return ['id' => $ruleId];
        }

        return $ruleData;
    }
}

if (file_exists(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}
