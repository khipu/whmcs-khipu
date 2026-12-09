<?php

use KhipuWhmcs\Methods;
use KhipuWhmcs\PayButton;
use KhipuWhmcs\Version;
use PHPUnit\Framework\TestCase;

class PayButtonTest extends TestCase
{
    const FIELDS = array('invoice_id' => '42', 'exp' => '1760007200', 'sig' => 'abc123');

    private static function params(array $override = array())
    {
        return array_merge(array('systemurl' => 'https://billing.example.com/', 'langpaynow' => 'Pagar ahora'), $override);
    }

    public function testRedirectModeIsThePlainSignedForm()
    {
        $this->assertSame(
            '<form method="post" action="https://billing.example.com/modules/gateways/callback/khipu_redirect.php">'
            . '<input type="hidden" name="invoice_id" value="42">'
            . '<input type="hidden" name="exp" value="1760007200">'
            . '<input type="hidden" name="sig" value="abc123">'
            . '<input type="image" src="https://s3.amazonaws.com/static.khipu.com/buttons/2015/150x50-transparent.png" alt="Pagar ahora">'
            . '</form>',
            PayButton::html(self::params(array('payment_mode' => PayButton::REDIRECT)), self::FIELDS)
        );
    }

    public function testInstallsWithoutTheSettingKeepRedirecting()
    {
        // Upgraded installs have no payment_mode until the settings are saved again.
        $this->assertSame(
            PayButton::html(self::params(array('payment_mode' => PayButton::REDIRECT)), self::FIELDS),
            PayButton::html(self::params(), self::FIELDS)
        );
    }

    /**
     * @dataProvider notModal
     */
    public function testAnythingButModalRedirects($mode)
    {
        $html = PayButton::html(self::params(array('payment_mode' => $mode)), self::FIELDS);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('data-khipu-modal', $html);
    }

    public function notModal()
    {
        return array(
            'empty' => array(''),
            'unknown' => array('iframe'),
            'array' => array(array('modal')),
        );
    }

    public function testModalModeMarksTheFormAndLoadsTheModalScript()
    {
        $html = PayButton::html(self::params(array('payment_mode' => ' modal ')), self::FIELDS);

        $this->assertStringStartsWith(
            '<form method="post" action="https://billing.example.com/modules/gateways/callback/khipu_redirect.php" data-khipu-modal>',
            $html
        );
        $this->assertStringContainsString('<input type="hidden" name="sig" value="abc123">', $html);
        $this->assertStringEndsWith(
            '</form><script src="https://billing.example.com/modules/gateways/khipu/modal.js?v=' . Version::PLUGIN . '" defer></script>',
            $html
        );
    }

    public function testLabelFallsBackToKhipusOwn()
    {
        $html = PayButton::html(array('systemurl' => 'https://billing.example.com/'), self::FIELDS);

        $this->assertStringContainsString('alt="Pagar con Khipu"', $html);
    }

    public function testEverythingRenderedIsEscaped()
    {
        $html = PayButton::html(
            array('systemurl' => 'https://billing.example.com/"x', 'langpaynow' => '"><script>', 'payment_mode' => PayButton::MODAL),
            array('sig' => '"><b>')
        );

        $this->assertStringNotContainsString('"x', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('value="&quot;&gt;&lt;b&gt;"', $html);
        $this->assertStringContainsString('alt="&quot;&gt;&lt;script&gt;"', $html);
    }

    const ACTION = '<form method="post" action="https://billing.example.com/modules/gateways/callback/khipu_redirect.php"';

    private static function methodForm($methodId, $label, $modal = false)
    {
        return self::ACTION . ($modal ? ' data-khipu-modal' : '') . '>'
            . '<input type="hidden" name="invoice_id" value="42">'
            . '<input type="hidden" name="exp" value="1760007200">'
            . '<input type="hidden" name="sig" value="abc123">'
            . '<input type="hidden" name="method" value="' . $methodId . '">'
            . '<button type="submit" class="btn btn-primary">' . $label . '</button>'
            . '</form>';
    }

    private static function ticked(array $methodIds, $amount, $currency, array $override = array())
    {
        $params = array('amount' => $amount, 'currency' => $currency);
        foreach ($methodIds as $id) {
            $params[Methods::settingName($id)] = 'on';
        }

        return self::params(array_merge($params, $override));
    }

    public function testEachTickedMethodGetsItsOwnSignedForm()
    {
        $this->assertSame(
            self::methodForm('SIMPLIFIED_TRANSFER', 'Transferencia simplificada')
            . self::methodForm('LIGOPAY', 'LigoPay')
            . '<script>window.noAutoSubmit = true;</script>',
            PayButton::html(self::ticked(array('LIGOPAY', 'SIMPLIFIED_TRANSFER'), '300.00', 'PEN'), self::FIELDS)
        );
    }

    public function testUntickedMethodsKeepTheSingleKhipuButton()
    {
        $this->assertSame(
            PayButton::html(self::params(), self::FIELDS),
            PayButton::html(self::params(array('method_LIGOPAY' => '', 'amount' => '300.00', 'currency' => 'PEN')), self::FIELDS)
        );
    }

    public function testAboveTheCutLigoPayGivesWayToRegularTransfer()
    {
        $html = PayButton::html(self::ticked(array('LIGOPAY', 'REGULAR_TRANSFER'), '900.00', 'PEN'), self::FIELDS);

        // A single form: WHMCS may auto-submit it on the order-complete page.
        $this->assertSame(self::methodForm('REGULAR_TRANSFER', 'Transferencia normal'), $html);
    }

    public function testAtTheCutOnlyLigoPayIsOffered()
    {
        $html = PayButton::html(self::ticked(array('LIGOPAY', 'REGULAR_TRANSFER'), '500.00', 'PEN'), self::FIELDS);

        $this->assertSame(self::methodForm('LIGOPAY', 'LigoPay'), $html);
    }

    public function testTheCutUsesTheAmountRoundedLikeThePayment()
    {
        // 500.004 is charged as 500.00, which LigoPay still takes.
        $html = PayButton::html(self::ticked(array('LIGOPAY', 'REGULAR_TRANSFER'), '500.004', 'PEN'), self::FIELDS);

        $this->assertSame(self::methodForm('LIGOPAY', 'LigoPay'), $html);
    }

    public function testOtherCurrenciesOfferEveryTickedMethod()
    {
        $html = PayButton::html(self::ticked(array('NAVE', 'LIGOPAY', 'REGULAR_TRANSFER'), '90000.00', 'ARS'), self::FIELDS);

        $this->assertSame(
            self::methodForm('LIGOPAY', 'LigoPay')
            . self::methodForm('NAVE', 'Pago por QR')
            . self::methodForm('REGULAR_TRANSFER', 'Transferencia normal')
            . '<script>window.noAutoSubmit = true;</script>',
            $html
        );
    }

    public function testNoMethodForTheAmountShowsAMessageAndNoForm()
    {
        $html = PayButton::html(self::ticked(array('LIGOPAY'), '900.00', 'PEN', array('payment_mode' => PayButton::MODAL)), self::FIELDS);

        $this->assertSame('<p>El pago con Khipu no está disponible para el monto de esta factura. Elige otro medio de pago.</p>', $html);
    }

    public function testModalModeMarksEveryMethodFormAndLoadsTheScriptOnce()
    {
        $html = PayButton::html(
            self::ticked(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), '900.00', 'PEN', array('payment_mode' => PayButton::MODAL)),
            self::FIELDS
        );

        $this->assertSame(
            self::methodForm('SIMPLIFIED_TRANSFER', 'Transferencia simplificada', true)
            . self::methodForm('REGULAR_TRANSFER', 'Transferencia normal', true)
            . '<script>window.noAutoSubmit = true;</script>'
            . '<script src="https://billing.example.com/modules/gateways/khipu/modal.js?v=' . Version::PLUGIN . '" defer></script>',
            $html
        );
    }
}
