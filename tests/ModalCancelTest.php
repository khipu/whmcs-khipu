<?php

use KhipuWhmcs\ModalCancel;
use KhipuWhmcs\PayLink;
use KhipuWhmcs\PaymentCustom;
use PHPUnit\Framework\TestCase;

class ModalCancelTest extends TestCase
{
    const SECRET = 'test-secret';
    const RECEIVER = '990939';

    private function payment(array $override = array())
    {
        return array_merge(array(
            'payment_id' => 'abc123def456',
            'receiver_id' => 990939,
            'transaction_id' => '42',
            'status' => 'pending',
            'status_detail' => 'pending',
            'amount' => '1000.0000',
            'currency' => 'CLP',
            'custom' => PaymentCustom::build('42', '1000', 'CLP', '1000', 'CLP', self::SECRET),
        ), $override);
    }

    // --- paymentId ----------------------------------------------------------

    public function testKhipuPaymentIdIsKept()
    {
        $this->assertSame('abc123def456', ModalCancel::paymentId('abc123def456'));
    }

    /**
     * @dataProvider notPaymentIds
     */
    public function testAnythingElseIsNoPaymentId($value)
    {
        $this->assertSame('', ModalCancel::paymentId($value));
    }

    public function notPaymentIds()
    {
        return array(
            'missing' => array(null),
            'empty' => array(''),
            'array' => array(array('abc123def456')),
            'path' => array('abc/../refunds'),
            'query' => array('abc?x=1'),
            'space' => array('abc 123'),
            'too long' => array(str_repeat('a', 65)),
        );
    }

    // --- canDelete ----------------------------------------------------------

    public function testPendingPaymentOfThisInvoiceCanBeDeleted()
    {
        $this->assertTrue(ModalCancel::canDelete($this->payment(), self::RECEIVER, '42', self::SECRET));
    }

    public function testInvoiceIdAsIntegerMatchesToo()
    {
        $this->assertTrue(ModalCancel::canDelete($this->payment(), self::RECEIVER, 42, self::SECRET));
    }

    public function testPaymentOfAnotherAccountIsKept()
    {
        $this->assertFalse(ModalCancel::canDelete($this->payment(), '111111', '42', self::SECRET));
        $this->assertFalse(ModalCancel::canDelete($this->payment(array('receiver_id' => null)), self::RECEIVER, '42', self::SECRET));
    }

    public function testPaymentOfAnotherInvoiceIsKept()
    {
        // A signed form of the payer's own invoice must not delete someone else's payment.
        $this->assertFalse(ModalCancel::canDelete($this->payment(), self::RECEIVER, '43', self::SECRET));
        $this->assertFalse(ModalCancel::canDelete($this->payment(array('transaction_id' => null)), self::RECEIVER, '42', self::SECRET));
    }

    public function testPaymentNotCreatedByThisModuleIsKept()
    {
        $this->assertFalse(ModalCancel::canDelete($this->payment(array('custom' => '')), self::RECEIVER, '42', self::SECRET));
        $this->assertFalse(ModalCancel::canDelete($this->payment(array('custom' => null)), self::RECEIVER, '42', self::SECRET));
        $this->assertFalse(ModalCancel::canDelete($this->payment(), self::RECEIVER, '42', 'other-secret'));
        $this->assertFalse(ModalCancel::canDelete($this->payment(), self::RECEIVER, '42', ''));
    }

    public function testCustomSignedForAnotherInvoiceIsKept()
    {
        // Same account and transaction_id, but `custom` copied from another invoice's payment.
        $payment = $this->payment(array('custom' => PaymentCustom::build('7', '1000', 'CLP', '1000', 'CLP', self::SECRET)));

        $this->assertFalse(ModalCancel::canDelete($payment, self::RECEIVER, '42', self::SECRET));
    }

    /**
     * @dataProvider notPending
     */
    public function testOnlyAPendingPaymentIsDeleted($status)
    {
        $this->assertFalse(ModalCancel::canDelete($this->payment(array('status' => $status)), self::RECEIVER, '42', self::SECRET));
    }

    public function notPending()
    {
        return array(
            'done' => array('done'),
            'verifying' => array('verifying'),
            'deleted' => array('deleted'),
            'missing' => array(null),
            'empty' => array(''),
        );
    }

    // --- acceptsLink --------------------------------------------------------

    public function testAValidFormCanCancel()
    {
        $now = 1700000000;
        $form = PayLink::encode('42', self::SECRET, $now);

        $this->assertTrue(ModalCancel::acceptsLink($this->decode($form, $now), $form['exp'], $now));
    }

    public function testAnExpiredFormCanCancelUpTo24HoursPastItsExpiry()
    {
        $rendered = 1700000000;
        $form = PayLink::encode('42', self::SECRET, $rendered);
        $last = (int) $form['exp'] + ModalCancel::EXPIRED_GRACE;

        $this->assertSame(86400, ModalCancel::EXPIRED_GRACE);
        $this->assertTrue(ModalCancel::acceptsLink($this->decode($form, $last), $form['exp'], $last));
        $this->assertFalse(ModalCancel::acceptsLink($this->decode($form, $last + 1), $form['exp'], $last + 1));
    }

    public function testAForgedFormCannotCancel()
    {
        $now = 1700000000;
        $form = PayLink::encode('42', self::SECRET, $now);
        $form['sig'] = str_repeat('0', 64);

        $this->assertFalse(ModalCancel::acceptsLink($this->decode($form, $now), $form['exp'], $now));
    }

    private function decode(array $form, $now)
    {
        return PayLink::decode($form['invoice_id'], $form['exp'], $form['sig'], self::SECRET, $now);
    }

    // --- logsLookupFailure --------------------------------------------------

    public function testALookupKhipuRefusesIsNotLogged()
    {
        // A made-up payment_id would otherwise fill the gateway log.
        $this->assertFalse(ModalCancel::logsLookupFailure(400));
        $this->assertFalse(ModalCancel::logsLookupFailure(404));
    }

    public function testOtherLookupFailuresAreLogged()
    {
        $this->assertTrue(ModalCancel::logsLookupFailure(0));
        $this->assertTrue(ModalCancel::logsLookupFailure(200));
        $this->assertTrue(ModalCancel::logsLookupFailure(500));
        $this->assertTrue(ModalCancel::logsLookupFailure(503));
    }
}
