<?php
/**
 * Switches Spare Change's edition for the screen checks, in a fresh process:
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/_edition.php pro
 *
 * Web requests read the edition from project config, so this has to persist it (DB and YAML).
 * `flush()` is safe here because this process does nothing else.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$edition = $argv[1] ?? '';

if (!in_array($edition, ['lite', 'pro'], true)) {
    fwrite(STDERR, "Usage: _edition.php lite|pro\n");
    exit(2);
}

// Web requests can't see Pro until Plugin::$offerPro is on, so a Pro screen run waits until then.
if ($edition === 'pro' && !justinholtweb\sparechange\Plugin::$offerPro) {
    fwrite(STDERR, "Pro isn't offered yet (Plugin::\$offerPro), so the screens can only run on Lite.\n");
    exit(2);
}

for ($attempt = 1; $attempt <= 10; $attempt++) {
    try {
        Craft::$app->getPlugins()->switchEdition('spare-change', $edition);
        Craft::$app->getProjectConfig()->flush();
        echo 'Spare Change edition: ' . Craft::$app->getProjectConfig()->get('plugins.spare-change.edition', true) . "\n";
        exit(0);
    } catch (craft\errors\BusyResourceException|craft\errors\StaleResourceException $e) {
        sleep(3);
        Craft::$app->getProjectConfig()->reset();
    }
}

fwrite(STDERR, "Could not switch the edition: the project config stayed busy.\n");
exit(1);
