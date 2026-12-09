<?php
/**
 * Khipu payment gateway for WHMCS 8.13 LTS and 9.x.
 *
 * Payments and refunds go through the Khipu API v3. The logic lives in
 * khipu/ (no WHMCS dependencies, unit tested); this file only maps WHMCS
 * parameters onto it.
 *
 * @see docs/technical-manual.md
 */

use KhipuWhmcs\Client;
use KhipuWhmcs\Gateway;
use KhipuWhmcs\Methods;
use KhipuWhmcs\PayButton;
use KhipuWhmcs\PayLink;
use KhipuWhmcs\RefundProcessor;
use KhipuWhmcs\RefundRules;
use WHMCS\Database\Capsule;
use WHMCS\Module\Gateway\Balance;
use WHMCS\Module\Gateway\BalanceCollection;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/khipu/autoload.php';

function khipu_MetaData()
{
    return array(
        'DisplayName' => 'Khipu',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    );
}

function khipu_config()
{
    // `receiver_id` and `secret` keep their 2.x names so upgraded installs keep their values.
    $config = array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'Khipu',
        ),
        'api_key' => array(
            'FriendlyName' => 'API Key',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'En tu cuenta Khipu: Opciones de la cuenta → Para integrar Khipu a tu sitio web.',
        ),
        'receiver_id' => array(
            'FriendlyName' => 'ID Cobrador',
            'Type' => 'text',
            'Size' => '20',
            'Description' => 'En el mismo lugar que la API Key.',
        ),
        'secret' => array(
            'FriendlyName' => 'Llave secreta',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'Verifica las notificaciones de pago de Khipu.',
        ),
        'payment_mode' => array(
            'FriendlyName' => 'Modo de pago',
            'Type' => 'dropdown',
            'Options' => array(
                PayButton::REDIRECT => 'Llevar al cliente a Khipu',
                PayButton::MODAL => 'Abrir Khipu en una ventana sobre la factura',
            ),
            'Description' => 'Con la ventana, el cliente paga sin salir de WHMCS por transferencia simplificada, LigoPay o pago por QR. Khipu se abre en la misma pestaña para la transferencia normal o si el navegador del cliente bloquea las cookies de terceros (Safari y Firefox lo hacen por omisión), y puede hacerlo si su banco no tiene transferencia simplificada.',
        ),
    );

    $params = khipu_settings_page_params();
    if (null === $params) {
        return $config;
    }

    $notes = array_filter(array(khipu_wallet_note($params)), 'strlen');
    $methods = khipu_account_methods($params);
    if (false === $methods) {
        $notes[] = Gateway::html('No se pudo consultar a Khipu los medios de pago de tu cuenta: vuelve a abrir esta página para elegir qué botones de pago mostrar.');
    }
    if ($notes) {
        $config['UsageNotes'] = array('Type' => 'System', 'Value' => implode('<br>', $notes));
    }

    return array_merge($config, Methods::configFields(is_array($methods) ? $methods : null, $params));
}

/**
 * Saved gateway parameters, only on the gateway settings page: that is the
 * only page that asks Khipu, so a slow answer delays no other page that loads
 * this configuration.
 *
 * @return array|null
 */
function khipu_settings_page_params()
{
    static $loading = false;

    $script = isset($_SERVER['SCRIPT_NAME']) ? basename((string) $_SERVER['SCRIPT_NAME']) : '';
    if ($loading || !defined('ADMINAREA') || 'configgateways.php' !== $script) {
        return null;
    }

    // getGatewayVariables() can load this configuration again.
    $loading = true;
    try {
        if (!function_exists('getGatewayVariables')) {
            require_once ROOTDIR . '/includes/gatewayfunctions.php';
        }

        return getGatewayVariables(Gateway::MODULE);
    } finally {
        $loading = false;
    }
}

/**
 * The account's payment methods, for one yesno field per method on the settings page.
 *
 * @return array|null|false the list; null without credentials; false when Khipu did not answer
 */
function khipu_account_methods(array $params)
{
    $apiKey = Gateway::param(isset($params['api_key']) ? $params['api_key'] : '');
    $receiverId = Gateway::param(isset($params['receiver_id']) ? $params['receiver_id'] : '');
    if ('' === $apiKey || '' === $receiverId) {
        return null;
    }

    // WHMCS may build this configuration more than once per page: Khipu is asked once.
    static $answers = array();
    $key = $apiKey . '|' . $receiverId;
    if (!array_key_exists($key, $answers)) {
        $methods = Client::withTimeouts($apiKey, Client::DISPLAY_TIMEOUTS)->getPaymentMethods($receiverId);
        $answers[$key] = (null === $methods) ? false : $methods;
    }

    return $answers[$key];
}

/**
 * Refund wallet balance shown on top of the gateway settings.
 *
 * @return string HTML
 */
function khipu_wallet_note(array $params)
{
    $apiKey = Gateway::param(isset($params['api_key']) ? $params['api_key'] : '');
    if ('' === $apiKey) {
        return '';
    }

    // Asked once per page, like khipu_account_methods().
    static $notes = array();
    if (!array_key_exists($apiKey, $notes)) {
        $notes[$apiKey] = Gateway::html(RefundRules::walletBalanceText(Client::withTimeouts($apiKey, Client::DISPLAY_TIMEOUTS)->getWalletBalance()));
    }

    return $notes[$apiKey];
}

/**
 * Pay buttons on the invoice: one signed form per ticked method that can pay
 * the amount, or the single Khipu button. Makes no network call: WHMCS renders
 * this on every invoice view.
 */
function khipu_link($params)
{
    if (!Gateway::isConfigured($params)) {
        return '<p>' . Gateway::html('El pago con Khipu no está disponible en este momento.') . '</p>';
    }

    // Trimmed like everywhere else, or the redirect would reject every link.
    $form = PayLink::encode($params['invoiceid'], Gateway::param($params['secret']), time());

    if (null === $form) {
        return '';
    }

    return PayButton::html($params, $form);
}

/**
 * Refund through the Khipu refund wallet. See KhipuWhmcs\RefundProcessor.
 */
function khipu_refund($params)
{
    $apiKey = Gateway::param(isset($params['api_key']) ? $params['api_key'] : '');

    if ('' === $apiKey) {
        return array(
            'status' => 'error',
            'rawdata' => array('resultado' => 'Falta la API Key en la configuración de Khipu. No se envió nada a Khipu.'),
            'transid' => '',
        );
    }

    if (!khipu_refund_lock(Gateway::param($params['transid']))) {
        return array(
            'status' => 'error',
            'rawdata' => array(
                'resultado' => 'Ya hay una reversa de este pago en curso. No se envió nada a Khipu: espera a que termine y revisa la transacción antes de reintentar.',
                'payment_id' => Gateway::param($params['transid']),
            ),
            'transid' => '',
        );
    }

    $amount = $params['amount'];
    $currency = Gateway::param($params['currency']);
    $alreadyRefunded = 0;
    $invoiceCurrency = Gateway::param(isset($params['basecurrency']) ? $params['basecurrency'] : '');
    $converted = '' !== Gateway::param(isset($params['convertto']) ? $params['convertto'] : '')
        && '' !== $invoiceCurrency && strtoupper($invoiceCurrency) !== strtoupper($currency);
    $unconverted = null;

    try {
        $original = Capsule::table('tblaccounts')
            ->where('gateway', Gateway::MODULE)
            ->where('transid', Gateway::param($params['transid']))
            ->where('amountin', '>', 0)
            ->orderBy('id')
            ->first();

        // Earlier refunds of this transaction, for the cumulative rounding in RefundRules.
        if ($original) {
            $alreadyRefunded = (float) Capsule::table('tblaccounts')->where('refundid', $original->id)->sum('amountout');
        }

        if ($converted) {
            $unconverted = RefundRules::unconvert(
                $amount,
                Capsule::table('tblcurrencies')->where('code', $currency)->value('rate'),
                Capsule::table('tblcurrencies')->where('code', $invoiceCurrency)->value('rate'),
                $original ? (float) $original->amountin - $alreadyRefunded : null
            );
        }
    } catch (Exception $e) {
        // Without conversion this only costs the cumulative rounding; with it, see below.
    }

    if ($converted) {
        // WHMCS's amount is at today's rate: sent as is, the refund would not
        // match the share of the original charge that WHMCS records.
        if (null === $unconverted) {
            return array(
                'status' => 'error',
                'rawdata' => array(
                    'resultado' => 'No se pudo llevar el monto a la moneda de la factura (tipo de cambio de WHMCS no disponible). No se envió nada a Khipu.',
                    'payment_id' => Gateway::param($params['transid']),
                ),
                'transid' => '',
            );
        }

        $amount = $unconverted;
        $currency = $invoiceCurrency;
    }

    $processor = new RefundProcessor(Client::withTimeouts($apiKey, Client::BACKEND_TIMEOUTS));

    return $processor->refund($params['transid'], $amount, $currency, $alreadyRefunded);
}

/**
 * Claims the refund of a payment for this request, without waiting.
 *
 * Two refunds of one payment at once (a double click is enough) would both
 * read the same earlier refunds, and refunds are not idempotent. The lock is
 * held until the request ends, after WHMCS has written its refund row, so the
 * next refund sees this one. Waiting instead would just run a double click twice.
 *
 * @param string $paymentId
 *
 * @return bool false if another refund of this payment is in progress or the
 *              lock could not be taken
 */
function khipu_refund_lock($paymentId)
{
    $name = 'khipu_whmcs_refund_' . md5((string) $paymentId);

    try {
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 0) AS l', array($name));
    } catch (Exception $e) {
        return false;
    }

    if (!$row || 1 !== (int) $row->l) {
        return false;
    }

    register_shutdown_function(function () use ($name) {
        try {
            Capsule::connection()->select('SELECT RELEASE_LOCK(?)', array($name));
        } catch (Exception $e) {
            // The connection is gone and took the lock with it.
        }
    });

    return true;
}

/**
 * Refund wallet balance, shown in Billing > Transactions List (WHMCS 8.2+).
 *
 * Empty when the wallet is not enabled or Khipu does not answer: that page
 * must render either way.
 */
function khipu_account_balance(array $params = array()): BalanceCollection
{
    $balances = array();
    $apiKey = Gateway::param(isset($params['api_key']) ? $params['api_key'] : '');

    if ('' !== $apiKey) {
        $result = Client::withTimeouts($apiKey, Client::DISPLAY_TIMEOUTS)->getWalletBalance();

        if ($result['ok']) {
            $balances[] = Balance::factory((float) $result['data']['balance'], strtoupper((string) $result['data']['currency']));
        }
    }

    return BalanceCollection::factoryFromItems(...$balances);
}
