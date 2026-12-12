<?php
/**
 * Odoo Webhooks by Terrabit
 *
 * @author    Terrabit Solutions SRL
 * @copyright 2026 Terrabit Solutions SRL
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Delivers queued events to the Odoo webhook route of deltatech_marketplace_prestashop.
 */
class TbOdooSender
{
    const WEBHOOK_PATH = '/marketplace/sale_order/webhook';

    const OUTCOME_DELIVERED = 'delivered';
    const OUTCOME_RETRY = 'retry';
    const OUTCOME_FAILED = 'failed';

    const RESPONSE_MAX_LENGTH = 1000;

    /**
     * The Odoo settings that apply to a shop.
     *
     * @param int|null $idShop null for the shop of the current context
     *
     * @return array url, token, secret, enabled
     */
    public static function settings($idShop = null)
    {
        $idShopGroup = null;
        if ($idShop !== null) {
            $idShop = (int) $idShop;
            $idShopGroup = (int) Shop::getGroupFromShop($idShop);
        }

        return [
            'enabled' => (bool) Configuration::get(TbOdooWebhook::CFG_ENABLED, null, $idShopGroup, $idShop),
            'url' => (string) Configuration::get(TbOdooWebhook::CFG_URL, null, $idShopGroup, $idShop),
            'token' => (string) Configuration::get(TbOdooWebhook::CFG_TOKEN, null, $idShopGroup, $idShop),
            'secret' => (string) Configuration::get(TbOdooWebhook::CFG_SECRET, null, $idShopGroup, $idShop),
        ];
    }

    /**
     * Builds the full webhook URL from what the merchant typed, or returns an error message.
     *
     * Accepts the Odoo base URL (https://erp.example.com) or the full webhook URL. Refuses
     * plain http, except on a local development host, and a token in the query string:
     * the token goes in the API-Key header, so it never lands in access logs.
     *
     * @param string $url
     *
     * @return array [string|null $webhookUrl, string|null $error]
     */
    public static function webhookUrl($url)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return [null, 'empty'];
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return [null, 'invalid'];
        }
        $scheme = Tools::strtolower($parts['scheme']);
        $host = Tools::strtolower($parts['host']);
        if ($scheme !== 'https' && !($scheme === 'http' && self::isLocalHost($host))) {
            return [null, 'https'];
        }
        if (!empty($parts['query']) && stripos($parts['query'], 'apikey') !== false) {
            return [null, 'apikey'];
        }
        $base = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
        if (strpos($path, '/marketplace/') === false) {
            $path .= self::WEBHOOK_PATH;
        }

        return [$base . $path, null];
    }

    /**
     * @param string $host
     *
     * @return bool
     */
    public static function isLocalHost($host)
    {
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            return true;
        }
        foreach (['.localhost', '.test'] as $suffix) {
            if (Tools::substr($host, -Tools::strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sends one body, signed, and says what to do next.
     *
     * @param array $settings from settings()
     * @param string $event
     * @param string $eventId
     * @param string $body the raw JSON body, sent and signed as is
     * @param int $timeout seconds
     *
     * @return array outcome, http_code, response, error
     */
    public static function send(array $settings, $event, $eventId, $body, $timeout = 10)
    {
        list($url, $urlError) = self::webhookUrl($settings['url']);
        if ($url === null) {
            return self::result(self::OUTCOME_FAILED, 0, '', 'Odoo URL: ' . $urlError);
        }
        if ($settings['token'] === '') {
            return self::result(self::OUTCOME_FAILED, 0, '', 'Security token not set');
        }
        if (!function_exists('curl_init')) {
            return self::result(self::OUTCOME_FAILED, 0, '', 'The PHP curl extension is missing');
        }

        $timestamp = (string) time();
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'API-Key: ' . $settings['token'],
            'X-TB-Event: ' . $event,
            'X-TB-Delivery: ' . $eventId,
            TbOdooSigner::TIMESTAMP_HEADER . ': ' . $timestamp,
        ];
        if ($settings['secret'] !== '') {
            // signed again at every attempt, so a retry is never refused as stale
            $headers[] = TbOdooSigner::SIGNATURE_HEADER . ': ' . TbOdooSigner::sign($settings['secret'], $timestamp, $body);
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, (int) $timeout),
            CURLOPT_TIMEOUT => (int) $timeout,
            // a redirected POST loses its body: report it instead of following it
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'tbodoowebhook/' . TbOdooWebhook::MODULE_VERSION . ' PrestaShop/' . _PS_VERSION_,
        ]);
        $response = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = $response === false ? curl_error($curl) : '';
        if (PHP_VERSION_ID < 80000) {
            // a no-op since PHP 8.0, deprecated since 8.5
            curl_close($curl);
        }

        $response = self::shorten($response === false ? '' : (string) $response);
        if ($httpCode === 0) {
            return self::result(self::OUTCOME_RETRY, 0, $response, $error ?: 'No response');
        }

        return self::result(self::classify($httpCode), $httpCode, $response, $httpCode >= 300 ? 'HTTP ' . $httpCode : '');
    }

    /**
     * 2xx is delivered; 408, 429 and 5xx are retried; any other code will not get better by itself.
     *
     * @param int $httpCode
     *
     * @return string
     */
    public static function classify($httpCode)
    {
        if ($httpCode >= 200 && $httpCode < 300) {
            return self::OUTCOME_DELIVERED;
        }
        if ($httpCode === 408 || $httpCode === 429 || $httpCode >= 500) {
            return self::OUTCOME_RETRY;
        }

        return self::OUTCOME_FAILED;
    }

    /**
     * @param string $response
     *
     * @return string
     */
    private static function shorten($response)
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($response)));

        return Tools::strlen($text) > self::RESPONSE_MAX_LENGTH
            ? Tools::substr($text, 0, self::RESPONSE_MAX_LENGTH) . '…'
            : $text;
    }

    /**
     * @return array
     */
    private static function result($outcome, $httpCode, $response, $error)
    {
        return [
            'outcome' => $outcome,
            'http_code' => (int) $httpCode,
            'response' => (string) $response,
            'error' => (string) $error,
        ];
    }

    /**
     * Delivers the given queue rows that are due, within a time budget.
     *
     * @param int[] $ids
     * @param int $budgetSeconds stop starting new deliveries after this
     * @param int $timeout per delivery
     * @param bool $force send even if the next try is later
     *
     * @return array outcome => count
     */
    public static function deliver(array $ids, $budgetSeconds, $timeout, $force = false)
    {
        $stats = [self::OUTCOME_DELIVERED => 0, self::OUTCOME_RETRY => 0, self::OUTCOME_FAILED => 0];
        $deadline = microtime(true) + $budgetSeconds;
        $settingsByShop = [];
        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $row = TbOdooQueue::claim($id, $force);
            if (!$row) {
                continue;
            }
            $idShop = (int) $row['id_shop'];
            if (!isset($settingsByShop[$idShop])) {
                $settingsByShop[$idShop] = self::settings($idShop ?: null);
            }
            $result = self::send($settingsByShop[$idShop], $row['event'], $row['event_id'], $row['payload'], $timeout);
            TbOdooQueue::recordAttempt($row, $result);
            ++$stats[$result['outcome']];
        }

        return $stats;
    }
}
