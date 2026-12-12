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
 * index.php?fc=module&module=tbodoowebhook&controller=cron&token=...
 *
 * Called by the crontab of the server (the PrestaShop cron service no longer exists).
 * Sends the due rows of every shop, then deletes old log rows. Rows are claimed one by
 * one, so two overlapping runs never send the same row.
 */
class TbOdooWebhookCronModuleFrontController extends ModuleFrontController
{
    const BATCH_SIZE = 100;
    const BUDGET_SECONDS = 50;
    const TIMEOUT_SECONDS = 10;

    /** @var bool */
    public $ssl = true;
    /** @var bool */
    public $auth = false;
    /** @var bool */
    public $guestAllowed = true;

    public function initContent()
    {
        $expected = (string) Configuration::getGlobalValue(TbOdooWebhook::CFG_CRON_TOKEN);
        $token = (string) Tools::getValue('token');
        if ($expected === '' || !hash_equals($expected, $token)) {
            header('HTTP/1.1 403 Forbidden');
            $this->reply(['status' => 'forbidden']);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::BUDGET_SECONDS + 30);
        }
        ignore_user_abort(true);

        $stats = TbOdooSender::deliver(
            TbOdooQueue::dueIds(self::BATCH_SIZE),
            self::BUDGET_SECONDS,
            self::TIMEOUT_SECONDS
        );
        TbOdooQueue::purge();

        $this->reply(['status' => 'ok', 'sent' => $stats, 'queue' => TbOdooQueue::counts()]);
    }

    /**
     * @param array $data
     */
    private function reply(array $data)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }
}
