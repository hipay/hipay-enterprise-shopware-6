<?php

namespace HiPay\Payment\PaymentMethod;

use HiPay\Fullservice\Data\PaymentProduct;
use HiPay\Fullservice\Data\PaymentProduct\Collection;
use HiPay\Fullservice\Enum\ThreeDSTwo\DeliveryTimeFrame;
use HiPay\Fullservice\Enum\ThreeDSTwo\DeviceChannel;
use HiPay\Fullservice\Enum\ThreeDSTwo\PurchaseIndicator;
use HiPay\Fullservice\Enum\ThreeDSTwo\ReorderIndicator;
use HiPay\Fullservice\Enum\ThreeDSTwo\ShippingIndicator;
use HiPay\Fullservice\Enum\Transaction\TransactionState;
use HiPay\Fullservice\Exception\UnexpectedValueException;
use HiPay\Fullservice\Gateway\Model\HostedPaymentPage;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\AccountInfo;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\AccountInfo\Customer;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\AccountInfo\Payment;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\AccountInfo\Purchase;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\AccountInfo\Shipping;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\BrowserInfo;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\MerchantRiskStatement;
use HiPay\Fullservice\Gateway\Model\Request\ThreeDSTwo\MerchantRiskStatement\GiftCard;
use HiPay\Fullservice\Gateway\Model\Transaction;
use HiPay\Fullservice\Gateway\Request\Info\CustomerBillingInfoRequest;
use HiPay\Fullservice\Gateway\Request\Info\CustomerShippingInfoRequest;
use HiPay\Fullservice\Gateway\Request\Order\HostedPaymentPageRequest;
use HiPay\Fullservice\Gateway\Request\Order\OrderRequest;
use HiPay\Payment\Enum\HipayLoggerChannel;
use HiPay\Payment\Exception\PaymentDeclinedException;
use HiPay\Payment\Helper\IpAddress;
use HiPay\Payment\Helper\Source;
use HiPay\Payment\Service\HiPayHttpClientService;
use HiPay\Payment\Service\ReadHipayConfigService;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Store\Authentication\LocaleProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Salutation\SalutationEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Abstract class for HiPay payment mathods.
 */

#[WithMonologChannel(HipayLoggerChannel::API)]
abstract class AbstractPaymentMethod extends AbstractPaymentHandler implements PaymentMethodInterface
{
    public const RETURN_CANCEL = 'cancel';

    protected ?Request $request;

    /** @var int Initial payment position */
    protected const PAYMENT_POSITION = -1;

    /** @var string Payment code and json file */
    protected const PAYMENT_CODE = '';

    /** @var ?string Technical name of payment method */
    protected const TECHNICAL_NAME = null;

    /** @var ?string Payment image to load */
    protected const PAYMENT_IMAGE = null;

    /** @var string Path to payment methods config folder */
    protected const PAYMENT_CONFIG_FILE_PATH = __DIR__ . '/../PaymentConfigFiles/local/';

    /** @var PaymentProduct Configuration loaded from the json file. MUST be redeclare for each payment method */
    protected static PaymentProduct $paymentConfig;

    /**
     * @param EntityRepository<OrderCustomerCollection> $orderCustomerRepository
     * @param EntityRepository<OrderTransactionCollection> $orderTransactionRepository
     */
    public function __construct(
        protected OrderTransactionStateHandler $transactionStateHandler,
        protected ReadHipayConfigService $config,
        protected HiPayHttpClientService $clientService,
        RequestStack $requestStack,
        protected LocaleProvider $localeProvider,
        private EntityRepository $orderCustomerRepository,
        protected EntityRepository $orderTransactionRepository,
        protected LoggerInterface $logger
    ) {
        $this->request = $requestStack->getCurrentRequest();

        if ( static::PAYMENT_POSITION === -1 ) {
            throw new UnexpectedValueException('Constant ' . __CLASS__ . '::PAYMENT_POSITION must be defined');
        }

        static::$paymentConfig = static::loadPaymentConfig();
    }

    /**
     * Load the order transaction entity from the transaction ID
     */
    private function loadOrderTransaction(string $orderTransactionId, Context $context): OrderTransactionEntity
    {
        $criteria = new Criteria([$orderTransactionId]);
        $criteria->addAssociation('order.lineItems');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.salutation');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('order.orderCustomer');
        $criteria->addAssociation('order.addresses.country');
        $criteria->addAssociation('order.addresses.salutation');
        $criteria->addAssociation('paymentMethod');

        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->first();

        if (!$orderTransaction instanceof OrderTransactionEntity) {
            throw PaymentException::invalidTransaction($orderTransactionId);
        }

        return $orderTransaction;
    }

    private function isOrderEligible(OrderTransactionEntity $orderTransaction): bool
    {
        if (static::hasDefaultAvailabilityRule()) {
            return true;
        }

        $order = $orderTransaction->getOrder();
        $billingAddress = $order->getBillingAddress() ?? $order->getAddresses()?->get($order->getBillingAddressId());

        return static::isEligible(
            (string) $order->getCurrency()?->getIsoCode(),
            $billingAddress?->getCountry()?->getIso(),
            $order->getAmountTotal()
        );
    }

    public function supports(
        PaymentHandlerType $type,
        string $paymentMethodId,
        Context $context
    ): bool {
        // HiPay does not support recurring or refund operations
        // Regular payment flow uses pay() and finalize() methods
        return false;
    }

    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct
    ): ?RedirectResponse {

        $this->request = $request;

        try {

            $orderTransaction = $this->loadOrderTransaction($transaction->getOrderTransactionId(), $context);

            if (!$this->isOrderEligible($orderTransaction)) {
                $message = 'The order is not eligible for the payment method ' . static::getProductCode()
                    . ' (currency, billing country or amount): no request was sent to HiPay';
                $this->logger->warning($message);

                throw PaymentException::asyncProcessInterrupted($transaction->getOrderTransactionId(), $message);
            }

            $locale = $this->localeProvider->getLocaleFromContext($context);
            $redirectUri = $this->getRedirectUri($orderTransaction, $transaction->getReturnUrl(), $locale, $context);

        } catch (PaymentException $e) {
            throw $e;
        } catch (\Throwable $e) {

            $message = 'An error occurred during the communication with external payment gateway : ' . $e->getMessage();
            $this->logger->error($message);

            throw PaymentException::asyncProcessInterrupted($transaction->getOrderTransactionId(), $message);
        }

        // Redirect to external gateway
        return new RedirectResponse($redirectUri);
    }

    public function finalize(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context
    ): void {
        $orderTransactionId = $transaction->getOrderTransactionId();

        if ($return = $request->query->getAlpha('return')) {
            if (static::usesDistinctReturnStates()) {
                if ($return === self::RETURN_CANCEL) {
                    throw PaymentException::customerCanceled($orderTransactionId, 'Payment cancelled or expired');
                }

                if ($return === TransactionState::DECLINED) {
                    throw new PaymentDeclinedException($orderTransactionId);
                }
            }

            throw PaymentException::asyncFinalizeInterrupted($orderTransactionId, 'Payment ' . $return);
        }

        if (static::usesPendingPage() && !$this->isTransactionOpen($orderTransactionId, $context)) {
            return;
        }

        $this->transactionStateHandler->process($orderTransactionId, $context);
    }

    public static function getPosition(): int
    {
        return static::PAYMENT_POSITION;
    }

    /**
     * Get the payment code.
     */
    public static function getProductCode(): string
    {
        if (!isset(static::$paymentConfig)) {
            static::$paymentConfig = static::loadPaymentConfig();
        }

        return static::$paymentConfig->getProductCode();
    }

    public static function getTechnicalName(): string
    {
        return 'hipay-' . (static::TECHNICAL_NAME ?? static::getProductCode());
    }

    /**
     * @throws UnexpectedValueException
     */
    public static function getConfig(): array
    {
        if (!isset(static::$paymentConfig)) {
            static::$paymentConfig = static::loadPaymentConfig();
        }

        return [
            'haveHostedFields' => !empty(static::$paymentConfig->getAdditionalFields()),
            'allowPartialCapture' => (bool) static::$paymentConfig->getCanManualCapturePartially(),
            'allowPartialRefund' => (bool) static::$paymentConfig->getCanRefundPartially(),
            'forceHostedFields' => static::forceHostedFields(),
        ];
    }

    /**
     * Send the customer to the HiPay pending page
     */
    protected static function usesPendingPage(): bool
    {
        return false;
    }

    private function isTransactionOpen(string $orderTransactionId, Context $context): bool
    {
        $criteria = (new Criteria([$orderTransactionId]))->addAssociation('stateMachineState');
        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->first();

        return !$orderTransaction instanceof OrderTransactionEntity
            || $orderTransaction->getStateMachineState()?->getTechnicalName() === OrderTransactionStates::STATE_OPEN;
    }

    private function getPendingUrl(string $returnUrl, string $orderTransactionId): string
    {
        $pendingUrl = str_replace('/payment/finalize-transaction', '/hipay/pending', $returnUrl);

        if ($pendingUrl === $returnUrl) {
            return $returnUrl;
        }

        return $pendingUrl . (str_contains($pendingUrl, '?') ? '&' : '?') . 'transactionId=' . $orderTransactionId;
    }

    protected static function forceCaptureAuto(): bool
    {
        return false;
    }

    protected static function forceHostedFields(): bool
    {
        return false;
    }

    public static function addDefaultCustomFields(): array
    {
        return [];
    }

    public static function getImage(): ?string
    {
        return static::PAYMENT_IMAGE;
    }

    /**
     * Get the currencies rules.
     *
     * @return array<string>|null
     */
    public static function getCurrencies(): ?array
    {
        return null;
    }

    /**
     * Get the countries rules.
     *
     * @return array<string>|null
     */
    public static function getCountries(): ?array
    {
        return null;
    }

    /**
     * Get the min amount authorized rules.
     */
    public static function getMinAmount(): ?float
    {
        return null;
    }

    /**
     * Get the max amount authorized rules.
     */
    public static function getMaxAmount(): ?float
    {
        return null;
    }

    public static function hasDefaultAvailabilityRule(): bool
    {
        return true;
    }

    public static function isActiveByDefault(): bool
    {
        return true;
    }

    public static function isEligible(string $currency, ?string $country, ?float $amount): bool
    {
        $currencies = static::getCurrencies();
        $countries = static::getCountries();

        if (($currencies && !in_array($currency, $currencies, true)) || ($countries && !in_array($country, $countries, true))) {
            return false;
        }

        if ($amount === null) {
            return true;
        }

        $amount = round($amount, 2);
        $minAmount = static::getMinAmount();
        $maxAmount = static::getMaxAmount();

        return ($minAmount === null || $amount >= $minAmount) && ($maxAmount === null || $amount <= $maxAmount);
    }

    public static function usesDistinctReturnStates(): bool
    {
        return false;
    }

    public static function requiresBasket(): bool
    {
        return false;
    }

    /**
     * Generate the config for the payment method.
     */
    protected static function loadPaymentConfig(): PaymentProduct
    {
        if (empty(static::PAYMENT_CODE)) {
            throw new UnexpectedValueException('Constant ' . __CLASS__ . '::PAYMENT_CODE must be defined');
        }

        if (!$config = (static::getLocalItem(static::PAYMENT_CODE) ?? Collection::getItem(static::PAYMENT_CODE))) {
            throw new UnexpectedValueException('The constant ' . __CLASS__ . '::PAYMENT_CODE is invalid');
        }

        return $config;
    }

    /**
     *  Get a Local Payment Product item with a code if it's existed.
     *
     * @param string $product_code
     *
     * @return PaymentProduct|null
     */
    public static function getLocalItem($product_code)
    {
        if (file_exists(static::PAYMENT_CONFIG_FILE_PATH . $product_code . '.json')) {
            $paymentProductConfig = file_get_contents(static::PAYMENT_CONFIG_FILE_PATH . $product_code . '.json');

            if ($paymentProductConfig === false) {
                return null;
            }

            return new PaymentProduct(
                json_decode(
                    $paymentProductConfig,
                    true
                )
            );
        }

        return null;
    }

    /**
     * Configure hosted fields request for the current payment method.
     *
     * @param array<string,mixed> $payload
     */
    protected function hydrateHostedFields(
        OrderRequest $orderRequest,
        array $payload,
        OrderTransactionEntity $orderTransaction
    ): OrderRequest {
        if (isset($payload['payment_product'])) {
            $orderRequest->payment_product = $payload['payment_product'];
        }

        return $orderRequest;
    }

    /**
     * Configure hosted page request for the current payment method.
     */
    protected function hydrateHostedPage(
        HostedPaymentPageRequest $orderRequest,
        OrderTransactionEntity $orderTransaction
    ): HostedPaymentPageRequest {
        return $orderRequest;
    }

    /**
     * Generate the redirect URI after payment.
     */
    private function getRedirectUri(OrderTransactionEntity $orderTransaction, string $returnUrl, string $locale, Context $context): string
    {
        $isApplePay = false;

        if ($this->config->isHostedFields() || static::forceHostedFields()) {
            // hosted fields
            $payload = $this->getHostedFieldsPayload();
            $request = $this->generateRequestHostedFields($orderTransaction, $returnUrl, $locale, $context, $payload);
            $this->logger->info('Sending an hosted fields request', [$request]);

            $isApplePay = isset($request->custom_data['isApplePay']);

            $client = $this->clientService->getConfiguredClient($isApplePay);

            $response = $client->requestNewOrder($request, $payload['data_id'] ?? null);
            $this->logger->info('Hosted fields response received', $response->toArray());

            return $this->handleHostedFieldResponse($orderTransaction, $response, $returnUrl, $context);
        }

        if ($this->config->isHostedPage()) {
            // hosted page
            $request = $this->generateRequestHostedPage($orderTransaction, $returnUrl, $locale, $context);
            $this->logger->info('Sending an hosted page request', [$request]);

            $isApplePay = isset($request->custom_data['isApplePay']);

            $client = $this->clientService->getConfiguredClient($isApplePay);

            $response = $client->requestHostedPaymentPage($request);
            $this->logger->info('Hosted Page response received', $response->toArray());

            return $this->handleHostedPageResponse($orderTransaction, $response);
        }

        throw new UnexpectedValueException('Configuration mode "' . $this->config->getOperationMode() . '" is invalid');
    }

    /**
     * Generate the request on hosted page mode.
     */
    private function generateRequestHostedPage(
        OrderTransactionEntity $orderTransaction,
        string $returnUrl,
        string $locale,
        Context $context
    ): HostedPaymentPageRequest {
        /** @var HostedPaymentPageRequest $orderRequest */
        $orderRequest = $this->hydrateGenericOrderRequest(new HostedPaymentPageRequest(), $orderTransaction, $returnUrl, $locale, $context);
        $orderRequest->payment_product_list = static::getProductCode();

        $orderRequest->display_cancel_button = $this->config->isCancelButtonDisplayed();

        return $this->hydrateHostedPage($orderRequest, $orderTransaction);
    }

    /**
     *
     * @return array<string, mixed>
     */
    private function getHostedFieldsPayload(): array
    {
        $payload = json_decode((string) $this->request->get('hipay-response', '[]'), true);

        return is_array($payload) ? $payload : [];
    }

    /**
     * Generate the request on hosted fields mode.
     *
     * @param array<string, mixed> $payload
     */
    private function generateRequestHostedFields(
        OrderTransactionEntity $orderTransaction,
        string $returnUrl,
        string $locale,
        Context $context,
        array $payload
    ): OrderRequest {
        $orderRequest = $this->hydrateGenericOrderRequest(new OrderRequest(), $orderTransaction, $returnUrl, $locale, $context);

        if (!empty($payload)) {
            $requestInfo = $payload['browser_info'] ?? [];

            $browserInfo = new BrowserInfo();
            $browserInfo->ipaddr = IpAddress::getClientIp($this->request);
            $browserInfo->http_accept = 'application/json';
            $browserInfo->http_user_agent = $requestInfo['http_user_agent'] ?? null;
            $browserInfo->java_enabled = $requestInfo['java_enabled'] ?? null;
            $browserInfo->javascript_enabled = $requestInfo['javascript_enabled'] ?? false;
            $browserInfo->language = $requestInfo['language'] ?? null;
            $browserInfo->color_depth = $requestInfo['color_depth'] ?? null;
            $browserInfo->screen_height = $requestInfo['screen_height'] ?? null;
            $browserInfo->screen_width = $requestInfo['screen_width'] ?? null;
            $browserInfo->timezone = $requestInfo['timezone'] ?? null;

            $orderRequest->browser_info = $browserInfo;
            $orderRequest->device_fingerprint = $payload['device_fingerprint'] ?? null;
        }
        $orderRequest->payment_product = static::getProductCode();

        return $this->hydrateHostedFields($orderRequest, $payload, $orderTransaction);
    }

    /**
     * hydrate the generic orderRequest.
     */
    private function hydrateGenericOrderRequest(
        OrderRequest $orderRequest,
        OrderTransactionEntity $orderTransaction,
        string $returnUrl,
        string $locale,
        Context $context
    ): OrderRequest {
        $isCaptureAuto = static::forceCaptureAuto() || $this->config->isCaptureAuto();
        $order = $orderTransaction->getOrder();
        $operationId = Uuid::randomHex();
        $orderRequest->orderid = $order->getOrderNumber() . '-' . dechex(crc32($orderTransaction->getId()));
        $orderRequest->operation = $isCaptureAuto ? 'Sale' : 'Authorization';
        $orderRequest->description = $this->generateDescription($order->getLineItems(), 255, '...');

        if (static::requiresBasket()) {
            $orderRequest->basket = json_encode($this->generateBasket($order));
        }

        // Amounts data
        if ($order->getCurrency()) {
            $orderRequest->currency = $order->getCurrency()->getIsoCode();
        }
        $orderRequest->shipping = $order->getShippingTotal();
        $orderRequest->amount = $order->getAmountTotal();
        $orderRequest->tax = $order->getAmountTotal() - $order->getAmountNet();

        // Server Data
        $source = Source::toString();
        $orderRequest->source = $source ?: null;

        // Client Data
        $orderRequest->language = str_replace('-', '_', $locale);
        $orderRequest->ipaddr = IpAddress::getClientIp($this->request);
        $orderRequest->http_user_agent = $this->request->headers->get('User-Agent');
        $orderRequest->http_accept = 'application/json';
        $orderRequest->device_channel = DeviceChannel::BROWSER;

        // Customer data
        $orderRequest->cid = $order->getOrderCustomer()->getId();
        $orderRequest->customerBillingInfo = $this->generateCustomerBillingInfo($order);
        $orderRequest->customerShippingInfo = $this->generateCustomerShippingInfo($order);
        $orderRequest->custom_data = [
            'transaction_id' => $orderTransaction->getId(),
            'operation_id' => $operationId,
        ];

        $orderRequest->merchant_risk_statement = $this->generateMerchantRiskStatement($order, $context);
        $orderRequest->account_info = $this->generateAccountInfo($order, $context);

        $orderRequest->accept_url = $returnUrl;
        $orderRequest->pending_url = static::usesPendingPage()
            ? $this->getPendingUrl($returnUrl, $orderTransaction->getId())
            : $returnUrl;
        $distinctReturns = static::usesDistinctReturnStates();
        $orderRequest->decline_url = $returnUrl . '&return=' . ($distinctReturns ? TransactionState::DECLINED : TransactionState::ERROR);
        $orderRequest->exception_url = $returnUrl . '&return=' . TransactionState::ERROR;
        $orderRequest->cancel_url = $returnUrl . '&return=' . ($distinctReturns ? self::RETURN_CANCEL : TransactionState::ERROR);

        $orderRequest->notify_url = $this->request->getSchemeAndHttpHost() . '/api/hipay/notify';

        return $orderRequest;
    }

    /**
     * Generate a description.
     */
    private function generateDescription(OrderLineItemCollection $lineItems, int $maxLength, string $trailing): string
    {
        $description = [];
        foreach ($lineItems as $lineItem) {
            $description[] = $lineItem->getQuantity() . ' x ' . $lineItem->getLabel();
        }
        $description = implode(' + ', $description);
        $maxLength -= strlen($trailing);

        return strlen($description) <= $maxLength ? $description : substr($description, 0, $maxLength) . $trailing;
    }

    private function generateBasket(OrderEntity $order): array
    {
        $listType = [
            'promotion' => 'discount',
        ];

        $basket = [];
        foreach ($order->getLineItems() as $lineItem) {
            $tax_rate = $lineItem->getPrice()->getTaxRules()->first() ? $lineItem->getPrice()->getTaxRules()->first()->getTaxRate() : null;
            $basket[] = [
                'product_reference' => $lineItem->getPayload()['productNumber'],
                'name' => $lineItem->getLabel(),
                'type' => $listType[$lineItem->getType()] ?? 'good',
                'quantity' => $lineItem->getQuantity(),
                'unit_price' => $lineItem->getUnitPrice(),
                'discount' => 0,
                'tax_rate' => $tax_rate,
                'total_amount' => $lineItem->getTotalPrice(),
            ];
        }

        return $basket;
    }

    /**
     * Retreive billing informations.
     */
    private function generateCustomerBillingInfo(OrderEntity $order): CustomerBillingInfoRequest
    {
        $billingAddress = $order->getBillingAddress();

        //if getBillingAddress() returns null, get it from the addresses collection
        if (!$billingAddress) {
            $billingAddress = $order->getAddresses()->get($order->getBillingAddressId());
        }

        $billingInfo = new CustomerBillingInfoRequest();
        // Identity
        $billingInfo->firstname = $billingAddress->getFirstName();
        $billingInfo->lastname = $billingAddress->getLastName();
        $billingInfo->email = $order->getOrderCustomer()->getEmail();
        $billingInfo->gender = $this->generateGender($billingAddress->getSalutation());
        $billingInfo->phone = $this->formatPhoneNumber(
            $billingAddress->getPhoneNumber(),
            $billingAddress->getCountry()->getIso()
        );

        // Postal data
        $billingInfo->recipientinfo = $billingAddress->getCompany();
        $billingInfo->streetaddress = $billingAddress->getStreet();
        $billingInfo->streetaddress2 = trim(
            trim($billingAddress->getAdditionalAddressLine1()) . ' ' . trim($billingAddress->getAdditionalAddressLine2())
        );
        $billingInfo->zipcode = $billingAddress->getZipcode();
        $billingInfo->city = $billingAddress->getCity();
        $billingInfo->country = $billingAddress->getCountry()->getIso();

        $billingInfo->state = $this->generateState(
            $billingInfo->country,
            $billingAddress->getCountryState()
        );

        return $billingInfo;
    }

    /**
     * Retreive shipping informations.
     */
    private function generateCustomerShippingInfo(OrderEntity $order): CustomerShippingInfoRequest
    {
        $shippingInfo = new CustomerShippingInfoRequest();

        if ($primaryDelivery = $order->getDeliveries()->first()) {
            $shippingAddress = $primaryDelivery->getShippingOrderAddress();
            // Identity
            $shippingInfo->shipto_firstname = $shippingAddress->getFirstName();
            $shippingInfo->shipto_lastname = $shippingAddress->getLastName();
            $shippingInfo->shipto_gender = $this->generateGender($shippingAddress->getSalutation());
            $shippingInfo->shipto_phone = $shippingAddress->getPhoneNumber();
            $shippingInfo->shipto_phone = $this->formatPhoneNumber(
                $shippingAddress->getPhoneNumber(),
                $shippingAddress->getCountry()->getIso()
            );

            // Postal data
            $shippingInfo->shipto_recipientinfo = $shippingAddress->getCompany();
            $shippingInfo->shipto_streetaddress = $shippingAddress->getStreet();
            $shippingInfo->shipto_streetaddress2 = trim(
                trim($shippingAddress->getAdditionalAddressLine1()) . ' ' . trim($shippingAddress->getAdditionalAddressLine2())
            );
            $shippingInfo->shipto_city = $shippingAddress->getCity();
            $shippingInfo->shipto_zipcode = $shippingAddress->getZipcode();
            $shippingInfo->shipto_country = $shippingAddress->getCountry()->getIso();
            $shippingInfo->shipto_state = $this->generateState(
                $shippingInfo->shipto_country,
                $shippingAddress->getCountryState()
            );
        }

        return $shippingInfo;
    }

    /**
     * Generate Merchant risk statement.
     */
    private function generateMerchantRiskStatement(OrderEntity $order, Context $context): MerchantRiskStatement
    {
        $statement = new MerchantRiskStatement();

        // Delivery time frame
        if ($primaryDelivery = $order->getDeliveries()->first()) {
            $deliveryDelay = $primaryDelivery->getShippingDateEarliest()->diff(new \DateTime());

            $statement->delivery_time_frame = DeliveryTimeFrame::TWO_DAY_OR_MORE_SHIPPING;
            if ($deliveryDelay->days < 1) {
                $statement->delivery_time_frame = DeliveryTimeFrame::OVERNIGHT_SHIPPING;
            } elseif ($deliveryDelay->days < 2) {
                $statement->delivery_time_frame = DeliveryTimeFrame::SAME_DAY_SHIPPING;
            }
        }

        // Purchase Indicator
        $statement->purchase_indicator = PurchaseIndicator::FUTURE_AVAILABILITY;
        foreach ($order->getLineItems() as $lineItem) {
            $payload = $lineItem->getPayload();
            if ($payload && array_key_exists('stock', $payload) && $payload['stock'] > 0) {
                $statement->purchase_indicator = PurchaseIndicator::MERCHANDISE_AVAILABLE;
                break;
            }
        }

        // Reorder indicator
        $statement->reorder_indicator = ReorderIndicator::FIRST_TIME_ORDERED;

        $customer = $order->getOrderCustomer()->getCustomer();
        if ($customer) {
            $orderCustomers = $this->getOrderCustomers($customer->getId(), $context);

            $sameOrders = $orderCustomers->filter(
                function (OrderCustomerEntity $orderCustomer) use ($order) {
                    $mapLineItemsCallback = function (OrderLineItemCollection $lineItems) {
                        /* @infection-ignore-all */
                        $lineItemsHashs = $lineItems->map(
                            fn(OrderLineItemEntity $lineItem) => $lineItem->getQuantity() . $lineItem->getProductId()
                        );
                        sort($lineItemsHashs);

                        return $lineItemsHashs;
                    };

                    return $order->getId() !== $orderCustomer->getOrderId()
                        && $mapLineItemsCallback($order->getLineItems()) === $mapLineItemsCallback($orderCustomer->getOrder()->getLineItems());
                }
            );

            if (count($sameOrders)) {
                $statement->reorder_indicator = ReorderIndicator::REORDERED;
            }
        }

        // Shipping indicator
        $statement->shipping_indicator = $this->generateShippingIndicator($order, $context);

        // Gift card
        $statement->gift_card = new GiftCard();

        return $statement;
    }

    /**
     * Generate Account Info.
     */
    private function generateAccountInfo(OrderEntity $order, Context $context): AccountInfo
    {
        $customer = $order->getOrderCustomer()->getCustomer();
        $accountInfo = new AccountInfo();

        $accountInfo->customer = new Customer();

        if ($customer) {
            $accountChange = ($customer->getUpdatedAt() ?? $customer->getCreatedAt());
            $accountInfo->customer->account_change = (int) $accountChange->format('Ymd');

            $accountInfo->customer->opening_account_date = (int) $customer->getCreatedAt()->format('Ymd');

            $accountInfo->purchase = new Purchase();
            $accountInfo->purchase->count = count(
                $this->getOrderCustomers($customer->getId(), $context)->filter(
                    fn(OrderCustomerEntity $oc) => $oc->getOrderId() !== $order->getId()
                        && $oc->getOrder()->getCreatedAt() >= (new \DateTime())->modify('-6 months')
                )
            );

            $countPaymentAttemptFn = fn(OrderCustomerCollection $occ, $delay) => (int) array_sum(
                $occ->map(
                    fn(OrderCustomerEntity $oc) => count(
                        $oc->getOrder()->getTransactions()->filter(
                            fn(OrderTransactionEntity $ot) => $ot->getOrderId() !== $order->getId()
                                && CreditCard::class === $ot->getPaymentMethod()->getHandlerIdentifier()
                                && $ot->getCreatedAt() >= (new \DateTime())->modify($delay)
                        )
                    )
                )
            );

            $orderCustomers = $this->getOrderCustomers($customer->getId(), $context);

            $accountInfo->purchase->payment_attempts_24h = $countPaymentAttemptFn($orderCustomers, '-1 day');
            $accountInfo->purchase->payment_attempts_1y = $countPaymentAttemptFn($orderCustomers, '-1 year');

            $accountInfo->shipping = new Shipping();

            if ($primaryDelivery = $order->getDeliveries()->first()) {
                $shippingAddress = $primaryDelivery->getShippingOrderAddress();
                $hashAddress = $this->getAddressHash($shippingAddress);
                foreach ($orderCustomers as $oc) {
                    if ($oc->getOrderId() !== $order->getId() && $hashAddress === $this->getAddressHash($shippingAddress)) {
                        $accountInfo->shipping->shipping_used_date = (int) $oc->getOrder()->getCreatedAt()->format('Ymd');
                        break;
                    }
                }
            }
        } else {
            $accountInfo->customer->account_change = (int) (new \DateTime())->format('Ymd');
            $accountInfo->customer->opening_account_date = (int) (new \DateTime())->format('Ymd');
            $accountInfo->purchase = new Purchase();
            $accountInfo->purchase->count = 0;
            $accountInfo->purchase->payment_attempts_24h = 0;
            $accountInfo->purchase->payment_attempts_1y = 0;
            $accountInfo->shipping = new Shipping();
        }

        return $accountInfo;
    }

    /**
     * Convert Salutation into gender.
     */
    private function generateGender(?SalutationEntity $salutation): string
    {
        $gender = 'U';

        if ($salutation) {
            if ( $salutation->getSalutationKey() === 'mrs') {
                $gender = 'F';
            } elseif ( $salutation->getSalutationKey() === 'mr') {
                $gender = 'M';
            }
        }

        return $gender;
    }

    /**
     * Generate the State field.
     */
    private function generateState(string $country, ?CountryStateEntity $countryState): ?string
    {
        $state = null;

        if (in_array($country, ['US', 'CA']) && $countryState) {
            $state = $countryState->getName();
        }

        return $state;
    }

    /**
     * Determinate the shipping indicator.
     */
    private function generateShippingIndicator(OrderEntity $order, Context $context): int
    {
        if ($primaryDelivery = $order->getDeliveries()->first()) {
            $shippingAddress = $primaryDelivery->getShippingOrderAddress();
            $shippingHash = $this->getAddressHash($shippingAddress);

            $billingAddress = $order->getBillingAddress();
            if (!$billingAddress) {
                $billingAddress = $order->getAddresses()->get($order->getBillingAddressId());
            }

            if ($billingAddress && $this->getAddressHash($billingAddress) === $shippingHash) {
                return ShippingIndicator::SHIP_TO_CARDHOLDER_BILLING_ADDRESS;
            }

            if ($customer = $order->getOrderCustomer()->getCustomer()) {
                foreach ($this->getOrderCustomers($customer->getId(), $context) as $orderCustomer) {
                    $customerOrder = $orderCustomer->getOrder();
                    $customerPrimaryDelivery = $customerOrder->getDeliveries()->first();
                    if (
                        $customerPrimaryDelivery
                        && $orderCustomer->getOrderId() !== $order->getId()
                        && $shippingHash == $this->getAddressHash($customerPrimaryDelivery->getShippingOrderAddress())
                    ) {
                        return ShippingIndicator::SHIP_TO_VERIFIED_ADDRESS;
                    }
                }
            }
        }

        return ShippingIndicator::SHIP_TO_DIFFERENT_ADDRESS;
    }

    /**
     * Generate an hash for an address.
     *
     * @infection-ignore-all
     */
    private function getAddressHash(OrderAddressEntity $address): string
    {
        return $address->getSalutationId()
            . $address->getFirstName()
            . $address->getLastName()
            . $address->getStreet()
            . $address->getZipcode()
            . $address->getCity()
            . $address->getCompany()
            . $address->getTitle()
            . $address->getPhoneNumber()
            . $address->getAdditionalAddressLine1()
            . $address->getAdditionalAddressLine2()
            . $address->getCountryId()
            . $address->getCountryStateId();
    }

    /**
     * Get the OrderCustomers from a customer Id.
     */
    private function getOrderCustomers(string $customerId, Context $context): OrderCustomerCollection
    {
        return new OrderCustomerCollection(
            $this->orderCustomerRepository->search(
                (new Criteria())
                    ->addFilter(new EqualsFilter('customerId', $customerId))
                    ->addAssociation('order')
                    ->addAssociation('order.deliveries')
                    ->addAssociation('order.transactions')
                    ->addAssociation('order.transactions.paymentMethod')
                    ->addAssociation('order.lineItems')
                    ->addSorting(new FieldSorting('order.createdAt', FieldSorting::DESCENDING))
                    ->setLimit(5),
                $context
            )->getEntities()
        );
    }

    /**
     * Format a phone number.
     *
     * @param PhoneNumberFormat $format libphonenumber\PhoneNumberFormat const
     */
    protected function formatPhoneNumber(?string $phoneNumber, ?string $isoCountry = null, PhoneNumberFormat $format = PhoneNumberFormat::E164): ?string
    {
        try {
            $phoneUtil = PhoneNumberUtil::getInstance();

            if ($phoneUtil->isValidNumber($parsed = $phoneUtil->parse($phoneNumber, $isoCountry))) {
                return str_replace(' ', '', $phoneUtil->format($parsed, $format));
            }
        } catch (\Throwable $e) {
            if ($phoneNumber) {
                $this->logger->error('Error on parsing phone number "' . $phoneNumber . '"');
            }
            unset($e);
        }

        return null;
    }

    /**
     * Handle hosted fields response and return the redirect url.
     */
    protected function handleHostedFieldResponse(OrderTransactionEntity $orderTransaction, Transaction $response, string $returnUrl, Context $context): string
    {
        // error as main return
        $redirect = $returnUrl . '&return=' . TransactionState::ERROR;

        switch ($response->getState()) {
            case TransactionState::FORWARDING:
                $redirect = $response->getForwardUrl();
                break;
            case TransactionState::COMPLETED:
            case TransactionState::PENDING:
                $redirect = static::usesPendingPage()
                    ? $this->getPendingUrl($returnUrl, $orderTransaction->getId())
                    : $returnUrl;
                break;

            case TransactionState::DECLINED:
                $redirect = $returnUrl . '&return=' . TransactionState::DECLINED;
                break;
        }

        return $redirect;
    }

    /**
     * Handle hosted page response and return the redirect url.
     */
    protected function handleHostedPageResponse(OrderTransactionEntity $orderTransaction, HostedPaymentPage $response): string
    {
        return $response->getForwardUrl();
    }
}
