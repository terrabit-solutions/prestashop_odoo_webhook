<?php
// Test actions, inside a container:
//   php /tmp/ps_actions.php order            -> places an order (bank wire), prints its id
//   php /tmp/ps_actions.php state <id> <st>  -> changes the order status
//   php /tmp/ps_actions.php queue            -> dumps the tbodoowebhook queue
//   php /tmp/ps_actions.php set KEY VALUE    -> Configuration::updateValue
require '/var/www/html/config/config.inc.php';
// validateOrder needs the Symfony container, as in a real request
$kernelFile = file_exists(_PS_ROOT_DIR_ . '/app/AdminKernel.php') ? 'AdminKernel' : 'AppKernel';
require_once _PS_ROOT_DIR_ . '/app/' . $kernelFile . '.php';
global $kernel;
$kernel = new $kernelFile('prod', false);
$kernel->boot();
$ctx = Context::getContext();
Shop::setContext(Shop::CONTEXT_SHOP, 1);
$ctx->shop = new Shop(1);
$ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
$ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
$ctx->employee = new Employee(1);
$cmd = $argv[1];

if ($cmd === 'order') {
    $customer = new Customer(2);
    $ctx->customer = $customer;
    $idAddress = (int) Address::getFirstCustomerAddressId($customer->id);
    $cart = new Cart();
    $cart->id_customer = $customer->id;
    $cart->id_address_delivery = $idAddress;
    $cart->id_address_invoice = $idAddress;
    $cart->id_currency = $ctx->currency->id;
    $cart->id_lang = $ctx->language->id;
    $cart->id_shop = 1;
    $cart->secure_key = $customer->secure_key;
    $cart->add();
    $cart->updateQty(1, 1);
    $ctx->cart = $cart;
    $options = $cart->getDeliveryOptionList();
    $cart->setDeliveryOption([$idAddress => key($options[$idAddress])]);
    $cart->update();
    $module = Module::getInstanceByName('ps_wirepayment');
    $module->validateOrder(
        (int) $cart->id,
        (int) Configuration::get('PS_OS_BANKWIRE'),
        $cart->getOrderTotal(true, Cart::BOTH),
        $module->displayName,
        null,
        [],
        (int) $ctx->currency->id,
        false,
        $customer->secure_key
    );
    echo "order " . $module->currentOrder . "\n";
} elseif ($cmd === 'state') {
    $order = new Order((int) $argv[2]);
    $order->setCurrentState((int) $argv[3]);
    echo "order {$order->id} -> state {$argv[3]}\n";
} elseif ($cmd === 'queue') {
    foreach (Db::getInstance()->executeS('SELECT id_tbodoo_queue id, id_order, event, state, attempts, http_code, next_try, LEFT(response, 60) response, error FROM ' . _DB_PREFIX_ . 'tbodoo_queue ORDER BY id_tbodoo_queue') as $r) {
        echo implode(' | ', $r) . "\n";
    }
} elseif ($cmd === 'set') {
    Configuration::updateValue($argv[2], $argv[3]);
    echo "{$argv[2]} = {$argv[3]}\n";
}
