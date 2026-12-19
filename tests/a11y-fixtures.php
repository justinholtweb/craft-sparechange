<?php

/**
 * Fixtures for the accessibility scan (see ACCESSIBILITY.md). Run inside the Craft 6 site:
 *
 *     A11Y=seed  php artisan tinker --execute "require '/var/www/ports/craft-spare-change/tests/a11y-fixtures.php';"
 *     A11Y=clean php artisan tinker --execute "require '/var/www/ports/craft-spare-change/tests/a11y-fixtures.php';"
 *
 * Seed prints JSON with the front-end and CP URLs to scan. Everything is `chk-a11y`-prefixed, and
 * seed cleans first, so a run that died halfway is swept.
 */

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Portal;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\site_url;

$a11yPlugin = Plugin::getInstance();

foreach (Donation::find()->email('chk-a11y@example.test')->status(null)->all() as $a11yDonation) {
    Elements::deleteElement($a11yDonation, true);
}
foreach (Donor::find()->email('chk-a11y@example.test')->status(null)->all() as $a11yDonor) {
    Elements::deleteElement($a11yDonor, true);
}
foreach (Campaign::find()->title('chk-a11y*')->status(null)->all() as $a11yCampaign) {
    Elements::deleteElement($a11yCampaign, true);
}

if (getenv('A11Y') === 'clean') {
    echo "cleaned\n";

    return;
}

$a11yAdmin = User::find()->admin()->status(null)->one();
$a11yCampaign = new Campaign([
    'title' => 'chk-a11y Campaign',
    'slug' => 'chk-a11y-'.time(),
    'goalType' => 'amount',
    'goalAmount' => 500000,
    'allowFundraisers' => true,
    'story' => "We are raising money for a new roof.\n\nEvery gift helps.",
]);
Elements::saveElement($a11yCampaign);

$a11yPaid = $a11yPlugin->donations->createManual([
    'amount' => '75.00', 'firstName' => 'Ada', 'lastName' => 'Donor', 'email' => 'chk-a11y@example.test',
    'campaignId' => (string) $a11yCampaign->id,
], $a11yAdmin);
$a11yPledge = $a11yPlugin->donations->createManual([
    'amount' => '20.00', 'firstName' => 'Ada', 'lastName' => 'Donor', 'email' => 'chk-a11y@example.test',
    'campaignId' => (string) $a11yCampaign->id,
], $a11yAdmin, false);

$a11yDonor = $a11yPaid->getDonor();
$a11ySettings = $a11yPlugin->getSettings();
$a11yCp = [
    'spare-change', 'spare-change/donations', 'spare-change/donations/'.$a11yPaid->id,
    'spare-change/donations/'.$a11yPledge->id, 'spare-change/donations/new', 'spare-change/donors',
    'spare-change/donors/'.$a11yDonor->id, 'spare-change/campaigns', 'spare-change/campaigns/edit/'.$a11yCampaign->id,
    'settings/plugins/spare-change', 'spare-change/settings', 'spare-change/settings/webhooks', 'spare-change/settings/forms',
];

if ($a11yPlugin->isPro()) {
    array_push($a11yCp, 'spare-change/subscriptions', 'spare-change/reports', 'spare-change/settings/funds');
}

$a11yFront = [
    'campaign' => $a11yCampaign->getUrl(),
    'thank-you' => $a11yPlugin->receipts->receiptUrl($a11yPaid),
    'pledge' => $a11yPlugin->receipts->receiptUrl($a11yPledge),
    'receipt' => $a11yPlugin->receipts->printUrl($a11yPaid),
];

if ($a11yPlugin->isPro()) {
    $a11yFront['statement'] = $a11yPlugin->statements->statementUrl($a11yDonor, (int) date('Y'));
    $a11yFront['portal-sign-in'] = site_url(trim($a11ySettings->portalPath, '/'));
    $a11yFront['portal'] = site_url(trim($a11ySettings->portalPath, '/'), [Portal::LINK_PARAM => $a11yPlugin->portal->createToken($a11yDonor)]);
    $a11yFront['fundraiser-start'] = site_url(trim($a11ySettings->fundraiserStartPath, '/').'/'.$a11yCampaign->slug);
}

echo json_encode([
    'cp' => array_map(fn ($p) => cp_url($p), $a11yCp),
    'front' => $a11yFront,
    'cpLogin' => cp_url('login'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
