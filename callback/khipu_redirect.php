<?php
/**
 * Pay button target: creates the Khipu payment for an invoice and sends the
 * payer to Khipu, or, for khipu/modal.js, answers JSON with the payment to
 * open over the page. A form with a `method` creates a payment of that method
 * only (see KhipuWhmcs\MethodChoice). With action=cancel, modal.js deletes at Khipu the
 * payment the payer just cancelled or failed in the modal.
 *
 * Everything sent to Khipu is read from WHMCS here, never from the form: the
 * form only proves it was rendered by khipu_link() (see KhipuWhmcs\PayLink).
 */

use KhipuWhmcs\Client;
use KhipuWhmcs\Gateway;
use KhipuWhmcs\MethodChoice;
use KhipuWhmcs\Methods;
use KhipuWhmcs\ModalCancel;
use KhipuWhmcs\PayLink;
use KhipuWhmcs\PaymentCustom;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../khipu/autoload.php';

$gatewayParams = getGatewayVariables(Gateway::MODULE);

if (empty($gatewayParams['type'])) {
    die('Module Not Activated');
}

if ('POST' !== (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '')) {
    Gateway::redirect(Gateway::systemUrl($gatewayParams) . 'clientarea.php');
}

// Every way out below, as the plain form expects it or as modal.js does.
$json = 'json' === Gateway::param(isset($_POST['response']) ? $_POST['response'] : '');
// modal.js reads errors from the body: proxies such as Cloudflare replace the body of error statuses with their own page.
$jsonError = function ($message) {
    Gateway::json(200, array('error' => $message));
};
$goTo = function ($url) use ($json) {
    $json ? Gateway::json(200, array('location' => $url)) : Gateway::redirect($url);
};
$fail = function ($code, $message, $backUrl) use ($json, $jsonError) {
    $json ? $jsonError($message) : Gateway::errorPage($code, $message, $backUrl);
};

$link = PayLink::decode(
    isset($_POST['invoice_id']) ? $_POST['invoice_id'] : null,
    isset($_POST['exp']) ? $_POST['exp'] : null,
    isset($_POST['sig']) ? $_POST['sig'] : null,
    Gateway::param($gatewayParams['secret']),
    time()
);

if ('cancel' === Gateway::param(isset($_POST['action']) ? $_POST['action'] : '')) {
    if (!ModalCancel::acceptsLink($link, isset($_POST['exp']) ? $_POST['exp'] : null, time())) {
        $jsonError('Este enlace de pago no es válido.');
    }
    if (!Gateway::isConfigured($gatewayParams)) {
        $jsonError('El pago con Khipu no está disponible en este momento.');
    }
    $paymentId = ModalCancel::paymentId(isset($_POST['payment_id']) ? $_POST['payment_id'] : null);
    if ('' === $paymentId) {
        $jsonError('Falta el pago a cancelar.');
    }

    $client = Client::withTimeouts(Gateway::param($gatewayParams['api_key']), Client::CHECKOUT_TIMEOUTS);
    $lookup = $client->getPayment($paymentId);
    if (!$lookup['ok'] && ModalCancel::logsLookupFailure($lookup['http'])) {
        logTransaction($gatewayParams['name'], array(
            'resultado' => 'No se pudo consultar en Khipu el pago que el cliente canceló en la ventana de pago: no se borró.',
            'factura' => $link['invoice_id'],
            'payment_id' => $paymentId,
            'http' => $lookup['http'],
            'detalle' => $lookup['message'],
        ), 'Error');
    }

    // The id comes from the browser: only a pending payment this module created for this invoice is deleted.
    if (!$lookup['ok'] || !ModalCancel::canDelete(
        $lookup['data'],
        Gateway::param($gatewayParams['receiver_id']),
        $link['invoice_id'],
        Gateway::param($gatewayParams['secret'])
    )) {
        Gateway::json(200, array('deleted' => false));
    }

    $deleted = $client->deletePayment($paymentId);
    if (!$deleted['ok']) {
        // Still payable at Khipu: a retry creates a second payment, and both can be paid.
        logTransaction($gatewayParams['name'], array(
            'resultado' => 'No se pudo borrar en Khipu el pago que el cliente canceló en la ventana de pago.',
            'factura' => $link['invoice_id'],
            'payment_id' => $paymentId,
            'http' => $deleted['http'],
            'detalle' => $deleted['message'],
        ), 'Error');
    }

    Gateway::json(200, array('deleted' => $deleted['ok']));
}

if (!$link['ok']) {
    if (PayLink::EXPIRED === $link['reason']) {
        // Authentic but old: the invoice page renders a fresh one.
        $goTo(Gateway::invoiceUrl($gatewayParams, $link['invoice_id']));
    }

    // A 2.x form still open in a browser posts the invoice id as transaction_id.
    $legacyInvoiceId = Gateway::param(isset($_POST['transaction_id']) ? $_POST['transaction_id'] : '');
    if ('' !== $legacyInvoiceId && ctype_digit($legacyInvoiceId)) {
        $goTo(Gateway::invoiceUrl($gatewayParams, $legacyInvoiceId));
    }

    $fail(400, 'Este enlace de pago no es válido. Vuelve a la factura e inténtalo de nuevo.', Gateway::systemUrl($gatewayParams) . 'clientarea.php');
}

$invoiceId = (int) $link['invoice_id'];
$invoiceUrl = Gateway::invoiceUrl($gatewayParams, $invoiceId);

if (!Gateway::isConfigured($gatewayParams)) {
    $fail(503, 'El pago con Khipu no está disponible en este momento.', $invoiceUrl);
}

$invoice = localAPI('GetInvoice', array('invoiceid' => $invoiceId));

if (!is_array($invoice) || !isset($invoice['result']) || 'success' !== $invoice['result']) {
    $fail(404, 'No encontramos esta factura.', Gateway::systemUrl($gatewayParams) . 'clientarea.php');
}

// Paid, cancelled or moved to another gateway since the page was rendered.
if ('Unpaid' !== $invoice['status'] || Gateway::MODULE !== $invoice['paymentmethod']) {
    $goTo($invoiceUrl);
}

// The same parameters WHMCS hands to khipu_link(): current balance, already
// converted when the gateway has "Convert To For Processing" set.
$params = getGatewayVariables(Gateway::MODULE, $invoiceId);
$currency = strtoupper(Gateway::param($params['currency']));
$amount = Client::formatAmount($params['amount'], $currency);

if ((float) $amount <= 0) {
    $goTo($invoiceUrl);
}

$choice = MethodChoice::resolve(isset($_POST['method']) ? $_POST['method'] : null, $params, $amount, $currency);
if (MethodChoice::INVOICE === $choice['action']) {
    $goTo($invoiceUrl);
}
if (MethodChoice::OUT_OF_RANGE === $choice['action']) {
    $fail(400, $choice['message'], $invoiceUrl);
}
$method = $choice['method'];

$invoiceAmount = isset($params['basecurrencyamount']) && '' !== Gateway::param($params['basecurrencyamount'])
    ? $params['basecurrencyamount'] : $params['amount'];
$invoiceCurrency = isset($params['basecurrency']) && '' !== Gateway::param($params['basecurrency'])
    ? $params['basecurrency'] : $currency;

$payload = array(
    'subject' => Gateway::truncate(Gateway::param($params['description']), 255),
    'currency' => $currency,
    'amount' => (float) $amount,
    'transaction_id' => (string) $invoiceId,
    'custom' => PaymentCustom::build($invoiceId, $invoiceAmount, $invoiceCurrency, $amount, $currency, Gateway::param($gatewayParams['secret'])),
    'return_url' => Gateway::invoiceUrl($gatewayParams, $invoiceId, 'paymentsuccess=true'),
    'cancel_url' => Gateway::invoiceUrl($gatewayParams, $invoiceId, 'paymentfailed=true'),
    'notify_url' => Gateway::systemUrl($gatewayParams) . 'modules/gateways/callback/khipu.php',
    'notify_api_version' => '3.0',
);

// Khipu then offers only that method, and its modal goes straight to the banks or the QR.
$mandatory = null === $method ? null : Methods::mandatoryPaymentMethod($method);
if (null !== $mandatory) {
    $payload['mandatory_payment_method'] = $mandatory;
}

$email = isset($params['clientdetails']['email']) ? Gateway::param($params['clientdetails']['email']) : '';
if ('' !== $email) {
    $payload['payer_email'] = $email;
}

$client = Client::withTimeouts(Gateway::param($gatewayParams['api_key']), Client::CHECKOUT_TIMEOUTS);
$response = $client->createPayment($payload);
$urlKey = MethodChoice::urlKey($method);
$paymentUrl = $response['ok'] && isset($response['data'][$urlKey]) && is_string($response['data'][$urlKey])
    ? $response['data'][$urlKey] : '';

if (0 === strpos($paymentUrl, 'https://')) {
    if ($json && !MethodChoice::opensInModal($method)) {
        $goTo($paymentUrl);
    }
    if ($json) {
        // payment_url (the method's own URL) for when kws.js does not load; the other two for when the payer closes the modal.
        Gateway::json(200, array(
            'payment_id' => (string) $response['data']['payment_id'],
            'payment_url' => $paymentUrl,
            'return_url' => $payload['return_url'],
            'cancel_url' => $payload['cancel_url'],
        ));
    }
    Gateway::redirect($paymentUrl);
}

// Khipu's reasons talk about the merchant setup (notify_url, credentials), so
// they go to the gateway log, not to the payer.
$errors = array();
foreach ($response['errors'] as $error) {
    $errors[] = ('' !== $error['field'] ? $error['field'] . ': ' : '') . $error['message'];
}
$entry = array(
    'resultado' => 'No se pudo crear el pago en Khipu.',
    'factura' => $invoiceId,
    'medio' => null === $method ? '' : $method,
    'http' => $response['http'],
    'detalle' => $response['ok'] ? 'La respuesta no trae una ' . $urlKey . ' https.' : $response['message'],
    'errores' => implode(' | ', $errors),
);
if ($response['ok']) {
    // Created but with no URL to pay it at: deleted, so it cannot be paid later on top of the next one.
    $deleted = $client->deletePayment((string) $response['data']['payment_id']);
    $entry['payment_id'] = (string) $response['data']['payment_id'];
    $entry['borrado'] = $deleted['ok'] ? 'sí' : 'no (HTTP ' . $deleted['http'] . ': ' . $deleted['message'] . ')';
}
logTransaction($gatewayParams['name'], $entry, 'Error');

$fail(502, 'No pudimos iniciar el pago con Khipu. Inténtalo de nuevo en unos minutos o elige otro medio de pago.', $invoiceUrl);
