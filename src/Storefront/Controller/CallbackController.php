<?php declare(strict_types=1);

namespace JovepayPlugin\Storefront\Controller;

use JovepayPlugin\Util\PaymentLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * Payment return / IPN endpoints. Routes are declared in Resources/config/routes.yaml
 * so the same controller works from Shopware 6.2 through 6.7.
 *
 * Class-level scope for Shopware < 6.4.11 (YAML array defaults alone break there).
 * RouteScopeCompatSubscriber also normalizes `_routeScope` at runtime.
 *
 * @\Shopware\Core\Framework\Routing\Annotation\RouteScope(scopes={"storefront"})
 */
class CallbackController extends StorefrontController
{
    /** @var PaymentLogger */
    private $logger;

    /** @var object */
    private $orderTransactionRepository;

    /** @var OrderTransactionStateHandler */
    private $transactionStateHandler;

    /** @var SystemConfigService */
    private $systemConfigService;

    /**
     * @param object $orderTransactionRepository
     */
    public function __construct(
        PaymentLogger $logger,
        $orderTransactionRepository,
        OrderTransactionStateHandler $transactionStateHandler,
        SystemConfigService $systemConfigService
    ) {
        $this->logger = $logger;
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->transactionStateHandler = $transactionStateHandler;
        $this->systemConfigService = $systemConfigService;
    }

    public function error(Request $request, SalesChannelContext $context): Response
    {
        $this->logger->logRequest('JOVEpay error page requested', $request);

        $payload = $this->mergeRequestPayload($request, [
            'paymentStatus' => 'cancelled',
            'message' => '',
            'redirectURL' => '/',
            '_sw_order' => '',
        ]);

        $userMessage = (string) ($payload['message'] ?? '');
        $payload['message'] = '<h1 class="finish-header jovepay-callback__error-title">'
            . 'We could not confirm your payment.'
            . '</h1>'
            . '<h3 class="finish-header jovepay-callback__error-title">'
            . 'Please contact the shop with your order details.'
            . '</h3>'
            . '<div class="jovepay-callback__error-detail"><pre>'
            . htmlspecialchars($userMessage, ENT_QUOTES, 'UTF-8')
            . '</pre></div>';

        return $this->renderStorefront('@JovepayPlugin/callback/index.html.twig', $payload);
    }

    public function process(Request $request, SalesChannelContext $context): Response
    {
        try {
            $payload = $this->mergeRequestPayload($request, [
                'message' => '',
                'redirectURL' => '/',
                'paymentStatus' => 'in_progress',
                '_sw_order' => '',
            ]);

            // Legacy success URLs included _sw_payment_token on this route. Hand off to Shopware
            // payment finalize so the payment handler runs and the customer reaches the finish page.
            if (!empty($payload['_sw_payment_token'])) {
                return $this->redirectToShopwarePaymentFinalize((string) $payload['_sw_payment_token']);
            }

            if (!empty($payload['_sw_order'])) {
                $criteria = (new Criteria([(string) $payload['_sw_order']]))->addAssociation('stateMachineState');
                $data = $this->orderTransactionRepository->search($criteria, $context->getContext());
                if ($data->getTotal() > 0) {
                    $transaction = $data->first();
                    $state = $transaction->getStateMachineState();
                    $status = $state !== null ? $state->getTechnicalName() : 'in_progress';
                    $orderId = $transaction->getOrderId();
                    $payload['paymentStatus'] = $status;

                    if ($status === 'paid' && $orderId) {
                        return $this->forwardToRoute('frontend.checkout.finish.page', ['orderId' => $orderId]);
                    }
                }
            }

            return $this->renderStorefront('@JovepayPlugin/callback/index.html.twig', $payload);
        } catch (\Throwable $e) {
            $this->logger->error('JOVEpay process page failed', ['exception' => $e->getMessage()]);

            return $this->renderStorefront('@JovepayPlugin/callback/index.html.twig', [
                'paymentStatus' => 'failed',
                'message' => 'We could not confirm your payment. Please contact the shop with your order details.',
                'redirectURL' => '/',
                '_sw_order' => (string) $request->query->get('_sw_order', ''),
            ]);
        }
    }

    public function processCheck(Request $request, SalesChannelContext $context): Response
    {
        try {
            $payload = $this->mergeRequestPayload($request);

            if (!isset($payload['_sw_order'])) {
                return new JsonResponse(null, Response::HTTP_NO_CONTENT);
            }

            $criteria = (new Criteria([(string) $payload['_sw_order']]))->addAssociation('stateMachineState');
            $data = $this->orderTransactionRepository->search($criteria, $context->getContext());
            if ($data->getTotal() === 0) {
                return new JsonResponse(null, Response::HTTP_NO_CONTENT);
            }

            $state = $data->first()->getStateMachineState();
            $status = $state !== null ? $state->getTechnicalName() : 'in_progress';

            return new JsonResponse([
                '_sw_order' => $payload['_sw_order'],
                'payment_status' => $status,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('JOVEpay process check failed', ['exception' => $e->getMessage()]);

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }
    }

    /**
     * JOVEpay IPN. The only place that changes a payment state, and only for a
     * signed request that matches the order.
     */
    public function finalizeTransaction(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $this->logger->logRequest('JOVEpay IPN received', $request);

        if (!$this->isSignatureValid($request)) {
            return new JsonResponse(['error' => 'Invalid signature'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $orderTransactionId = $request->query->get('_sw_order', '');
        if (!\is_array($data) || !\is_string($data['paymentStatus'] ?? null) || !\is_string($orderTransactionId) || $orderTransactionId === '') {
            $this->logger->error('JOVEpay IPN refused: invalid payload');

            return new JsonResponse(['error' => 'Invalid payload'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $context = $salesChannelContext->getContext();
            $criteria = (new Criteria([$orderTransactionId]))
                ->addAssociation('stateMachineState')
                ->addAssociation('order.currency');
            $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();

            if ($transaction === null || $transaction->getOrder() === null) {
                $this->logger->error('JOVEpay IPN order transaction not found', ['_sw_order' => $orderTransactionId]);

                return new JsonResponse(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
            }

            $mismatch = $this->getPaymentMismatch($data, $transaction->getOrder());
            if ($mismatch !== null) {
                $this->logger->error('JOVEpay IPN refused: ' . $mismatch, ['_sw_order' => $orderTransactionId]);

                return new JsonResponse(['error' => 'Payment does not match order'], Response::HTTP_BAD_REQUEST);
            }

            $state = $transaction->getStateMachineState();
            $this->applyPaymentStatus(
                $orderTransactionId,
                $data['paymentStatus'],
                $state !== null ? $state->getTechnicalName() : 'in_progress',
                $context
            );
        } catch (\Throwable $e) {
            // Not acknowledged, so that JOVEpay retries.
            $this->logger->error('JOVEpay IPN processing failed', [
                '_sw_order' => $orderTransactionId,
                'exception' => $e->getMessage(),
            ]);

            return new JsonResponse(['error' => 'Processing failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    private function isSignatureValid(Request $request): bool
    {
        // An empty key would let anyone compute a valid signature.
        $secret = trim((string) $this->systemConfigService->get('JovepayPlugin.config.IPNSecret'));
        if ($secret === '') {
            $this->logger->error('JOVEpay IPN refused: IPN secret is not configured');

            return false;
        }

        $signature = trim((string) $request->headers->get('x-jovepay-sig', ''));
        if ($signature === '' || !hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            $this->logger->error('JOVEpay IPN refused: missing or invalid signature');

            return false;
        }

        return true;
    }

    /**
     * The signature proves who sent the IPN, not that the payment matches the
     * order: checkout parameters, including the callback URL holding _sw_order,
     * pass through the customer's browser.
     *
     * @param array<string, mixed> $data
     * @param object $order
     */
    private function getPaymentMismatch(array $data, $order): ?string
    {
        // Sent as "<sales channel name>_<order number>".
        $suffix = '_' . $order->getOrderNumber();
        $orderId = \is_scalar($data['orderId'] ?? null) ? (string) $data['orderId'] : '';
        if (substr($orderId, -\strlen($suffix)) !== $suffix) {
            return 'order number does not match';
        }

        if (filter_var($data['isTestnet'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && !$this->systemConfigService->get('JovepayPlugin.config.isTestnet')
        ) {
            return 'testnet payment, but the plugin is live';
        }

        $currency = $order->getCurrency();
        $paidCurrency = \is_string($data['priceCurrency'] ?? null) ? strtoupper($data['priceCurrency']) : '';
        if ($currency === null || $paidCurrency !== strtoupper((string) $currency->getIsoCode())) {
            return 'currency does not match';
        }

        $amount = is_numeric($data['priceAmount'] ?? null) ? (float) $data['priceAmount'] : 0.0;
        $total = (float) $order->getAmountTotal();
        // The pay page rounds to two decimals, so allow half a cent, up to 1% of the total.
        if ($amount + min(0.0051, $total * 0.01) < $total) {
            return 'amount is less than the order total';
        }

        return null;
    }

    private function applyPaymentStatus(
        string $orderTransactionId,
        string $paymentStatus,
        string $currentState,
        Context $context
    ): void {
        $isOpen = \in_array($currentState, ['open', 'in_progress', 'unconfirmed', 'paid_partially', 'failed'], true);

        if ($paymentStatus === 'finished' && $isOpen) {
            if ($currentState === 'failed') {
                $this->transactionStateHandler->reopen($orderTransactionId, $context);
            }
            $this->transactionStateHandler->paid($orderTransactionId, $context);
        } elseif ($paymentStatus === 'partially_paid' && \in_array($currentState, ['open', 'in_progress', 'unconfirmed'], true)) {
            $this->markPaidPartially($orderTransactionId, $context);
        } elseif (\in_array($paymentStatus, ['failed', 'expired'], true) && $isOpen && $currentState !== 'failed') {
            $this->transactionStateHandler->fail($orderTransactionId, $context);
        } else {
            // Includes "confirmed" and "sending": JOVEpay sends "confirmed" before it
            // checks that the full amount was received, so only "finished" is paid.
            $this->logger->info('JOVEpay IPN acknowledged without a state change', [
                '_sw_order' => $orderTransactionId,
                'currentState' => $currentState,
                'paymentStatus' => $paymentStatus,
            ]);
        }
    }

    private function redirectToShopwarePaymentFinalize(string $paymentToken): Response
    {
        $router = $this->container->get('router');

        foreach (['payment.finalize.transaction', 'frontend.payment.finalize.transaction'] as $routeName) {
            try {
                $url = $router->generate(
                    $routeName,
                    ['_sw_payment_token' => $paymentToken],
                    RouterInterface::ABSOLUTE_PATH
                );

                return new RedirectResponse($url);
            } catch (\Throwable $ignored) {
                // Try next known route name.
            }
        }

        // Fallback path used by Shopware 6.4–6.7 payment finalize.
        return new RedirectResponse('/payment/finalize-transaction?' . http_build_query([
            '_sw_payment_token' => $paymentToken,
        ]));
    }

    private function isJson(string $string): bool
    {
        json_decode($string);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * @param array<string, mixed> $defaults
     *
     * @return array<string, mixed>
     */
    private function mergeRequestPayload(Request $request, array $defaults = []): array
    {
        $content = $request->getContent();
        $json = $this->isJson($content) ? json_decode($content, true) : [];
        if (!\is_array($json)) {
            $json = [];
        }

        return array_replace($defaults, $request->request->all(), $request->query->all(), $json);
    }

    private function markPaidPartially(string $orderTransactionId, Context $context): void
    {
        $methods = \get_class_methods($this->transactionStateHandler) ?: [];
        $method = \in_array('paidPartially', $methods, true) ? 'paidPartially' : 'payPartially';
        $this->transactionStateHandler->{$method}($orderTransactionId, $context);
    }
}
