<?php

namespace KhipuWhmcs;

/**
 * Khipu payment methods: which ones get a pay button, their labels and URLs,
 * the settings that turn them on, and the amount rules in soles.
 *
 * Knows nothing about WHMCS beyond the shape of a gateway setting: it takes
 * Client::getPaymentMethods() lists and gateway parameters, and returns plain data.
 */
class Methods
{
    const REGULAR = 'REGULAR_TRANSFER';
    const SIMPLIFIED = 'SIMPLIFIED_TRANSFER';
    const LIGOPAY = 'LIGOPAY';
    const NAVE = 'NAVE';

    /** Gateway setting that turns a method's button on: method_<ID>, 'on' when ticked. */
    const SETTING_PREFIX = 'method_';

    /**
     * LigoPay up to 500 PEN inclusive, regular transfer only above 500 PEN.
     *
     * LigoPay: a fixed Ligo limit on every QR; a payment above it created with
     * `mandatory_payment_method: LIGOPAY` has no way to be paid.
     *
     * Regular transfer: Khipu does not offer it at or under the cut, whether or
     * not the account has LigoPay; with LigoPay, its page would open LigoPay
     * for a regular-transfer button.
     *
     * MethodsTest requires the two lines to cover every amount exactly once.
     */
    const LIGOPAY_MAX_PEN = 500, LIGOPAY_MAX_PEN_INCLUSIVE = true;
    const REGULAR_MIN_PEN = 500, REGULAR_MIN_PEN_INCLUSIVE = false;

    /**
     * Methods with a pay button, in display order: simplified first, regular last.
     *
     * @var array
     */
    private static $labels = array(
        'SIMPLIFIED_TRANSFER' => 'Transferencia simplificada',
        'LIGOPAY' => 'LigoPay',
        'NAVE' => 'Pago por QR',
        'REGULAR_TRANSFER' => 'Transferencia normal',
    );

    /**
     * Methods an account can have that cannot pay an invoice: never offered.
     *
     * @var array
     */
    private static $excluded = array('DIRECT_DEBIT');

    /**
     * Methods that open in Khipu's web client (kws.js) in modal mode. Regular
     * transfer is not available there: it always redirects.
     *
     * @var array
     */
    private static $khipuWeb = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE');

    /**
     * Methods whose payment is created without `mandatory_payment_method`. With
     * it, a Peru payment of 500 PEN or less of regular transfer is left with no
     * methods at all; without it, it goes on from `transfer_url`.
     *
     * @var array
     */
    private static $withoutMandatory = array('REGULAR_TRANSFER');

    /**
     * Key of POST /v3/payments' answer holding each method's own URL.
     *
     * @var array
     */
    private static $urlKeys = array(
        'SIMPLIFIED_TRANSFER' => 'simplified_transfer_url',
        'LIGOPAY' => 'ligopay_url',
        'NAVE' => 'nave_url',
        'REGULAR_TRANSFER' => 'transfer_url',
    );

    /**
     * @param mixed $methodId
     *
     * @return bool whether the method gets a pay button
     */
    public static function hasButton($methodId)
    {
        return is_string($methodId) && isset(self::$labels[$methodId]);
    }

    /**
     * Visible name of a method. An unknown id reads as itself ("SOME_METHOD" -> "Some method").
     *
     * @param string $methodId
     *
     * @return string
     */
    public static function label($methodId)
    {
        $methodId = (string) $methodId;
        if (isset(self::$labels[$methodId])) {
            return self::$labels[$methodId];
        }

        return ucfirst(strtolower(str_replace('_', ' ', $methodId)));
    }

    /**
     * Unique ids of the account, without the excluded ones, simplified first,
     * regular last and the rest in Khipu's order. Unknown ids are kept.
     *
     * @param array|null $methods Client::getPaymentMethods() list
     *
     * @return array
     */
    public static function accountMethodIds($methods)
    {
        $ids = array();
        if (!is_array($methods)) {
            return $ids;
        }
        foreach ($methods as $method) {
            if (!is_array($method) || !isset($method['id']) || !is_scalar($method['id'])) {
                continue;
            }
            $id = (string) $method['id'];
            if ('' === $id || in_array($id, self::$excluded, true) || in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
        }

        return self::sortForDisplay($ids);
    }

    /**
     * @param array $ids
     *
     * @return array the same ids, simplified first and regular last; the rest keep their order
     */
    private static function sortForDisplay(array $ids)
    {
        $first = array();
        $middle = array();
        $last = array();
        foreach ($ids as $id) {
            if (self::SIMPLIFIED === $id) {
                $first[] = $id;
            } elseif (self::REGULAR === $id) {
                $last[] = $id;
            } else {
                $middle[] = $id;
            }
        }

        return array_merge($first, $middle, $last);
    }

    /**
     * @param string $methodId
     *
     * @return string name of the gateway setting that turns the method's button on
     */
    public static function settingName($methodId)
    {
        return self::SETTING_PREFIX . $methodId;
    }

    /**
     * One yesno field per account method with a button, for the gateway
     * settings page. A method the account gains later shows up unticked: it is
     * only offered once the merchant ticks it and saves.
     *
     * A ticked method keeps its field even when it is not in the list: the
     * invoice cannot ask Khipu, so the merchant has to untick a method the
     * account lost, and a save while Khipu does not answer must not drop it.
     *
     * @param array|null $methods Client::getPaymentMethods() list; null when Khipu did not answer
     * @param array      $params  gateway parameters, for the ticked methods
     *
     * @return array WHMCS configuration fields, keyed by setting name
     */
    public static function configFields($methods, array $params = array())
    {
        $notes = array(
            // A payer whose bank has no simplified transfer then has a button of their own.
            'SIMPLIFIED_TRANSFER' => ' Marca también ' . self::label(self::REGULAR) . ' para el cliente cuyo banco no tiene transferencia simplificada.',
            'LIGOPAY' => ' En soles, solo hasta S/ ' . self::formatPen(self::LIGOPAY_MAX_PEN) . '.',
            'REGULAR_TRANSFER' => ' En soles, solo sobre S/ ' . self::formatPen(self::REGULAR_MIN_PEN) . '.',
        );
        $accountIds = self::accountMethodIds($methods);
        $ids = array_merge($accountIds, array_diff(self::enabledMethodIds($params), $accountIds));

        $fields = array();
        foreach ($ids as $id) {
            if (!self::hasButton($id)) {
                continue;
            }
            $description = 'Muestra en la factura un botón para pagar con ' . self::label($id) . '.'
                . (isset($notes[$id]) ? $notes[$id] : '');
            if (is_array($methods) && !in_array($id, $accountIds, true)) {
                $description = 'Tu cuenta Khipu ya no tiene este medio: desmárcalo para quitar su botón de las facturas.';
            }
            $fields[self::settingName($id)] = array(
                'FriendlyName' => 'Medio: ' . self::label($id),
                'Type' => 'yesno',
                'Description' => $description,
            );
        }

        return $fields;
    }

    /**
     * Methods whose button the merchant turned on, in display order. Empty
     * means the invoice keeps the single button of earlier versions.
     *
     * @param array $params gateway parameters
     *
     * @return array
     */
    public static function enabledMethodIds(array $params)
    {
        $enabled = array();
        foreach (array_keys(self::$labels) as $id) {
            $name = self::settingName($id);
            if (isset($params[$name]) && 'on' === Gateway::param($params[$name])) {
                $enabled[] = $id;
            }
        }

        return $enabled;
    }

    /**
     * @param mixed $methodId
     *
     * @return bool whether the method opens in Khipu's web client in modal mode
     */
    public static function opensInKhipuWeb($methodId)
    {
        return is_string($methodId) && in_array($methodId, self::$khipuWeb, true);
    }

    /**
     * @param mixed $methodId
     *
     * @return string|null key of POST /v3/payments' answer with the method's own URL; null without a button
     */
    public static function urlKey($methodId)
    {
        return self::hasButton($methodId) ? self::$urlKeys[$methodId] : null;
    }

    /**
     * Value of `mandatory_payment_method` for a payment of this method, so Khipu
     * offers only that one. The only place that decides it.
     *
     * @param mixed $methodId
     *
     * @return string|null null without a button or for a method in $withoutMandatory
     */
    public static function mandatoryPaymentMethod($methodId)
    {
        if (!self::hasButton($methodId)) {
            return null;
        }

        return in_array($methodId, self::$withoutMandatory, true) ? null : $methodId;
    }

    /**
     * Whether the method can pay this amount. Only soles have rules (see
     * LIGOPAY_MAX_PEN and REGULAR_MIN_PEN): they are given in soles and no
     * conversion is made up for other currencies.
     *
     * @param string           $methodId
     * @param float|int|string $amount   what Khipu is asked to charge
     * @param string           $currency currency Khipu charges in
     *
     * @return bool
     */
    public static function acceptsAmount($methodId, $amount, $currency)
    {
        if ('PEN' !== strtoupper((string) $currency)) {
            return true;
        }
        $amount = (float) $amount;
        if (self::LIGOPAY === $methodId) {
            return self::LIGOPAY_MAX_PEN_INCLUSIVE ? $amount <= self::LIGOPAY_MAX_PEN : $amount < self::LIGOPAY_MAX_PEN;
        }
        if (self::REGULAR === $methodId) {
            return self::REGULAR_MIN_PEN_INCLUSIVE ? $amount >= self::REGULAR_MIN_PEN : $amount > self::REGULAR_MIN_PEN;
        }

        return true;
    }

    /**
     * @param array            $methodIds
     * @param float|int|string $amount
     * @param string           $currency
     *
     * @return array the methods that can pay this amount, in the same order
     */
    public static function payableMethodIds(array $methodIds, $amount, $currency)
    {
        $payable = array();
        foreach ($methodIds as $id) {
            if (self::acceptsAmount($id, $amount, $currency)) {
                $payable[] = $id;
            }
        }

        return $payable;
    }

    /**
     * Message for a payer who reaches a method with an amount outside its range
     * (an invoice whose balance changed after the page rendered). Built from the
     * same constants as acceptsAmount().
     *
     * @param mixed $methodId
     *
     * @return string|null null for a method without an amount range
     */
    public static function amountOutOfRangeMessage($methodId)
    {
        if (self::LIGOPAY === $methodId) {
            return sprintf(
                'LigoPay solo acepta pagos %s S/ %s. Para el total de tu factura, elige otro medio de pago.',
                self::LIGOPAY_MAX_PEN_INCLUSIVE ? 'de hasta' : 'de menos de',
                self::formatPen(self::LIGOPAY_MAX_PEN)
            );
        }
        if (self::REGULAR === $methodId) {
            return sprintf(
                'La transferencia normal solo está disponible para pagos %s S/ %s. Para el total de tu factura, elige otro medio de pago.',
                self::REGULAR_MIN_PEN_INCLUSIVE ? 'desde' : 'de más de',
                self::formatPen(self::REGULAR_MIN_PEN)
            );
        }

        return null;
    }

    /**
     * @param float|int $amount
     *
     * @return string soles with a decimal comma: 500 -> "500,00"
     */
    private static function formatPen($amount)
    {
        return number_format((float) $amount, 2, ',', '.');
    }
}
