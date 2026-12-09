<?php

use KhipuWhmcs\Methods;
use PHPUnit\Framework\TestCase;

class MethodsTest extends TestCase
{
    private static function account(array $ids)
    {
        return array_map(function ($id) {
            return array('id' => $id, 'name' => $id);
        }, $ids);
    }

    public function testLabelOfEachMethodWithAButton()
    {
        $this->assertSame('Transferencia normal', Methods::label('REGULAR_TRANSFER'));
        $this->assertSame('Transferencia simplificada', Methods::label('SIMPLIFIED_TRANSFER'));
        $this->assertSame('LigoPay', Methods::label('LIGOPAY'));
        $this->assertSame('Pago por QR', Methods::label('NAVE'));
    }

    public function testUnknownIdReadsAsItself()
    {
        $this->assertSame('Some method', Methods::label('SOME_METHOD'));
    }

    public function testOnlyTheFourKnownMethodsHaveAButton()
    {
        foreach (array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE') as $id) {
            $this->assertTrue(Methods::hasButton($id), $id);
        }
        $this->assertFalse(Methods::hasButton('DIRECT_DEBIT'));
        $this->assertFalse(Methods::hasButton('ligopay'));
        $this->assertFalse(Methods::hasButton(array('LIGOPAY')));
        $this->assertFalse(Methods::hasButton(null));
    }

    public function testAccountIdsAreUniqueSortedAndKeepUnknownOnes()
    {
        $methods = self::account(array('REGULAR_TRANSFER', 'LIGOPAY', 'OTHER', 'LIGOPAY', 'SIMPLIFIED_TRANSFER'));

        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'OTHER', 'REGULAR_TRANSFER'),
            Methods::accountMethodIds($methods)
        );
    }

    public function testDirectDebitIsNeverAnAccountMethod()
    {
        $this->assertSame(array('NAVE'), Methods::accountMethodIds(self::account(array('DIRECT_DEBIT', 'NAVE'))));
    }

    public function testMalformedEntriesAreIgnored()
    {
        $methods = array('x', array('name' => 'no id'), array('id' => ''), array('id' => array('a')), array('id' => 'LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), Methods::accountMethodIds($methods));
        $this->assertSame(array(), Methods::accountMethodIds(null));
        $this->assertSame(array(), Methods::accountMethodIds(array()));
    }

    public function testConfigFieldsAreOneYesnoPerAccountMethodWithAButton()
    {
        $fields = Methods::configFields(self::account(array('REGULAR_TRANSFER', 'OTHER', 'LIGOPAY', 'DIRECT_DEBIT')));

        $this->assertSame(array('method_LIGOPAY', 'method_REGULAR_TRANSFER'), array_keys($fields));
        $this->assertSame('yesno', $fields['method_LIGOPAY']['Type']);
        $this->assertSame('Medio: LigoPay', $fields['method_LIGOPAY']['FriendlyName']);
        $this->assertStringContainsString('hasta S/ 500,00', $fields['method_LIGOPAY']['Description']);
        $this->assertStringContainsString('sobre S/ 500,00', $fields['method_REGULAR_TRANSFER']['Description']);
    }

    public function testTheSimplifiedFieldAsksForRegularTransferToo()
    {
        $fields = Methods::configFields(self::account(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER')));

        $this->assertStringContainsString(
            'Marca también Transferencia normal para el cliente cuyo banco no tiene transferencia simplificada.',
            $fields['method_SIMPLIFIED_TRANSFER']['Description']
        );
    }

    public function testNoConfigFieldsWithoutAnAccountList()
    {
        // Khipu did not answer: the settings page shows no method fields.
        $this->assertSame(array(), Methods::configFields(null));
    }

    public function testATickedMethodTheAccountLostKeepsItsFieldWithAWarning()
    {
        // The invoice cannot ask Khipu: the merchant has to untick it here.
        $fields = Methods::configFields(self::account(array('SIMPLIFIED_TRANSFER')), array('method_LIGOPAY' => 'on', 'method_NAVE' => ''));

        $this->assertSame(array('method_SIMPLIFIED_TRANSFER', 'method_LIGOPAY'), array_keys($fields));
        $this->assertStringContainsString('ya no tiene este medio', $fields['method_LIGOPAY']['Description']);
        $this->assertStringNotContainsString('ya no tiene', $fields['method_SIMPLIFIED_TRANSFER']['Description']);
    }

    public function testWithoutAnAccountListTickedMethodsKeepTheirFields()
    {
        // A save while Khipu does not answer must not drop what the merchant ticked.
        $fields = Methods::configFields(null, array('method_REGULAR_TRANSFER' => 'on', 'method_NAVE' => 'on', 'method_LIGOPAY' => ''));

        $this->assertSame(array('method_NAVE', 'method_REGULAR_TRANSFER'), array_keys($fields));
        $this->assertStringNotContainsString('ya no tiene', $fields['method_NAVE']['Description']);
    }

    public function testEnabledMethodsAreTheTickedOnesInDisplayOrder()
    {
        $params = array(
            'method_REGULAR_TRANSFER' => 'on',
            'method_NAVE' => '',
            'method_LIGOPAY' => 'on',
            'method_SIMPLIFIED_TRANSFER' => 'on',
            'method_OTHER' => 'on',
        );

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'), Methods::enabledMethodIds($params));
    }

    public function testNoTickedMethodMeansNoneEnabled()
    {
        // Installs from before the setting, or with every box unticked: the single button stays.
        $this->assertSame(array(), Methods::enabledMethodIds(array('api_key' => 'KEY')));
        $this->assertSame(array(), Methods::enabledMethodIds(array('method_LIGOPAY' => array('on'))));
    }

    public function testSimplifiedLigoPayAndNaveOpenInKhipuWeb()
    {
        $this->assertTrue(Methods::opensInKhipuWeb('SIMPLIFIED_TRANSFER'));
        $this->assertTrue(Methods::opensInKhipuWeb('LIGOPAY'));
        $this->assertTrue(Methods::opensInKhipuWeb('NAVE'));
    }

    public function testRegularTransferAndUnknownValuesNeverOpenInKhipuWeb()
    {
        $this->assertFalse(Methods::opensInKhipuWeb('REGULAR_TRANSFER'));
        $this->assertFalse(Methods::opensInKhipuWeb('ligopay'));
        $this->assertFalse(Methods::opensInKhipuWeb(null));
        $this->assertFalse(Methods::opensInKhipuWeb(array('LIGOPAY')));
    }

    public function testEachMethodHasItsOwnUrlKey()
    {
        $this->assertSame('transfer_url', Methods::urlKey('REGULAR_TRANSFER'));
        $this->assertSame('simplified_transfer_url', Methods::urlKey('SIMPLIFIED_TRANSFER'));
        $this->assertSame('ligopay_url', Methods::urlKey('LIGOPAY'));
        $this->assertSame('nave_url', Methods::urlKey('NAVE'));
        $this->assertNull(Methods::urlKey('OTHER'));
        $this->assertNull(Methods::urlKey(array('LIGOPAY')));
    }

    public function testMandatoryMethodIsTheButtonsOwnExceptRegularTransfer()
    {
        $this->assertSame('SIMPLIFIED_TRANSFER', Methods::mandatoryPaymentMethod('SIMPLIFIED_TRANSFER'));
        $this->assertSame('LIGOPAY', Methods::mandatoryPaymentMethod('LIGOPAY'));
        $this->assertSame('NAVE', Methods::mandatoryPaymentMethod('NAVE'));
        $this->assertNull(Methods::mandatoryPaymentMethod('REGULAR_TRANSFER'));
        $this->assertNull(Methods::mandatoryPaymentMethod('OTHER'));
        $this->assertNull(Methods::mandatoryPaymentMethod(array('LIGOPAY', 'REGULAR_TRANSFER')));
    }

    public function testLigoPayCapIs500Soles()
    {
        $this->assertSame(500, Methods::LIGOPAY_MAX_PEN);
        $this->assertTrue(Methods::LIGOPAY_MAX_PEN_INCLUSIVE);
        $this->assertSame(500, Methods::REGULAR_MIN_PEN);
        $this->assertFalse(Methods::REGULAR_MIN_PEN_INCLUSIVE);
    }

    public function testLigoPayIsAcceptedUpToItsCapInclusive()
    {
        $this->assertTrue(Methods::acceptsAmount('LIGOPAY', 1, 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('LIGOPAY', 499.99, 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('LIGOPAY', 500, 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('LIGOPAY', '500.00', 'PEN'));
    }

    public function testLigoPayIsRejectedAboveItsCap()
    {
        $this->assertFalse(Methods::acceptsAmount('LIGOPAY', 500.01, 'PEN'));
        $this->assertFalse(Methods::acceptsAmount('LIGOPAY', '501', 'PEN'));
        $this->assertFalse(Methods::acceptsAmount('LIGOPAY', '1200.50', 'pen'));
    }

    public function testRegularTransferIsAcceptedOnlyAboveTheCut()
    {
        $this->assertFalse(Methods::acceptsAmount('REGULAR_TRANSFER', 300, 'PEN'));
        $this->assertFalse(Methods::acceptsAmount('REGULAR_TRANSFER', '500.00', 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('REGULAR_TRANSFER', 500.01, 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('REGULAR_TRANSFER', '900', 'pen'));
    }

    public function testTheTwoRulesCoverEveryAmountExactlyOnce()
    {
        // No gap and no overlap at the cut: any amount pays with exactly one of the two.
        foreach (array(0.01, 1, 499.99, 500, '500.00', 500.001, 500.01, 501, 10000) as $amount) {
            $this->assertSame(
                1,
                (int) Methods::acceptsAmount('LIGOPAY', $amount, 'PEN') + (int) Methods::acceptsAmount('REGULAR_TRANSFER', $amount, 'PEN'),
                'amount ' . $amount
            );
        }
    }

    public function testAmountRulesOnlyApplyToLigoPayAndRegularInSoles()
    {
        $this->assertTrue(Methods::acceptsAmount('SIMPLIFIED_TRANSFER', 100000, 'PEN'));
        $this->assertTrue(Methods::acceptsAmount('NAVE', 100000, 'ARS'));
        $this->assertTrue(Methods::acceptsAmount('LIGOPAY', 100000, 'USD'));
        $this->assertTrue(Methods::acceptsAmount('REGULAR_TRANSFER', 1, 'CLP'));
    }

    public function testAboveTheCutLigoPayDropsAndTheRestStays()
    {
        $enabled = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER');

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), Methods::payableMethodIds($enabled, 900, 'PEN'));
        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'LIGOPAY'), Methods::payableMethodIds($enabled, 300, 'PEN'));
        $this->assertSame($enabled, Methods::payableMethodIds($enabled, 900, 'USD'));
        $this->assertSame(array(), Methods::payableMethodIds(array('LIGOPAY'), 900, 'PEN'));
    }

    public function testOutOfRangeMessagesFollowTheConstants()
    {
        $this->assertSame(
            'LigoPay solo acepta pagos de hasta S/ 500,00. Para el total de tu factura, elige otro medio de pago.',
            Methods::amountOutOfRangeMessage('LIGOPAY')
        );
        $this->assertSame(
            'La transferencia normal solo está disponible para pagos de más de S/ 500,00. Para el total de tu factura, elige otro medio de pago.',
            Methods::amountOutOfRangeMessage('REGULAR_TRANSFER')
        );
        $this->assertNull(Methods::amountOutOfRangeMessage('NAVE'));
    }
}
