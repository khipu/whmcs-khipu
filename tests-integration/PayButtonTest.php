<?php

use KhipuWhmcs\Methods;
use KhipuWhmcs\PayLink;
use KhipuWhmcs\PaymentCustom;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * The pay button and callbacks/khipu_redirect.php, creating real (unpaid)
 * payments in the demo account. The ones still pending are deleted after the class.
 */
class PayButtonTest extends TestCase
{
    const REDIRECT = 'modules/gateways/callback/khipu_redirect.php';

    public static function tearDownAfterClass(): void
    {
        Whmcs::deleteCreatedPayments();
    }

    private function requirePublicUrl()
    {
        if (!Whmcs::hasPublicUrl()) {
            $this->markTestSkipped('Khipu only creates payments for a public https notify_url: run through dev/integration-test.sh, which starts the tunnel.');
        }
    }

    public function testPaymentIsCreatedFromWhmcsDataAndSignedCustom()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '1000.50');

        $paymentId = Whmcs::createPayment($invoiceId);
        $payment = Whmcs::khipu()->getPayment($paymentId)['data'];

        // CLP has no cents: 1000.50 is charged 1001, and custom keeps the invoice amount.
        $this->assertSame('1001.0000', $payment['amount']);
        $this->assertSame('CLP', $payment['currency']);
        $this->assertSame((string) $invoiceId, $payment['transaction_id']);
        $this->assertSame(
            array('invoice_id' => (string) $invoiceId, 'invoice_amount' => 1000.5, 'invoice_currency' => 'CLP', 'amount' => 1001.0, 'currency' => 'CLP'),
            PaymentCustom::verify($payment['custom'], Whmcs::secret())
        );
        $this->assertNull(PaymentCustom::verify($payment['custom'], 'not-the-secret'));

        $base = rtrim(Whmcs::params()['systemurl'], '/') . '/';
        $this->assertSame($base . 'modules/gateways/callback/khipu.php', $payment['notify_url']);
        $this->assertSame('3.0', $payment['notify_api_version']);
        $this->assertSame($base . 'viewinvoice.php?id=' . $invoiceId . '&paymentsuccess=true', $payment['return_url']);
        $this->assertSame($base . 'viewinvoice.php?id=' . $invoiceId . '&paymentfailed=true', $payment['cancel_url']);
    }

    public function testFormWithAmountsOrUrlsOfItsOwnIsIgnored()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '2000');

        // 2.x created the payment from these fields; now only the signed id counts.
        $form = array_merge(Whmcs::payForm($invoiceId), array(
            'amount' => '1', 'currency' => 'USD', 'notify_url' => 'https://attacker.example/notify',
        ));
        $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, $form));
        $this->assertSame(303, $response['status']);

        $payment = Whmcs::khipu()->getPayment(substr($response['location'], -12))['data'];
        $this->assertSame('2000.0000', $payment['amount']);
        $this->assertSame('CLP', $payment['currency']);
        $this->assertStringNotContainsString('attacker', $payment['notify_url']);
    }

    public function testButtonSignedWithAnUntrimmedSecretStillWorks()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '1500');

        $form = Whmcs::payForm($invoiceId, array('secret' => '  ' . Whmcs::secret() . "\n"));
        $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, $form));

        $this->assertSame(303, $response['status']);
        $this->assertStringStartsWith('https://', $response['location']);
    }

    public function testTamperedFormIsRefused()
    {
        $form = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));
        $form['invoice_id'] = (string) ($form['invoice_id'] + 1);

        $response = Whmcs::request('POST', self::REDIRECT, $form);

        $this->assertSame(400, $response['status']);
    }

    public function testExpiredFormGoesBackToItsInvoice()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $form = PayLink::encode($invoiceId, Whmcs::secret(), time() - PayLink::TTL - 60);

        $response = Whmcs::request('POST', self::REDIRECT, $form);

        $this->assertSame(303, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, $response['location']);
    }

    public function testFormLeftOpenFromVersion2GoesBackToItsInvoice()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');

        $response = Whmcs::request('POST', self::REDIRECT, array(
            'transaction_id' => (string) $invoiceId, 'amount' => '1000', 'currency' => 'CLP',
        ));

        $this->assertSame(303, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, $response['location']);
    }

    public function testCancelledInvoiceIsNotCharged()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $form = Whmcs::payForm($invoiceId);
        $this->assertSame('success', localAPI('UpdateInvoice', array('invoiceid' => $invoiceId, 'status' => 'Cancelled'))['result']);

        $response = Whmcs::request('POST', self::REDIRECT, $form);

        $this->assertSame(303, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, $response['location']);
    }

    public function testGetIsSentToTheClientArea()
    {
        $response = Whmcs::request('GET', self::REDIRECT);

        $this->assertSame(303, $response['status']);
        $this->assertStringEndsWith('clientarea.php', $response['location']);
    }

    public function testModalGetsThePaymentToOpenAsJson()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '1000');

        $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, array_merge(Whmcs::payForm($invoiceId), array('response' => 'json'))));
        $answer = json_decode($response['body'], true);

        $this->assertSame(200, $response['status']);
        $this->assertSame(array('payment_id', 'payment_url', 'return_url', 'cancel_url'), array_keys($answer));
        $payment = Whmcs::khipu()->getPayment($answer['payment_id'])['data'];
        $this->assertSame((string) $invoiceId, $payment['transaction_id']);
        $this->assertSame($payment['payment_url'], $answer['payment_url']);
        $this->assertSame($payment['return_url'], $answer['return_url']);
        $this->assertSame($payment['cancel_url'], $answer['cancel_url']);
    }

    public function testModalIsSentBackToTheInvoiceAsJson()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $form = PayLink::encode($invoiceId, Whmcs::secret(), time() - PayLink::TTL - 60);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json')));

        $this->assertSame(200, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, json_decode($response['body'], true)['location']);
    }

    public function testModalGetsTheRefusalOfATamperedFormAsJson()
    {
        $form = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));
        $form['invoice_id'] = (string) ($form['invoice_id'] + 1);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json')));

        // JSON errors are 200: a proxy would replace the body of an error status.
        $this->assertSame(200, $response['status']);
        $this->assertSame(
            array('error' => 'Este enlace de pago no es válido. Vuelve a la factura e inténtalo de nuevo.'),
            json_decode($response['body'], true)
        );
    }

    public function testModalIsSentBackToAnInvoiceNoLongerPayableAsJson()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $form = Whmcs::payForm($invoiceId);
        $this->assertSame('success', localAPI('UpdateInvoice', array('invoiceid' => $invoiceId, 'status' => 'Cancelled'))['result']);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json')));

        $this->assertSame(200, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, json_decode($response['body'], true)['location']);
    }

    public function testModalGetsAnErrorAsJsonWhenTheGatewayIsNotConfigured()
    {
        $form = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));

        $response = $this->withRawSetting('receiver_id', '', function () use ($form) {
            return Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json')));
        });

        $this->assertSame(200, $response['status']);
        $this->assertSame(array('error' => 'El pago con Khipu no está disponible en este momento.'), json_decode($response['body'], true));
    }

    public function testModalGetsAnErrorAsJsonWhenKhipuRefusesThePayment()
    {
        $form = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));

        // Plain text: WHMCS 9 reads an unencrypted gateway setting as-is (its own format is not encrypt()'s).
        $response = $this->withRawSetting('api_key', 'not-a-valid-key', function () use ($form) {
            return Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json')));
        });

        $this->assertSame(200, $response['status']);
        $this->assertSame(
            array('error' => 'No pudimos iniciar el pago con Khipu. Inténtalo de nuevo en unos minutos o elige otro medio de pago.'),
            json_decode($response['body'], true)
        );
    }

    public function testModalCancelDeletesThePendingPayment()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $form = Whmcs::payForm($invoiceId);
        $paymentId = $this->modalPayment($form);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($form, array('action' => 'cancel', 'payment_id' => $paymentId)));

        $this->assertSame(200, $response['status']);
        $this->assertSame(array('deleted' => true), json_decode($response['body'], true));
        $this->assertSame('deleted', Whmcs::khipu()->getPayment($paymentId)['data']['status']);
    }

    public function testModalCancelTakesAnExpiredFormOfTheSameInvoice()
    {
        $this->requirePublicUrl();
        $invoiceId = Whmcs::invoice('CLP', '1000');
        $paymentId = $this->modalPayment(Whmcs::payForm($invoiceId));
        // The modal may stay open past the form's TTL.
        $expired = PayLink::encode($invoiceId, Whmcs::secret(), time() - PayLink::TTL - 60);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($expired, array('action' => 'cancel', 'payment_id' => $paymentId)));

        $this->assertSame(array('deleted' => true), json_decode($response['body'], true));
        $this->assertSame('deleted', Whmcs::khipu()->getPayment($paymentId)['data']['status']);
    }

    public function testModalCancelKeepsThePaymentOfAnotherInvoice()
    {
        $this->requirePublicUrl();
        $paymentId = $this->modalPayment(Whmcs::payForm(Whmcs::invoice('CLP', '1000')));
        $otherForm = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($otherForm, array('action' => 'cancel', 'payment_id' => $paymentId)));

        $this->assertSame(200, $response['status']);
        $this->assertSame(array('deleted' => false), json_decode($response['body'], true));
        $this->assertSame('pending', Whmcs::khipu()->getPayment($paymentId)['data']['status']);
    }

    public function testModalCancelWithATamperedFormIsRefused()
    {
        $form = Whmcs::payForm(Whmcs::invoice('CLP', '1000'));
        $form['invoice_id'] = (string) ($form['invoice_id'] + 1);

        $response = Whmcs::request('POST', self::REDIRECT, array_merge($form, array('action' => 'cancel', 'payment_id' => 'abc123def456')));

        $this->assertSame(200, $response['status']);
        $this->assertSame(array('error' => 'Este enlace de pago no es válido.'), json_decode($response['body'], true));
    }

    public function testModalScriptIsServedFromTheButtonsUrl()
    {
        $html = khipu_link(array_merge(Whmcs::params(Whmcs::invoice('CLP', '1000')), array('payment_mode' => 'modal')));
        $this->assertSame(1, preg_match('#<script src="[^"]*/(modules/gateways/khipu/modal\.js\?v=[^"]+)" defer>#', $html, $match));

        $response = Whmcs::request('GET', html_entity_decode($match[1]));

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('data-khipu-modal', $response['body']);
    }

    public function testConvertedInvoiceChargesTheProcessingCurrencyAndSignsTheInvoiceAmount()
    {
        $this->requirePublicUrl();
        $clp = (string) Capsule::table('tblcurrencies')->where('code', 'CLP')->value('id');
        $rate = (float) Capsule::table('tblcurrencies')->where('code', 'CLP')->value('rate')
            / (float) Capsule::table('tblcurrencies')->where('code', 'USD')->value('rate');
        $previous = Whmcs::rawSetting('convertto');

        Whmcs::setRawSetting('convertto', $clp);
        try {
            $invoiceId = Whmcs::invoice('USD', '10.00');
            $payment = Whmcs::khipu()->getPayment(Whmcs::createPayment($invoiceId))['data'];
        } finally {
            Whmcs::setRawSetting('convertto', $previous);
        }

        $charged = round(10 * $rate);
        $this->assertSame('CLP', $payment['currency']);
        $this->assertEquals($charged, (float) $payment['amount']);
        $this->assertSame(
            array('invoice_id' => (string) $invoiceId, 'invoice_amount' => 10.0, 'invoice_currency' => 'USD', 'amount' => $charged, 'currency' => 'CLP'),
            PaymentCustom::verify($payment['custom'], Whmcs::secret())
        );
    }

    /** @return string payment_id of the payment created for modal.js */
    public function testATickedMethodCreatesAPaymentOfThatMethodOnly()
    {
        $this->requirePublicUrl();
        $this->requireAccountMethod(Methods::SIMPLIFIED);
        $invoiceId = Whmcs::invoice('CLP', '1000');

        $answer = $this->withMethodTicked(Methods::SIMPLIFIED, function () use ($invoiceId) {
            $form = Whmcs::payForm($invoiceId, array(Methods::settingName(Methods::SIMPLIFIED) => 'on'));
            $this->assertSame(Methods::SIMPLIFIED, $form['method']);
            $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json'))));
            $this->assertSame(200, $response['status']);

            return json_decode($response['body'], true);
        });

        $this->assertSame(array('payment_id', 'payment_url', 'return_url', 'cancel_url'), array_keys($answer));
        $this->assertStringStartsWith('https://', $answer['payment_url']);
        $payment = Whmcs::khipu()->getPayment($answer['payment_id'])['data'];
        $this->assertSame((string) $invoiceId, $payment['transaction_id']);
        // The answer carries the method's own URL (MethodChoice::urlKey()).
        $this->assertArrayHasKey('simplified_transfer_url', $payment);
        $this->assertSame($payment['simplified_transfer_url'], $answer['payment_url']);
    }

    public function testRegularTransferIsNeverOpenedInTheModal()
    {
        $this->requirePublicUrl();
        $this->requireAccountMethod(Methods::REGULAR);
        $invoiceId = Whmcs::invoice('CLP', '1000');

        $answer = $this->withMethodTicked(Methods::REGULAR, function () use ($invoiceId) {
            $form = Whmcs::payForm($invoiceId, array(Methods::settingName(Methods::REGULAR) => 'on'));
            $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json'))));
            $this->assertSame(200, $response['status']);

            return json_decode($response['body'], true);
        });

        $this->assertSame(array('location'), array_keys($answer));
        $this->assertStringStartsWith('https://', $answer['location']);
    }

    public function testAMethodThatIsNotTickedGoesBackToTheInvoice()
    {
        $invoiceId = Whmcs::invoice('CLP', '1000');

        $response = Whmcs::request('POST', self::REDIRECT, array_merge(Whmcs::payForm($invoiceId), array('method' => Methods::NAVE)));

        $this->assertSame(303, $response['status']);
        $this->assertStringEndsWith('viewinvoice.php?id=' . $invoiceId, $response['location']);
    }

    private function requireAccountMethod($methodId)
    {
        if (!in_array($methodId, Methods::accountMethodIds(Whmcs::khipu()->getPaymentMethods(Whmcs::receiverId())), true)) {
            $this->markTestSkipped('The demo account does not have ' . $methodId . '.');
        }
    }

    /** @return mixed what $run returned, with the method's setting as it was afterwards */
    private function withMethodTicked($methodId, callable $run)
    {
        $setting = Methods::settingName($methodId);
        $rows = Capsule::table('tblpaymentgateways')->where('gateway', 'khipu')->where('setting', $setting);
        $existed = $rows->exists();
        $previous = Whmcs::rawSetting($setting);
        if ($existed) {
            Whmcs::setRawSetting($setting, 'on');
        } else {
            Capsule::table('tblpaymentgateways')->insert(array('gateway' => 'khipu', 'setting' => $setting, 'value' => 'on', 'order' => 0));
        }
        try {
            return $run();
        } finally {
            if ($existed) {
                Whmcs::setRawSetting($setting, $previous);
            } else {
                Capsule::table('tblpaymentgateways')->where('gateway', 'khipu')->where('setting', $setting)->delete();
            }
        }
    }

    private function modalPayment(array $form)
    {
        $response = Whmcs::trackCreated(Whmcs::request('POST', self::REDIRECT, array_merge($form, array('response' => 'json'))));
        $this->assertSame(200, $response['status']);

        return json_decode($response['body'], true)['payment_id'];
    }

    /** @return mixed what $run returned, with the setting restored afterwards */
    private function withRawSetting($setting, $value, callable $run)
    {
        $previous = Whmcs::rawSetting($setting);
        Whmcs::setRawSetting($setting, $value);
        try {
            return $run();
        } finally {
            Whmcs::setRawSetting($setting, $previous);
        }
    }
}
