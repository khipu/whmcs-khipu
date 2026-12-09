<?php

namespace KhipuWhmcs;

/**
 * Pure logic of the modal's cancel action: whether the payment a payer just
 * cancelled or failed in the modal may be deleted at Khipu, so it cannot be
 * paid later on top of the one the next click creates.
 *
 * The payment id comes from the browser. The signed pay form only proves the
 * invoice; what proves the payment belongs to that invoice, and to this
 * module, is GET /v3/payments/{id}.
 */
class ModalCancel
{
    /** Seconds past its exp an expired pay form may still cancel: the modal may have stayed open past PayLink::TTL. */
    const EXPIRED_GRACE = 86400;

    /**
     * @param array $link PayLink::decode() result for the posted form
     * @param mixed $exp  posted `exp`, already covered by the signature when $link is EXPIRED
     * @param int   $now  Unix time
     *
     * @return bool whether the form may cancel a payment of its invoice
     */
    public static function acceptsLink(array $link, $exp, $now)
    {
        if ($link['ok']) {
            return true;
        }

        return PayLink::EXPIRED === $link['reason'] && is_string($exp) && ctype_digit($exp)
            && (int) $exp + self::EXPIRED_GRACE >= (int) $now;
    }

    /**
     * @param int $http status of GET /v3/payments/{id}, 0 without an answer
     *
     * @return bool whether a failed lookup goes to the gateway log; a 4xx is an id Khipu does not know for this account
     */
    public static function logsLookupFailure($http)
    {
        $http = (int) $http;

        return $http < 400 || $http >= 500;
    }

    /**
     * @param mixed $value posted `payment_id`
     *
     * @return string the id, or '' if it cannot be one
     */
    public static function paymentId($value)
    {
        // Khipu ids are short alphanumerics; anything else never reaches the API.
        return is_string($value) && preg_match('/^[A-Za-z0-9]{1,64}$/', $value) ? $value : '';
    }

    /**
     * @param array      $payment    GET /v3/payments/{id} body
     * @param string     $receiverId merchant receiver id from the gateway settings
     * @param string|int $invoiceId  from the signed pay form
     * @param string     $secret     merchant secret, to verify `custom`
     *
     * @return bool whether DELETE /v3/payments/{id} may be sent
     */
    public static function canDelete(array $payment, $receiverId, $invoiceId, $secret)
    {
        if (!isset($payment['receiver_id']) || !Notification::sameId($payment['receiver_id'], $receiverId)) {
            return false;
        }

        if (!isset($payment['transaction_id']) || !Notification::sameId($payment['transaction_id'], $invoiceId)) {
            return false;
        }

        $origin = PaymentCustom::verify(isset($payment['custom']) ? $payment['custom'] : null, $secret);
        if (null === $origin || $origin['invoice_id'] !== trim((string) $invoiceId)) {
            return false;
        }

        // Paid, being verified or already gone: the notification decides, nothing to delete.
        return isset($payment['status']) && 'pending' === $payment['status'];
    }
}
