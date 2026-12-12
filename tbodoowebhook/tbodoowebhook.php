<?php
/**
 * Odoo Webhooks by Terrabit
 *
 * Sends new orders and order status changes to Odoo (deltatech_marketplace_prestashop),
 * signed with HMAC-SHA256, through an outbox with retry.
 *
 * @author    Terrabit Solutions SRL
 * @copyright 2026 Terrabit Solutions SRL
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/TbOdooSigner.php';
require_once __DIR__ . '/classes/TbOdooQueue.php';
require_once __DIR__ . '/classes/TbOdooSender.php';

class TbOdooWebhook extends Module
{
    const MODULE_VERSION = '1.0.0';

    const CFG_ENABLED = 'TBODOO_ENABLED';
    const CFG_URL = 'TBODOO_URL';
    const CFG_TOKEN = 'TBODOO_TOKEN';
    const CFG_SECRET = 'TBODOO_SECRET';
    const CFG_EV_CREATED = 'TBODOO_EV_CREATED';
    const CFG_EV_STATUS = 'TBODOO_EV_STATUS';
    const CFG_STATES = 'TBODOO_STATES';
    const CFG_SEND_NOW = 'TBODOO_SEND_NOW';
    /** Global, not per shop: the cron URL serves every shop. */
    const CFG_CRON_TOKEN = 'TBODOO_CRON_TOKEN';

    /** Deliveries started after the response, per request. The cron sends the rest. */
    const SHUTDOWN_BUDGET_SECONDS = 15;
    const SHUTDOWN_TIMEOUT_SECONDS = 5;

    const HOOKS = [
        'actionValidateOrder',
        'actionValidateOrderAfter',
        'actionOrderStatusPostUpdate',
    ];

    /** @var int[] queue rows written during this request */
    private static $queuedThisRequest = [];
    /** @var bool */
    private static $shutdownRegistered = false;

    public function __construct()
    {
        $this->name = 'tbodoowebhook';
        $this->tab = 'administration';
        $this->version = self::MODULE_VERSION;
        $this->author = 'Terrabit Solutions';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->l('Odoo Webhooks by Terrabit');
        $this->description = $this->l('Sends new orders and order status changes to Odoo right away, signed, with retry.');
        $this->confirmUninstall = $this->l('The delivery log and the settings will be deleted. Continue?');
    }

    public function install()
    {
        return parent::install()
            && TbOdooQueue::install()
            && $this->registerHook(self::HOOKS)
            && Configuration::updateValue(self::CFG_ENABLED, 0)
            && Configuration::updateValue(self::CFG_EV_CREATED, 1)
            && Configuration::updateValue(self::CFG_EV_STATUS, 1)
            && Configuration::updateValue(self::CFG_SEND_NOW, 1)
            && Configuration::updateGlobalValue(self::CFG_CRON_TOKEN, bin2hex(random_bytes(16)));
    }

    public function uninstall()
    {
        foreach ([
            self::CFG_ENABLED, self::CFG_URL, self::CFG_TOKEN, self::CFG_SECRET, self::CFG_EV_CREATED,
            self::CFG_EV_STATUS, self::CFG_STATES, self::CFG_SEND_NOW, self::CFG_CRON_TOKEN,
        ] as $key) {
            Configuration::deleteByName($key);
        }

        return TbOdooQueue::uninstall() && parent::uninstall();
    }

    /* ------------------------------------------------------------------ hooks */

    /**
     * A new order. Some PrestaShop versions run both validate hooks: the queue folds them into one row.
     */
    public function hookActionValidateOrder($params)
    {
        $this->queueValidatedOrders($params);
    }

    public function hookActionValidateOrderAfter($params)
    {
        $this->queueValidatedOrders($params);
    }

    /**
     * A status change, from the back office, a payment module or the API.
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        if (empty($params['id_order']) || empty($params['newOrderStatus'])) {
            return;
        }
        $order = new Order((int) $params['id_order']);
        if (!Validate::isLoadedObject($order)) {
            return;
        }
        $config = $this->shopConfig((int) $order->id_shop);
        if (!$config['enabled'] || !$config['status']) {
            return;
        }
        $newState = (int) $params['newOrderStatus']->id;
        if ($config['states'] && !in_array($newState, $config['states'], true)) {
            return;
        }
        $oldState = (!empty($params['oldOrderStatus']) && is_object($params['oldOrderStatus']))
            ? (int) $params['oldOrderStatus']->id
            : null;

        $this->queueOrder(TbOdooQueue::EVENT_ORDER_STATUS, $order, $newState, $oldState);
    }

    /**
     * @param array $params
     */
    private function queueValidatedOrders($params)
    {
        $orders = [];
        if (!empty($params['orders']) && is_array($params['orders'])) {
            $orders = $params['orders'];
        } elseif (!empty($params['order'])) {
            $orders = [$params['order']];
        }
        foreach ($orders as $order) {
            if (!($order instanceof Order) || !Validate::isLoadedObject($order)) {
                continue;
            }
            $config = $this->shopConfig((int) $order->id_shop);
            if (!$config['enabled'] || !$config['created']) {
                continue;
            }
            $state = (int) $order->current_state;
            if (!$state && !empty($params['orderStatus']) && is_object($params['orderStatus'])) {
                // actionValidateOrder runs before the first status is written
                $state = (int) $params['orderStatus']->id;
            }
            $this->queueOrder(TbOdooQueue::EVENT_ORDER_CREATED, $order, $state, null);
        }
    }

    /**
     * Writes the event to the queue; never calls Odoo from the hook.
     *
     * @param string $event
     * @param Order $order
     * @param int $state
     * @param int|null $previousState
     */
    private function queueOrder($event, Order $order, $state, $previousState)
    {
        try {
            $shop = new Shop((int) $order->id_shop);
            $payload = [
                'occurred_at' => date('c'),
                'shop' => [
                    'id_shop' => (int) $order->id_shop,
                    'url' => Validate::isLoadedObject($shop) ? $shop->getBaseURL(true) : '',
                ],
                'id' => (int) $order->id,
                'order_id' => (int) $order->id,
                'reference' => (string) $order->reference,
                'current_state' => (int) $state,
                'previous_state' => $previousState,
                'module_version' => self::MODULE_VERSION,
            ];
            self::$queuedThisRequest[] = TbOdooQueue::enqueueOrderEvent($event, (int) $order->id, (int) $order->id_shop, $payload);
            $this->registerShutdownSender((int) $order->id_shop);
        } catch (Throwable $e) {
            // never break an order or a status change because of the webhook
            PrestaShopLogger::addLog('tbodoowebhook: ' . $e->getMessage(), 3, null, 'Order', (int) $order->id, true);
        }
    }

    /**
     * Sends this request's rows once the response has left, where PHP can finish the response
     * early (PHP-FPM, LiteSpeed). Elsewhere the cron sends them, so a customer never waits on Odoo.
     *
     * @param int $idShop
     */
    private function registerShutdownSender($idShop)
    {
        if (self::$shutdownRegistered) {
            return;
        }
        $config = $this->shopConfig($idShop);
        if (!$config['send_now'] || !self::canFinishResponse()) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function([__CLASS__, 'sendAfterResponse']);
    }

    /**
     * @return bool
     */
    private static function canFinishResponse()
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /**
     * Shutdown function: finish the response, then deliver what this request queued.
     */
    public static function sendAfterResponse()
    {
        if (!self::$queuedThisRequest) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            return;
        }
        ignore_user_abort(true);
        try {
            TbOdooSender::deliver(
                array_unique(self::$queuedThisRequest),
                self::SHUTDOWN_BUDGET_SECONDS,
                self::SHUTDOWN_TIMEOUT_SECONDS
            );
        } catch (Throwable $e) {
            // the rows stay pending, the cron retries them
            PrestaShopLogger::addLog('tbodoowebhook: ' . $e->getMessage(), 2, null, null, null, true);
        }
    }

    /**
     * @param int $idShop
     *
     * @return array
     */
    private function shopConfig($idShop)
    {
        $idShopGroup = (int) Shop::getGroupFromShop($idShop);
        $get = function ($key) use ($idShopGroup, $idShop) {
            return Configuration::get($key, null, $idShopGroup, $idShop);
        };
        $states = array_values(array_filter(array_map('intval', explode(',', (string) $get(self::CFG_STATES)))));

        return [
            'enabled' => (bool) $get(self::CFG_ENABLED),
            'created' => (bool) $get(self::CFG_EV_CREATED),
            'status' => (bool) $get(self::CFG_EV_STATUS),
            'send_now' => (bool) $get(self::CFG_SEND_NOW),
            'states' => $states,
        ];
    }

    /* ------------------------------------------------------- configuration page */

    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submitTbOdooTest')) {
            // the form also carries the hidden save field: test first, with the values just typed
            $saved = $this->saveSettings();
            $output .= $saved;
            if (strpos($saved, 'alert-danger') === false) {
                $output .= $this->sendTestPing();
            }
        } elseif (Tools::isSubmit('submitTbOdooWebhook')) {
            $output .= $this->saveSettings();
        } elseif (Tools::isSubmit('submitTbOdooRetryFailed')) {
            $count = TbOdooQueue::requeue();
            $output .= $this->displayConfirmation(sprintf($this->l('%d failed deliveries were put back in the queue.'), $count));
        } elseif (Tools::getValue('tbodoo_retry')) {
            $id = (int) Tools::getValue('tbodoo_retry');
            if (TbOdooQueue::requeue([$id])) {
                $stats = TbOdooSender::deliver([$id], 20, 10, true);
                $output .= $stats[TbOdooSender::OUTCOME_DELIVERED]
                    ? $this->displayConfirmation(sprintf($this->l('Delivery #%d was sent.'), $id))
                    : $this->displayWarning(sprintf($this->l('Delivery #%d was not accepted, see the log.'), $id));
            }
        }

        return $output . $this->renderSettingsForm() . $this->renderLog();
    }

    /**
     * @return string
     */
    private function saveSettings()
    {
        $url = trim((string) Tools::getValue(self::CFG_URL));
        if ($url !== '') {
            list($webhookUrl, $error) = TbOdooSender::webhookUrl($url);
            if ($webhookUrl === null) {
                return $this->displayError($this->urlErrorMessage($error));
            }
        }
        $enabled = (int) (bool) Tools::getValue(self::CFG_ENABLED);
        $token = trim((string) Tools::getValue(self::CFG_TOKEN));
        $secret = trim((string) Tools::getValue(self::CFG_SECRET));
        if ($enabled && $url === '') {
            return $this->displayError($this->l('Set the Odoo URL before enabling the module.'));
        }
        if ($enabled && $token === '' && !Configuration::get(self::CFG_TOKEN)) {
            return $this->displayError($this->l('Set the security token before enabling the module.'));
        }

        Configuration::updateValue(self::CFG_ENABLED, $enabled);
        Configuration::updateValue(self::CFG_URL, $url);
        // an empty secret field keeps the saved value: it is never shown back
        if ($token !== '') {
            Configuration::updateValue(self::CFG_TOKEN, $token);
        }
        if ($secret !== '') {
            Configuration::updateValue(self::CFG_SECRET, $secret);
        }
        if (Tools::getValue('TBODOO_CLEAR_SECRET')) {
            Configuration::updateValue(self::CFG_SECRET, '');
        }
        Configuration::updateValue(self::CFG_EV_CREATED, (int) (bool) Tools::getValue(self::CFG_EV_CREATED));
        Configuration::updateValue(self::CFG_EV_STATUS, (int) (bool) Tools::getValue(self::CFG_EV_STATUS));
        Configuration::updateValue(self::CFG_SEND_NOW, (int) (bool) Tools::getValue(self::CFG_SEND_NOW));
        $states = Tools::getValue(self::CFG_STATES);
        $states = is_array($states) ? array_filter(array_map('intval', $states)) : [];
        Configuration::updateValue(self::CFG_STATES, implode(',', $states));

        $output = $this->displayConfirmation($this->l('Settings saved.'));
        if ($enabled && !Configuration::get(self::CFG_SECRET)) {
            $output .= $this->displayWarning($this->l('No webhook secret: deliveries are not signed. Generate the secret on the PrestaShop backend in Odoo and paste it here.'));
        }

        return $output;
    }

    /**
     * @param string $error
     *
     * @return string
     */
    private function urlErrorMessage($error)
    {
        switch ($error) {
            case 'https':
                return $this->l('The Odoo URL must use https://.');
            case 'apikey':
                return $this->l('Remove the apikey from the URL: put the token in the Security token field.');
            default:
                return $this->l('The Odoo URL is not valid.');
        }
    }

    /**
     * Sends a signed ping with the saved settings and shows what Odoo answered.
     *
     * @return string
     */
    private function sendTestPing()
    {
        $settings = TbOdooSender::settings();
        $eventId = TbOdooSigner::uuid4();
        $body = TbOdooQueue::encode([
            'event' => 'ping',
            'event_id' => $eventId,
            'occurred_at' => date('c'),
            'shop' => ['id_shop' => (int) $this->context->shop->id, 'url' => $this->context->shop->getBaseURL(true)],
            'module_version' => self::MODULE_VERSION,
        ]);
        $result = TbOdooSender::send($settings, 'ping', $eventId, $body, 10);
        $details = htmlspecialchars(
            sprintf('HTTP %d. %s %s', $result['http_code'], $result['error'], $result['response']),
            ENT_QUOTES,
            'UTF-8'
        );

        if ($result['outcome'] !== TbOdooSender::OUTCOME_DELIVERED) {
            return $this->displayError($this->l('Odoo did not accept the test.') . ' ' . $details);
        }
        if (strpos($result['response'], 'ping') === false) {
            // 200, but the order webhook is not enabled on the Odoo side
            return $this->displayWarning($this->l('Odoo answered, but did not handle the ping. Check that Use webhook is ticked on the Sale Order item of the backend.') . ' ' . $details);
        }

        return $this->displayConfirmation($this->l('Odoo accepted the signed test.') . ' ' . $details);
    }

    /**
     * @return string
     */
    private function renderSettingsForm()
    {
        $states = OrderState::getOrderStates((int) $this->context->language->id);
        $tokenSet = (bool) Configuration::get(self::CFG_TOKEN);
        $secretSet = (bool) Configuration::get(self::CFG_SECRET);

        $form = [
            'form' => [
                'legend' => ['title' => $this->l('Odoo connection'), 'icon' => 'icon-cogs'],
                'input' => [
                    $this->switchInput(self::CFG_ENABLED, $this->l('Send to Odoo')),
                    [
                        'type' => 'text',
                        'name' => self::CFG_URL,
                        'label' => $this->l('Odoo URL'),
                        'required' => true,
                        'placeholder' => 'https://erp.example.com',
                        'desc' => $this->l('The address of Odoo. The module adds /marketplace/sale_order/webhook. Only https://.'),
                    ],
                    [
                        'type' => 'password',
                        'name' => self::CFG_TOKEN,
                        'label' => $this->l('Security token'),
                        'desc' => ($tokenSet ? $this->l('Saved. Leave empty to keep it.') . ' ' : '')
                            . $this->l('The Security Token of the PrestaShop backend in Odoo. Sent in the API-Key header, never in the URL.'),
                    ],
                    [
                        'type' => 'password',
                        'name' => self::CFG_SECRET,
                        'label' => $this->l('Webhook secret'),
                        'desc' => ($secretSet ? $this->l('Saved. Leave empty to keep it.') . ' ' : $this->l('Not set: deliveries are not signed.') . ' ')
                            . $this->l('Generate it in Odoo with Generate Webhook Secret on the PrestaShop backend, then paste it here.'),
                    ],
                    [
                        'type' => 'checkbox',
                        'name' => 'TBODOO',
                        'label' => '',
                        'values' => [
                            'query' => [['id' => 'CLEAR_SECRET', 'name' => $this->l('Remove the saved secret (Odoo must have no secret either)')]],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    $this->switchInput(self::CFG_EV_CREATED, $this->l('New orders')),
                    $this->switchInput(self::CFG_EV_STATUS, $this->l('Order status changes')),
                    [
                        'type' => 'select',
                        'name' => self::CFG_STATES . '[]',
                        'label' => $this->l('Only these statuses'),
                        'multiple' => true,
                        'class' => 'chosen',
                        'options' => ['query' => $states, 'id' => 'id_order_state', 'name' => 'name'],
                        'desc' => $this->l('Status changes to other statuses are not sent. Leave empty to send all. Odoo has its own filter for new orders.'),
                    ],
                    $this->switchInput(
                        self::CFG_SEND_NOW,
                        $this->l('Send right after the response'),
                        self::canFinishResponse()
                            ? $this->l('Sends as soon as the page has been sent to the browser. The cron retries what fails.')
                            : $this->l('Not available on this server (needs PHP-FPM or LiteSpeed): the cron sends everything.')
                    ),
                ],
                'submit' => ['title' => $this->l('Save'), 'name' => 'submitTbOdooWebhook'],
                'buttons' => [
                    [
                        'title' => $this->l('Send a test to Odoo'),
                        'type' => 'submit',
                        'name' => 'submitTbOdooTest',
                        'icon' => 'process-icon-signal',
                        'class' => 'pull-right',
                    ],
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->table = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->submit_action = 'submitTbOdooWebhook';
        $helper->fields_value = [
            self::CFG_ENABLED => (int) Configuration::get(self::CFG_ENABLED),
            self::CFG_URL => (string) Configuration::get(self::CFG_URL),
            self::CFG_TOKEN => '',
            self::CFG_SECRET => '',
            'TBODOO_CLEAR_SECRET' => false,
            self::CFG_EV_CREATED => (int) Configuration::get(self::CFG_EV_CREATED),
            self::CFG_EV_STATUS => (int) Configuration::get(self::CFG_EV_STATUS),
            self::CFG_STATES . '[]' => array_filter(array_map('intval', explode(',', (string) Configuration::get(self::CFG_STATES)))),
            self::CFG_SEND_NOW => (int) Configuration::get(self::CFG_SEND_NOW),
        ];

        return $helper->generateForm([$form]);
    }

    /**
     * @return array
     */
    private function switchInput($name, $label, $desc = '')
    {
        return [
            'type' => 'switch',
            'name' => $name,
            'label' => $label,
            'is_bool' => true,
            'desc' => $desc,
            'values' => [
                ['id' => $name . '_on', 'value' => 1, 'label' => $this->l('Yes')],
                ['id' => $name . '_off', 'value' => 0, 'label' => $this->l('No')],
            ],
        ];
    }

    /**
     * @return string
     */
    private function renderLog()
    {
        $state = (string) Tools::getValue('tbodoo_state');
        $baseUrl = AdminController::$currentIndex . '&configure=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');

        $rows = TbOdooQueue::latest($state, 100);
        foreach ($rows as &$row) {
            $row['order_url'] = $row['id_order']
                ? $this->context->link->getAdminLink('AdminOrders', true, [], ['vieworder' => 1, 'id_order' => (int) $row['id_order']])
                : '';
        }
        unset($row);

        $this->context->smarty->assign([
            'tbodoo_rows' => $rows,
            'tbodoo_counts' => TbOdooQueue::counts(),
            'tbodoo_state' => $state,
            'tbodoo_base_url' => $baseUrl,
            'tbodoo_cron_url' => $this->cronUrl(),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/log.tpl');
    }

    /**
     * @return string
     */
    public function cronUrl()
    {
        return $this->context->link->getModuleLink(
            $this->name,
            'cron',
            ['token' => Configuration::getGlobalValue(self::CFG_CRON_TOKEN)],
            true
        );
    }
}
