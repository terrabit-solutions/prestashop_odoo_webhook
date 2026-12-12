<?php
/**
 * Odoo Webhooks by Terrabit
 *
 * @author    Terrabit Solutions SRL
 * @copyright 2026 Terrabit Solutions SRL
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_') && !defined('TBODOO_STANDALONE')) {
    exit;
}

/**
 * Signs a webhook body the way deltatech_marketplace_prestashop checks it.
 *
 * X-TB-Signature = "sha256=" . base64(HMAC-SHA256(secret, timestamp . "." . body))
 *
 * The body is signed exactly as it is sent: never re-encode it after signing.
 * Kept free of PrestaShop classes, so the CI can run it on its own.
 */
class TbOdooSigner
{
    const SIGNATURE_HEADER = 'X-TB-Signature';
    const TIMESTAMP_HEADER = 'X-TB-Timestamp';

    /**
     * @param string $secret
     * @param string $timestamp unix time, as a string
     * @param string $body the raw request body
     *
     * @return string
     */
    public static function sign($secret, $timestamp, $body)
    {
        $digest = hash_hmac('sha256', $timestamp . '.' . $body, $secret, true);

        return 'sha256=' . base64_encode($digest);
    }

    /**
     * A random UUID v4, used as the delivery id of an event.
     *
     * @return string
     */
    public static function uuid4()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
