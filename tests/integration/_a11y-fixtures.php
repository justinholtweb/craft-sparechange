<?php
/**
 * Fixtures for the accessibility scan (see ACCESSIBILITY.md).
 *
 *     php _a11y-fixtures.php seed    # prints JSON: the front-end and CP URLs to scan
 *     php _a11y-fixtures.php clean   # removes everything seed made
 *
 * Everything is `chk-a11y`-prefixed. Seed cleans first, so a run that died halfway is swept.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\User;
use craft\helpers\UrlHelper;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\services\Portal;

$plugin = Plugin::getInstance();
$elements = Craft::$app->getElements();

$clean = function() use ($elements): void {
    foreach (Donation::find()->email('chk-a11y@example.test')->status(null)->all() as $donation) {
        $elements->deleteElement($donation, true);
    }
    foreach (Donor::find()->email('chk-a11y@example.test')->status(null)->all() as $donor) {
        $elements->deleteElement($donor, true);
    }
    foreach (Campaign::find()->title('chk-a11y*')->status(null)->all() as $campaign) {
        $elements->deleteElement($campaign, true);
    }
};

$clean();

if (($argv[1] ?? 'seed') === 'clean') {
    echo "cleaned\n";
    exit(0);
}

$admin = User::find()->admin()->status(null)->one();
$campaign = new Campaign([
    'title' => 'chk-a11y Campaign',
    'slug' => 'chk-a11y-' . time(),
    'goalType' => 'amount',
    'goalAmount' => 500000,
    'allowFundraisers' => true,
    'story' => "We are raising money for a new roof.\n\nEvery gift helps.",
]);
$elements->saveElement($campaign);

$paid = $plugin->donations->createManual([
    'amount' => '75.00', 'firstName' => 'Ada', 'lastName' => 'Donor', 'email' => 'chk-a11y@example.test',
    'campaignId' => (string)$campaign->id,
], $admin);
$pledge = $plugin->donations->createManual([
    'amount' => '20.00', 'firstName' => 'Ada', 'lastName' => 'Donor', 'email' => 'chk-a11y@example.test',
    'campaignId' => (string)$campaign->id,
], $admin, false);

$donor = $paid->getDonor();
$settings = $plugin->getSettings();
$cpPaths = [
    'spare-change', 'spare-change/donations', 'spare-change/donations/' . $paid->id, 'spare-change/donations/' . $pledge->id,
    'spare-change/donations/new', 'spare-change/donors', 'spare-change/donors/' . $donor->id, 'spare-change/campaigns',
    'spare-change/campaigns/' . $campaign->id, 'spare-change/settings/general', 'spare-change/settings/gateways',
    'spare-change/settings/receipts', 'spare-change/settings/campaign-fields', 'spare-change/settings/webhooks',
    'spare-change/settings/forms', 'spare-change/settings/forms/new',
];

if ($plugin->isPro()) {
    array_push($cpPaths, 'spare-change/subscriptions', 'spare-change/reports', 'spare-change/settings/funds', 'spare-change/settings/funds/new');
}

$front = [
    'campaign' => $campaign->getUrl(),
    'thank-you' => $plugin->receipts->receiptUrl($paid),
    'pledge' => $plugin->receipts->receiptUrl($pledge),
    'receipt' => $plugin->receipts->printUrl($paid),
];

if ($plugin->isPro()) {
    $front['statement'] = $plugin->statements->statementUrl($donor, (int)date('Y'));
    $front['portal-sign-in'] = UrlHelper::siteUrl(trim($settings->portalPath, '/'));
    $front['portal'] = UrlHelper::siteUrl(trim($settings->portalPath, '/'), [Portal::LINK_PARAM => $plugin->portal->createToken($donor)]);
    $front['fundraiser-start'] = UrlHelper::siteUrl(trim($settings->fundraiserStartPath, '/') . '/' . $campaign->slug);
}

echo json_encode([
    'cp' => array_map(fn($p) => UrlHelper::cpUrl($p), $cpPaths),
    'front' => $front,
    'cpLogin' => UrlHelper::cpUrl('login'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
