<?php

namespace KhipuWhmcs;

/**
 * What callback/khipu_redirect.php does with the `method` a pay form posts.
 *
 * The field is not signed: it is only trusted once it names a method the
 * merchant ticked and that can pay the amount being charged.
 */
class MethodChoice
{
    /** No method: the single Khipu button, a payment for any method at payment_url. */
    const LEGACY = 'legacy';
    /** A ticked method that can pay the amount. */
    const METHOD = 'method';
    /** A form rendered before the settings changed: the invoice renders the current buttons. */
    const INVOICE = 'invoice';
    /** A ticked method that cannot pay this amount (the balance changed since the page rendered). */
    const OUT_OF_RANGE = 'out_of_range';

    /**
     * @param mixed  $posted   the posted `method`
     * @param array  $params   gateway parameters, for the method_* settings
     * @param string $amount   what Khipu is asked to charge, as sent
     * @param string $currency currency Khipu charges in
     *
     * @return array array('action' => one of the constants, 'method' => string|null, 'message' => string)
     */
    public static function resolve($posted, array $params, $amount, $currency)
    {
        $enabled = Methods::enabledMethodIds($params);

        if (null === $posted) {
            return self::result($enabled ? self::INVOICE : self::LEGACY);
        }

        $method = is_string($posted) ? trim($posted) : '';
        if (!in_array($method, $enabled, true)) {
            return self::result(self::INVOICE);
        }

        if (!Methods::acceptsAmount($method, $amount, $currency)) {
            return self::result(self::OUT_OF_RANGE, $method, (string) Methods::amountOutOfRangeMessage($method));
        }

        return self::result(self::METHOD, $method);
    }

    /**
     * @param string|null $method null for the single Khipu button
     *
     * @return string key of POST /v3/payments' answer the payer is sent to
     */
    public static function urlKey($method)
    {
        return null === $method ? 'payment_url' : (string) Methods::urlKey($method);
    }

    /**
     * @param string|null $method null for the single Khipu button
     *
     * @return bool whether modal mode opens the payment over the page; regular transfer always goes to Khipu
     */
    public static function opensInModal($method)
    {
        return null === $method || Methods::opensInKhipuWeb($method);
    }

    /**
     * @param string      $action
     * @param string|null $method
     * @param string      $message
     *
     * @return array
     */
    private static function result($action, $method = null, $message = '')
    {
        return array('action' => $action, 'method' => $method, 'message' => $message);
    }
}
