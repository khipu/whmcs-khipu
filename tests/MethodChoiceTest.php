<?php

use KhipuWhmcs\MethodChoice;
use PHPUnit\Framework\TestCase;

class MethodChoiceTest extends TestCase
{
    const TICKED = array('method_LIGOPAY' => 'on', 'method_REGULAR_TRANSFER' => 'on', 'method_NAVE' => '');

    public function testWithoutTickedMethodsAFormWithoutMethodIsTheSingleButton()
    {
        $this->assertSame(
            array('action' => MethodChoice::LEGACY, 'method' => null, 'message' => ''),
            MethodChoice::resolve(null, array('api_key' => 'KEY'), '300.00', 'PEN')
        );
    }

    public function testWithTickedMethodsAFormWithoutMethodGoesBackToTheInvoice()
    {
        // Rendered before the merchant ticked methods: the invoice now shows one button per method.
        $this->assertSame(MethodChoice::INVOICE, MethodChoice::resolve(null, self::TICKED, '300.00', 'PEN')['action']);
    }

    public function testATickedMethodThatCanPayTheAmountIsUsed()
    {
        $this->assertSame(
            array('action' => MethodChoice::METHOD, 'method' => 'LIGOPAY', 'message' => ''),
            MethodChoice::resolve('LIGOPAY', self::TICKED, '500.00', 'PEN')
        );
        $this->assertSame('REGULAR_TRANSFER', MethodChoice::resolve(' REGULAR_TRANSFER ', self::TICKED, '500.01', 'PEN')['method']);
    }

    /**
     * @dataProvider notTicked
     */
    public function testAMethodThatIsNotTickedGoesBackToTheInvoice($posted)
    {
        $this->assertSame(
            array('action' => MethodChoice::INVOICE, 'method' => null, 'message' => ''),
            MethodChoice::resolve($posted, self::TICKED, '300.00', 'PEN')
        );
    }

    public function notTicked()
    {
        return array(
            'unticked' => array('NAVE'),
            'never offered' => array('SIMPLIFIED_TRANSFER'),
            'unknown' => array('DIRECT_DEBIT'),
            'other case' => array('ligopay'),
            'empty' => array(''),
            'array' => array(array('LIGOPAY')),
        );
    }

    public function testAMethodOutsideItsAmountRangeSaysWhy()
    {
        $this->assertSame(
            array(
                'action' => MethodChoice::OUT_OF_RANGE,
                'method' => 'LIGOPAY',
                'message' => 'LigoPay solo acepta pagos de hasta S/ 500,00. Para el total de tu factura, elige otro medio de pago.',
            ),
            MethodChoice::resolve('LIGOPAY', self::TICKED, '500.01', 'PEN')
        );
        $this->assertSame(MethodChoice::OUT_OF_RANGE, MethodChoice::resolve('REGULAR_TRANSFER', self::TICKED, '500.00', 'PEN')['action']);
    }

    public function testOtherCurrenciesHaveNoAmountRange()
    {
        $this->assertSame(MethodChoice::METHOD, MethodChoice::resolve('LIGOPAY', self::TICKED, '90000.00', 'ARS')['action']);
        $this->assertSame(MethodChoice::METHOD, MethodChoice::resolve('REGULAR_TRANSFER', self::TICKED, '1.00', 'USD')['action']);
    }

    public function testThePayerIsSentToTheMethodsOwnUrl()
    {
        $this->assertSame('payment_url', MethodChoice::urlKey(null));
        $this->assertSame('ligopay_url', MethodChoice::urlKey('LIGOPAY'));
        $this->assertSame('nave_url', MethodChoice::urlKey('NAVE'));
        $this->assertSame('simplified_transfer_url', MethodChoice::urlKey('SIMPLIFIED_TRANSFER'));
        $this->assertSame('transfer_url', MethodChoice::urlKey('REGULAR_TRANSFER'));
    }

    public function testRegularTransferNeverOpensInTheModal()
    {
        $this->assertTrue(MethodChoice::opensInModal(null));
        $this->assertTrue(MethodChoice::opensInModal('SIMPLIFIED_TRANSFER'));
        $this->assertTrue(MethodChoice::opensInModal('LIGOPAY'));
        $this->assertTrue(MethodChoice::opensInModal('NAVE'));
        $this->assertFalse(MethodChoice::opensInModal('REGULAR_TRANSFER'));
    }
}
