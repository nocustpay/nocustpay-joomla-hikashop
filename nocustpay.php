<?php

defined('_JEXEC') or die;

require_once __DIR__ . '/vendor/autoload.php';

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Data\CreateCheckoutSessionData;
use NoCustPay\Exception\InvalidSignature;
use NoCustPay\Exception\NoCustPayException;
use NoCustPay\Exception\ValidationError;
use NoCustPay\Payment;
use NoCustPay\Site;
use NoCustPay\Webhook;
use NoCustPayHikashop\IncomingWebhook;
use NoCustPayHikashop\Logger;
use NoCustPayHikashop\OrderConfirmer;
use NoCustPayHikashop\OrderLock;
use NoCustPayHikashop\PlainResponse;
use NoCustPayHikashop\RecordedPayments;
use NoCustPayHikashop\Settings;

class plgHikashoppaymentNocustpay extends hikashopPaymentPlugin
{
    private const SECRET_TYPE = 'nocustpay_secret';

    public $accepted_currencies = [
        'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY', 'CNY', 'KRW', 'INR', 'BDT',
        'PKR', 'LKR', 'NPR', 'IDR', 'MYR', 'SGD', 'THB', 'PHP', 'VND', 'AED',
        'SAR', 'TRY', 'EGP', 'NGN', 'KES', 'GHS', 'ZAR', 'BRL', 'MXN', 'ARS', 'COP',
    ];

    public $multiple = true;

    public $name = 'nocustpay';

    public $redirectUrl = '';

    public $errorMessage = '';

    protected $autoloadLanguage = true;

    public $pluginConfig = [
        'api_key' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_API_KEY', self::SECRET_TYPE],
        'webhook_secret' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_WEBHOOK_SECRET', self::SECRET_TYPE],
        'sandbox' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_SANDBOX', 'boolean', '0'],
        'debug' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_DEBUG', 'boolean', '0'],
        'verified_status' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_VERIFIED_STATUS', 'orderstatus'],
        'hold_status' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_HOLD_STATUS', 'orderstatus'],
        'invalid_status' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_INVALID_STATUS', 'orderstatus'],
        'notify_url' => ['PLG_HIKASHOPPAYMENT_NOCUSTPAY_WEBHOOK_URL', 'html', ''],
    ];

    public function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);

        $this->pluginConfig['notify_url'][2] = $this->notifyUrl();
    }

    public function pluginConfigDisplay($optionType, $extraOption, $type, $paramsType, $key, $element)
    {
        if ($optionType !== self::SECRET_TYPE) {
            return '';
        }

        $isSaved = trim((string) ($element->{$paramsType}->{$key} ?? '')) !== '';
        $name = sprintf('data[%s][%s][%s]', $type, $paramsType, $key);

        return '<input type="password" class="inputbox" autocomplete="new-password" value=""'
            . ' name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"'
            . ' placeholder="' . htmlspecialchars($isSaved ? Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_SECRET_SAVED') : '', ENT_QUOTES, 'UTF-8') . '" />';
    }

    public function onPaymentConfigurationSave(&$element)
    {
        $saved = IncomingWebhook::savedParamsOf((int) ($element->payment_id ?? 0));
        $params = is_object($element->payment_params ?? null) ? $element->payment_params : new stdClass();

        foreach (Settings::SECRET_KEYS as $key) {
            if (trim((string) ($params->{$key} ?? '')) === '' && $saved !== null && isset($saved->{$key})) {
                $params->{$key} = $saved->{$key};
            }
        }

        $element->payment_params = $params;

        return method_exists(parent::class, 'onPaymentConfigurationSave') ? parent::onPaymentConfigurationSave($element) : true;
    }

    public function getPaymentDefaultValues(&$element)
    {
        $element->payment_name = Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_DEFAULT_TITLE');
        $element->payment_description = Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_DEFAULT_DESCRIPTION');
        $element->payment_params->address_type = 'billing';
        $element->payment_params->verified_status = Settings::DEFAULT_VERIFIED_STATUS;
        $element->payment_params->hold_status = Settings::DEFAULT_HOLD_STATUS;
        $element->payment_params->invalid_status = Settings::DEFAULT_INVALID_STATUS;
    }

    public function onAfterOrderConfirm(&$order, &$methods, $method_id)
    {
        parent::onAfterOrderConfirm($order, $methods, $method_id);

        $settings = new Settings($this->payment_params);
        $logger = new Logger($settings);

        try {
            $session = $this->sessionFor($order, $settings);
            $this->redirectUrl = $session->isPending()
                ? $session->url()
                : $this->returnUrlFor((int) $order->order_id, $settings) . '&session_id=' . rawurlencode($session->id());
        } catch (ValidationError $error) {
            $logger->error('ValidationError: ' . $error->getMessage());
            $this->errorMessage = $error->getMessage();
        } catch (NoCustPayException | InvalidArgumentException $error) {
            $logger->error(sprintf('%s: %s', (new ReflectionClass($error))->getShortName(), $error->getMessage()));
            $this->errorMessage = Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_UNAVAILABLE');
        }

        if ($this->redirectUrl === '' && $this->errorMessage === '') {
            $this->errorMessage = Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_UNAVAILABLE');
        }

        return $this->showPage('end');
    }

    public function onPaymentNotification(&$statuses)
    {
        if ($this->app->getInput()->getInt('nocustpay_return', 0) === 1) {
            $this->handleReturn();

            return true;
        }

        $this->handleWebhook();

        return true;
    }

    private function handleWebhook(): void
    {
        $rawBody = (string) file_get_contents('php://input');
        $signature = $this->app->getInput()->server->getString('HTTP_X_WEBHOOK_SIGNATURE', '');

        foreach (IncomingWebhook::secretsFor($this->name) as $secret) {
            try {
                $event = Webhook::verify($rawBody, $signature, $secret);
            } catch (InvalidSignature) {
                continue;
            }

            $this->answerVerified($event->payment(), $secret);
        }

        PlainResponse::send(401, 'Invalid signature');
    }

    private function answerVerified(Payment $payment, string $secret): never
    {
        $orderId = $payment->orderReference(IncomingWebhook::PLATFORM, 'order_id', $this->siteFingerprint());
        if ($orderId === null || ! ctype_digit($orderId)) {
            PlainResponse::send(200, 'Ignored');
        }

        $order = $this->ownOrder((int) $orderId);
        if ($order === null) {
            PlainResponse::send(404, 'Order not found');
        }

        $settings = new Settings($this->payment_params);
        if (! hash_equals($settings->webhookSecret(), $secret)) {
            PlainResponse::send(200, 'Ignored');
        }

        $logger = new Logger($settings);

        try {
            $handled = $this->confirmLocked((int) $orderId, $payment, $settings, $logger);
        } catch (Throwable $throwable) {
            $logger->error(sprintf('Webhook for order %s failed: %s', $orderId, $throwable->getMessage()));
            PlainResponse::send(500, 'Error');
        }

        if (! $handled) {
            PlainResponse::send(503, 'Order is locked, retry later');
        }

        PlainResponse::send(200, 'OK');
    }

    private function handleReturn(): void
    {
        $input = $this->app->getInput();
        $orderId = $input->getInt('order_id', 0);
        $order = $this->ownOrder($orderId);
        if ($order === null) {
            $this->app->redirect(HIKASHOP_LIVE);
        }

        $settings = new Settings($this->payment_params);
        if (! $settings->acceptsReturnKey($orderId, $input->getString('key', ''))) {
            $this->app->redirect(HIKASHOP_LIVE);
        }

        $session = $this->confirmSession($order, $input->getString('session_id', ''), $settings);

        if ($session !== null && ($session->isExpired() || $session->isCancelled())) {
            $this->app->redirect(HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=order&task=cancel_order&order_id=' . $orderId);
        }

        if ($session !== null && $session->isPending()) {
            $this->app->enqueueMessage(Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_AWAITING_CONFIRMATION'));
        }

        $this->app->redirect(HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=checkout&task=after_end&order_id=' . $orderId);
    }

    private function confirmSession(object $order, string $sessionId, Settings $settings): ?CheckoutSession
    {
        if ($sessionId === '') {
            return null;
        }

        $logger = new Logger($settings);

        try {
            $session = $settings->client()->checkoutSessions->retrieve($sessionId);
            if (! $this->belongsTo($session, $order)) {
                return null;
            }

            if ($this->confirmLocked((int) $order->order_id, $session, $settings, $logger)) {
                return $session;
            }
        } catch (Throwable $throwable) {
            $logger->error(sprintf('Return for order %d failed: %s', $order->order_id, $throwable->getMessage()));

            return null;
        }

        $this->app->enqueueMessage(Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_AWAITING_CONFIRMATION'));

        return null;
    }

    private function confirmLocked(int $orderId, CheckoutSession|Payment $payment, Settings $settings, Logger $logger): bool
    {
        return (new OrderLock())->holding($orderId, function () use ($orderId, $payment, $settings, $logger): void {
            $order = $this->getOrder($orderId);
            if (is_object($order)) {
                $this->confirmer($settings, $logger)->confirm($order, $payment);
            }
        });
    }

    private function belongsTo(CheckoutSession $session, object $order): bool
    {
        $metadata = $session->metadata();

        return ($metadata['platform'] ?? null) === IncomingWebhook::PLATFORM
            && ($metadata['site'] ?? null) === $this->siteFingerprint()
            && (string) ($metadata['order_id'] ?? '') === (string) $order->order_id;
    }

    private function ownOrder(int $orderId): ?object
    {
        $order = $this->getOrder($orderId);
        if (! is_object($order) || ($order->order_payment_method ?? '') !== $this->name) {
            return null;
        }

        $this->loadPaymentParams($order);

        return empty($this->payment_params) ? null : $order;
    }

    private function confirmer(Settings $settings, Logger $logger): OrderConfirmer
    {
        return new OrderConfirmer(
            $settings,
            $logger,
            new RecordedPayments(),
            fn (int $orderId) => $this->getOrder($orderId),
            function (int $orderId, ?string $status, stdClass $history, bool $notifyCustomer) {
                return $this->modifyOrder($orderId, $status, $history, $notifyCustomer);
            }
        );
    }

    private function sessionFor(object $order, Settings $settings): CheckoutSession
    {
        $orderId = (int) $order->order_id;
        $currencyCode = strtoupper((string) hikashop_get('class.currency')->get($order->order_currency_id)->currency_code);
        $amount = Amount::format($order->order_full_price, $currencyCode);
        $billing = $order->cart->billing_address ?? null;
        $name = trim(($billing->address_firstname ?? '') . ' ' . ($billing->address_lastname ?? ''));
        $returnUrl = $this->returnUrlFor($orderId, $settings);
        $externalId = sprintf('%s-%s-%d-%s-%s', IncomingWebhook::PLATFORM, $this->siteFingerprint(), $orderId, $amount, $currencyCode);

        $data = CreateCheckoutSessionData::make(
            $name !== '' ? $name : (string) ($order->customer->name ?? ''),
            (string) ($order->customer->user_email ?? ''),
            $amount,
            $currencyCode
        )
            ->withDescription(sprintf('Order #%d – %s', $orderId, $this->app->get('sitename')))
            ->withSuccessUrl($returnUrl)
            ->withCancelUrl($returnUrl)
            ->withWebhookUrl($this->notifyUrl())
            ->withMetadata([
                'platform' => IncomingWebhook::PLATFORM,
                'order_id' => (string) $orderId,
                'plugin_version' => Settings::VERSION,
                'site' => $this->siteFingerprint(),
            ]);

        $client = $settings->client();
        $session = $client->checkoutSessions->create($data->withExternalId($externalId));
        $orderCreatedAt = (int) ($order->order_created ?? 0);
        $predatesOrder = $orderCreatedAt > 0 && $session->createdAt() !== null && strtotime($session->createdAt()) < $orderCreatedAt;

        if ($session->isExpired() || $session->isCancelled() || $predatesOrder) {
            return $client->checkoutSessions->create($data->withExternalId($externalId . '-' . time()));
        }

        return $session;
    }

    private function returnUrlFor(int $orderId, Settings $settings): string
    {
        return $this->notifyUrl() . '&nocustpay_return=1&order_id=' . $orderId . '&key=' . $settings->returnKeyFor($orderId);
    }

    private function siteFingerprint(): string
    {
        return Site::fingerprint(Uri::root());
    }

    private function notifyUrl(): string
    {
        return HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=' . $this->name . '&tmpl=component';
    }
}
