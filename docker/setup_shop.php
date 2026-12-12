<?php
// Test setup, run inside a container as www-data: php /tmp/setup_shop.php <odoo token> <odoo secret>
// Enables the webservice with a key for Odoo and points tbodoowebhook to Odoo on the host.
require '/var/www/html/config/config.inc.php';
list(, $token, $secret) = $argv;

Configuration::updateValue('PS_WEBSERVICE', 1);
$key = 'TBODOOTESTWSKEY0000000000000000' . (strpos(_PS_VERSION_, '9.') === 0 ? '9' : '8');
if (!WebserviceKey::keyExists($key)) {
    $ws = new WebserviceKey();
    $ws->key = $key;
    $ws->description = 'Odoo test';
    $ws->active = 1;
    $ws->add();
    $perm = [];
    foreach (array_keys(WebserviceRequest::getResources()) as $res) {
        $perm[$res] = ['GET' => 1, 'POST' => 1, 'PUT' => 1, 'DELETE' => 1, 'HEAD' => 1];
    }
    WebserviceKey::setPermissionForAccount($ws->id, $perm);
}
Configuration::updateValue('TBODOO_ENABLED', 1);
Configuration::updateValue('TBODOO_URL', 'http://odoo.test:8097');
Configuration::updateValue('TBODOO_TOKEN', $token);
Configuration::updateValue('TBODOO_SECRET', $secret);
echo "PS " . _PS_VERSION_ . " ws key $key\n";
