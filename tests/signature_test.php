<?php
/**
 * Checks TbOdooSigner against vectors computed with the algorithm of
 * deltatech_marketplace_prestashop (prestashop_check_web_hook_access).
 *
 * Run: php tests/signature_test.php
 */
define('TBODOO_STANDALONE', true);
require __DIR__ . '/../tbodoowebhook/classes/TbOdooSigner.php';

$vectors = json_decode(file_get_contents(__DIR__ . '/signature_vectors.json'), true);
$failed = 0;
foreach ($vectors as $i => $case) {
    $got = TbOdooSigner::sign($case['secret'], $case['timestamp'], $case['body']);
    if (!hash_equals($case['signature'], $got)) {
        ++$failed;
        fwrite(STDERR, "vector $i: expected {$case['signature']}, got $got\n");
    }
}

$uuid = TbOdooSigner::uuid4();
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid)) {
    ++$failed;
    fwrite(STDERR, "uuid4 not valid: $uuid\n");
}

// the body is signed as sent: one changed byte must change the signature
$case = $vectors[0];
if (TbOdooSigner::sign($case['secret'], $case['timestamp'], $case['body'] . ' ') === $case['signature']) {
    ++$failed;
    fwrite(STDERR, "a changed body kept the same signature\n");
}

echo $failed ? "FAILED: $failed\n" : 'OK: ' . count($vectors) . " vectors\n";
exit($failed ? 1 : 0);
