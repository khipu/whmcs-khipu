<?php

namespace KhipuWhmcs;

/**
 * The invoice pay button: the signed form (see PayLink) posting to
 * callback/khipu_redirect.php.
 *
 * With methods ticked in the settings (see Methods), one form per method that
 * can pay the invoice amount, each posting its `method`; with none ticked, the
 * single Khipu button of earlier versions.
 *
 * In MODAL mode the forms also load khipu/modal.js, which opens Khipu over
 * the page instead of redirecting. Each form stays a working redirect form:
 * modal.js falls back to it whenever the modal cannot open.
 */
class PayButton
{
    const REDIRECT = 'redirect';
    const MODAL = 'modal';

    const ACTION = 'modules/gateways/callback/khipu_redirect.php';
    const SCRIPT = 'modules/gateways/khipu/modal.js';
    const IMAGE = 'https://s3.amazonaws.com/static.khipu.com/buttons/2015/150x50-transparent.png';

    /**
     * @param array $params gateway parameters: systemurl, langpaynow, payment_mode,
     *                      amount, currency and the method_* settings
     * @param array $fields signed form fields, from PayLink::encode()
     *
     * @return string
     */
    public static function html(array $params, array $fields)
    {
        $systemUrl = Gateway::systemUrl($params);
        // Installs from before the setting existed have no payment_mode: they keep redirecting.
        $modal = self::MODAL === Gateway::param(isset($params['payment_mode']) ? $params['payment_mode'] : '');
        $enabled = Methods::enabledMethodIds($params);

        if (!$enabled) {
            $html = self::form($systemUrl, $fields, $modal, '<input type="image" src="' . self::IMAGE . '"'
                . ' alt="' . Gateway::html(isset($params['langpaynow']) ? $params['langpaynow'] : 'Pagar con Khipu') . '">');
        } else {
            // The same amount and currency the payment is created with: converted when WHMCS converts.
            $currency = strtoupper(Gateway::param(isset($params['currency']) ? $params['currency'] : ''));
            $amount = Client::formatAmount(isset($params['amount']) ? $params['amount'] : 0, $currency);
            $payable = Methods::payableMethodIds($enabled, $amount, $currency);

            if (!$payable) {
                return '<p>' . Gateway::html('El pago con Khipu no está disponible para el monto de esta factura. Elige otro medio de pago.') . '</p>';
            }

            $html = '';
            foreach ($payable as $methodId) {
                $html .= self::form(
                    $systemUrl,
                    $fields + array('method' => $methodId),
                    $modal,
                    '<button type="submit" class="btn btn-primary">' . Gateway::html(Methods::label($methodId)) . '</button>'
                );
            }

            // WHMCS's order-complete page submits the first form after a few
            // seconds: with several methods, the payer has to pick one.
            if (count($payable) > 1) {
                $html .= '<script>window.noAutoSubmit = true;</script>';
            }
        }

        if ($modal) {
            $html .= '<script src="' . Gateway::html($systemUrl . self::SCRIPT . '?v=' . Version::PLUGIN) . '" defer></script>';
        }

        return $html;
    }

    /**
     * @param string $systemUrl
     * @param array  $fields
     * @param bool   $modal
     * @param string $button    HTML, already escaped
     *
     * @return string
     */
    private static function form($systemUrl, array $fields, $modal, $button)
    {
        $html = '<form method="post" action="' . Gateway::html($systemUrl . self::ACTION) . '"' . ($modal ? ' data-khipu-modal' : '') . '>';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . Gateway::html($name) . '" value="' . Gateway::html($value) . '">';
        }

        return $html . $button . '</form>';
    }
}
