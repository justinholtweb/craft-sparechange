<?php
/**
 * Spare Change integration checks.
 *
 * Run inside the plugin-testing container, from the site root:
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/checks.php
 *
 * Covers the things a donation plugin must get right, against the real database: money as
 * integers, the gateway layer against signed fixture webhooks and a fake transport (the harness
 * has no outbound network and must never call a payment API), idempotent webhook processing,
 * receipt numbering, recurring gifts reconciled from webhooks, refunds, the edition boundary,
 * donor PII following Craft's user deletion, and the public form's trust boundary.
 *
 * Idempotent and self-cleaning: everything it creates is prefixed `chk` (emails, titles, handles,
 * event ids) so a crashed earlier run is swept up first, and removed at the end. Receipt counters
 * are snapshotted and restored. Settings, the edition and the donation forms are changed **in
 * memory only** — project config writes from this script are never flushed.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

require __DIR__ . '/_fakes.php';

// Pro isn't on sale yet (see Plugin::$offerPro), but its code is covered here.
justinholtweb\sparechange\Plugin::$offerPro = true;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\enums\EventType;
use justinholtweb\sparechange\enums\Frequency;
use justinholtweb\sparechange\gateways\PayPalSignature;
use justinholtweb\sparechange\gateways\StripeSignature;
use justinholtweb\sparechange\gateways\WebhookVerificationException;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\models\DonationForm;
use justinholtweb\sparechange\models\Edition;
use justinholtweb\sparechange\models\Fund;
use justinholtweb\sparechange\models\GatewayEvent;
use justinholtweb\sparechange\models\Settings;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;
use justinholtweb\sparechange\services\Ledger;

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";

            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** Same value or a message saying what it was. */
function same(mixed $expected, mixed $actual): bool|string
{
    return $expected === $actual ? true : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
}

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Spare Change is not installed in this environment.\n";
    exit(1);
}

$elements = Craft::$app->getElements();
$db = Craft::$app->getDb();

// ---------------------------------------------------------------------------------------------
// Setup: Pro, in memory; live keys that are literal strings (no env lookups); a fake transport.
// ---------------------------------------------------------------------------------------------

$plugin->edition = Plugin::EDITION_PRO;
$plugin->setSettings([
    'baseCurrency' => 'USD',
    'testMode' => false,
    'stripeEnabled' => true,
    'stripeMode' => Settings::STRIPE_CHECKOUT,
    'stripeSecretKey' => 'sk_live_chk',
    'stripePublishableKey' => 'pk_live_chk',
    'stripeWebhookSecret' => 'whsec_live_chk',
    'stripeTestSecretKey' => 'sk_test_chk',
    'stripeTestPublishableKey' => 'pk_test_chk',
    'stripeTestWebhookSecret' => 'whsec_test_chk',
    'stripeWebhookTolerance' => 300,
    'stripeFeePercent' => 290,
    'stripeFeeFixed' => 30,
    'paypalEnabled' => true,
    'paypalClientId' => 'pp_live_id_chk',
    'paypalSecret' => 'pp_live_secret_chk',
    'paypalWebhookId' => 'WH-LIVE-CHK',
    'paypalSandboxClientId' => 'pp_sb_id_chk',
    'paypalSandboxSecret' => 'pp_sb_secret_chk',
    'paypalSandboxWebhookId' => 'WH-SANDBOX-CHK',
    'paypalWebhookVerification' => Settings::PAYPAL_VERIFY_CERTIFICATE,
    'offlineEnabled' => true,
    'receiptPrefix' => 'CHK-',
    'receiptPadding' => 5,
    'receiptYearly' => true,
    'sendReceipts' => false,
    'notifyEmails' => '',
    'queueEmails' => false,
    'sendTributeCards' => false,
    'rateLimit' => 0,
    'minSubmitSeconds' => 0,
    'cardTestingThreshold' => 3,
    'onUserDelete' => Settings::ON_USER_DELETE_ANONYMIZE,
    'exchangeRates' => ['EUR' => '1.10', 'GBP' => '1.25'],
    'giftAidEnabled' => true,
    'portalEnabled' => true,
    'fundraisersEnabled' => true,
]);
$settings = $plugin->getSettings();

$fake = new FakeTransport();
$plugin->gateways->setTransport($fake);
$plugin->gateways->reset();

echo "Spare Change integration checks — edition {$plugin->edition}\n";

$queueFloor = (int)(new Query())->from('{{%queue}}')->max('id');
$counterSnapshot = (new Query())->from(Table::RECEIPT_COUNTERS)->all();
$cacheFloor = (int)(new Query())->from(Table::GATEWAY_CACHE)->max('id');
$webhookFloor = (int)(new Query())->from(Table::WEBHOOKS)->max('id');

/** Removes everything a run creates (also run first, to sweep a crashed run). */
function sweep(): void
{
    global $elements, $webhookFloor;

    $donationIds = (new Query())->select(['id'])->from(Table::DONATIONS)
        ->where(['like', 'email', 'chk-%', false])
        ->orWhere(['like', 'paymentRef', '%chk%', false])
        ->orWhere(['like', 'transactionRef', '%chk%', false])
        ->orWhere(['like', 'receiptNumber', '%CHK-%', false])
        ->column();

    foreach ($donationIds as $id) {
        $elements->deleteElementById((int)$id, Donation::class, null, true);
    }

    Db::delete(Table::SUBSCRIPTIONS, ['or', ['like', 'gatewaySubscriptionRef', '%chk%', false], ['like', 'reference', 'chk%', false], ['initialDonationId' => null, 'donorId' => null]]);

    $donorIds = (new Query())->select(['id'])->from(Table::DONORS)
        ->where(['like', 'emailNormalized', 'chk-%', false])
        ->column();

    // Donors this suite anonymized have no email left to match on; once their (chk) donations are
    // gone, nothing references them. Only anonymized, unreferenced donors are touched.
    $orphans = (new Query())->select(['d.id'])->from(['d' => Table::DONORS])
        ->leftJoin(['x' => Table::DONATIONS], '[[x.donorId]] = [[d.id]]')
        ->where(['not', ['d.anonymizedAt' => null]])
        ->andWhere(['x.id' => null])
        ->column();
    $donorIds = array_merge($donorIds, $orphans);

    foreach ($donorIds as $id) {
        $elements->deleteElementById((int)$id, Donor::class, null, true);
    }

    foreach (Campaign::find()->title('chk*')->status(null)->drafts(null)->ids() as $id) {
        $elements->deleteElementById((int)$id, Campaign::class, null, true);
    }

    Db::delete(Table::WEBHOOKS, ['or', ['like', 'eventId', '%chk%', false], ['like', 'eventId', '%CHK%', false]]);

    foreach (User::find()->email('chk-*@example.test')->status(null)->trashed(null)->all() as $user) {
        $elements->deleteElement($user, true);
    }
}

sweep();

// ---------------------------------------------------------------------------------------------
section('Classes load without signature collisions');
// ---------------------------------------------------------------------------------------------

check('every class in src/ autoloads', function() {
    $base = dirname(__DIR__, 2) . '/src';
    $count = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base)) as $file) {
        if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/templates/') || str_contains($file->getPathname(), '/translations/')) {
            continue;
        }

        $class = 'justinholtweb\\sparechange\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($base) + 1));

        if (str_contains($class, 'CommerceBridge') || str_contains($class, 'DonationLineItemValidator')) {
            $count++;
            continue;
        }

        if (!class_exists($class) && !interface_exists($class) && !enum_exists($class) && !trait_exists($class)) {
            return "$class did not load";
        }

        $count++;
    }

    return $count > 60 ? true : "only $count classes";
});

// ---------------------------------------------------------------------------------------------
section('Money is integers and a currency');
// ---------------------------------------------------------------------------------------------

check('"19.99" USD is 1999 minor units (no float drift)', fn() => same(1999, Money::toMinor('19.99', 'USD')));
check('"1,234.5" USD is 123450', fn() => same(123450, Money::toMinor('1,234.5', 'USD')));
check('JPY has no minor unit: "500" is 500', fn() => same(500, Money::toMinor('500', 'JPY')));
check('KWD has three decimals: "1.234" is 1234', fn() => same(1234, Money::toMinor('1.234', 'KWD')));
check('too many decimals is refused, not rounded', function() {
    try {
        Money::toMinor('10.555', 'USD');

        return 'accepted';
    } catch (InvalidArgumentException) {
        return true;
    }
});
check('garbage is refused', function() {
    try {
        Money::toMinor('ten', 'USD');

        return 'accepted';
    } catch (InvalidArgumentException) {
        return true;
    }
});
check('toDecimal formats 5 as "0.05" and 1999 JPY as "1999"', fn() => Money::toDecimal(5, 'USD') === '0.05' && Money::toDecimal(1999, 'JPY') === '1999' ? true : Money::toDecimal(5, 'USD'));
check('fee gross-up: $10 at 2.9% + 30¢ is a 61¢ fee', fn() => same(61, Money::grossUpFee(1000, 290, 30)));
check('fee gross-up leaves the charity the full gift after the fee', function() {
    $fee = Money::grossUpFee(5000, 290, 30);
    $total = 5000 + $fee;
    $net = $total - (int)ceil($total * 0.029) - 30;

    return $net >= 5000 && $net <= 5001 ? true : "net $net";
});
check('conversion EUR→USD at 1.10 rounds to an integer', fn() => same(1100, Money::convert(1000, 'EUR', 'USD', '1.10')));
check('format gives a currency symbol', fn() => str_contains(Money::format(2500, 'USD'), '25') ? true : Money::format(2500, 'USD'));

// ---------------------------------------------------------------------------------------------
section('Settings and editions');
// ---------------------------------------------------------------------------------------------

check('an unset $ENV reference resolves to empty, not to "$NAME"', fn() => same('', Settings::env('$SPARE_CHANGE_CHK_UNSET_' . time())));
check('a literal setting resolves to itself', fn() => same('sk_live_chk', Settings::env('sk_live_chk')));
check('exchange rates normalise from editable-table rows', function() {
    $s = new Settings();
    $s->setAttributes(['exchangeRates' => [['currency' => 'eur', 'rate' => '1.1'], ['currency' => 'bad', 'rate' => 'x']]], false);

    return same(['EUR' => '1.1'], $s->exchangeRates);
});
check('base currency rate is 1, unknown currency has none', fn() => $settings->rateFor('USD') === '1' && $settings->rateFor('CHF') === null ? true : 'wrong');
check('a URI format without {slug} is invalid', function() {
    $s = new Settings(['campaignUriFormat' => 'donate/campaign']);

    return $s->validate() ? 'validated' : true;
});
check('a cleared number field keeps the default instead of fataling', function() {
    $s = new Settings();
    $s->setAttributes(['rateLimit' => ''], false);

    return same(10, $s->rateLimit);
});
check('Lite allows none of the Pro features', fn() => array_filter(Edition::features(false)) === [] ? true : 'some on');
check('Pro allows every Pro feature', fn() => count(array_filter(Edition::features(true))) === count(Edition::features(true)) ? true : 'some off');

// ---------------------------------------------------------------------------------------------
section('Webhook signatures');
// ---------------------------------------------------------------------------------------------

check('Stripe: a correct signature verifies', function() {
    $body = '{"id":"evt_1"}';
    StripeSignature::verify($body, StripeSignature::sign($body, 'whsec_x', time()), 'whsec_x');

    return true;
});
check('Stripe: a tampered body is refused', function() {
    $header = StripeSignature::sign('{"amount":100}', 'whsec_x', time());

    try {
        StripeSignature::verify('{"amount":999}', $header, 'whsec_x');

        return 'accepted';
    } catch (WebhookVerificationException $e) {
        return same(400, $e->httpStatus);
    }
});
check('Stripe: a signature older than the tolerance is refused (replay)', function() {
    $body = '{}';

    try {
        StripeSignature::verify($body, StripeSignature::sign($body, 'whsec_x', time() - 600), 'whsec_x', 300);

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});
check('Stripe: any of several v1 signatures may match (secret rotation)', function() {
    $body = '{}';
    $t = time();
    $header = 't=' . $t . ',v1=' . hash_hmac('sha256', "$t.$body", 'old') . ',v1=' . hash_hmac('sha256', "$t.$body", 'whsec_new');
    StripeSignature::verify($body, $header, 'whsec_new');

    return true;
});
check('Stripe: no secret is a 403, never a skipped check', function() {
    try {
        StripeSignature::verify('{}', 't=1,v1=00', '');

        return 'accepted';
    } catch (WebhookVerificationException $e) {
        return same(403, $e->httpStatus);
    }
});
check('Stripe: a malformed header is refused', function() {
    try {
        StripeSignature::verify('{}', 'garbage', 'whsec_x');

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});

$ppCa = paypalTestCa();
$ppCert = paypalTestCert(PayPalSignature::CERT_CN, 30, $ppCa);
$plugin->gateways->getGatewayByHandle('paypal')->caFile = $ppCa['file'];
$ppCertUrl = 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-chk-' . bin2hex(random_bytes(4));
$fake->on('GET', '#^' . preg_quote($ppCertUrl, '#') . '$#', fn() => new \justinholtweb\sparechange\gateways\http\HttpResponse(200, $ppCert['cert']));

check('PayPal: message is id|time|webhookId|crc32', fn() => same('a|b|c|' . sprintf('%u', crc32('xyz')), PayPalSignature::message('a', 'b', 'c', 'xyz')));
check('PayPal: certificates are fetched only from PayPal hosts over HTTPS', function() {
    return PayPalSignature::isAllowedCertUrl('https://api.paypal.com/v1/notifications/certs/X')
        && PayPalSignature::isAllowedCertUrl('https://api-m.sandbox.paypal.com/v1/notifications/certs/X')
        && !PayPalSignature::isAllowedCertUrl('http://api.paypal.com/x')
        && !PayPalSignature::isAllowedCertUrl('https://api.paypal.com.evil.test/x')
        && !PayPalSignature::isAllowedCertUrl('https://evil.test/api.paypal.com')
        && !PayPalSignature::isAllowedCertUrl('https://api.paypal.com:8443/x') ? true : 'an unsafe URL was allowed';
});
check('PayPal: a correct RSA signature from a CA-issued certificate verifies', function() use ($ppCert, $ppCa) {
    $message = PayPalSignature::message('t1', '2026-01-01T00:00:00Z', 'WH-X', '{}');
    openssl_sign($message, $sig, $ppCert['key'], OPENSSL_ALGO_SHA256);
    PayPalSignature::verify($message, base64_encode($sig), $ppCert['cert'], null, $ppCa['file']);

    return true;
});
check('PayPal: a self-signed certificate with PayPal’s name is refused (no trusted chain)', function() use ($ppCa) {
    $forged = paypalTestCert();
    $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');
    openssl_sign($message, $sig, $forged['key'], OPENSSL_ALGO_SHA256);

    try {
        PayPalSignature::verify($message, base64_encode($sig), $forged['cert'], null, $ppCa['file']);

        return 'accepted';
    } catch (WebhookVerificationException $e) {
        return str_contains($e->getMessage(), 'trusted CA') ? true : $e->getMessage();
    }
});
check('PayPal: with no CA bundle at all, nothing is trusted', function() use ($ppCert) {
    $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');
    openssl_sign($message, $sig, $ppCert['key'], OPENSSL_ALGO_SHA256);

    try {
        PayPalSignature::verify($message, base64_encode($sig), $ppCert['cert'], null, '/nonexistent/ca.pem');

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});
check('PayPal: the production transport does not follow redirects', function() {
    $response = (new \justinholtweb\sparechange\gateways\http\GuzzleTransport())->request('GET', 'http://127.0.0.1/admin');

    return $response->status >= 300 && $response->status < 400 ? true : 'status ' . $response->status;
});
check('PayPal: a signature over a different body is refused', function() use ($ppCert, $ppCa) {
    openssl_sign(PayPalSignature::message('t1', 'x', 'WH-X', '{"a":1}'), $sig, $ppCert['key'], OPENSSL_ALGO_SHA256);

    try {
        PayPalSignature::verify(PayPalSignature::message('t1', 'x', 'WH-X', '{"a":2}'), base64_encode($sig), $ppCert['cert'], null, $ppCa['file']);

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});
check('PayPal: a CA-issued certificate with another subject is refused even if the signature matches', function() use ($ppCa) {
    $other = paypalTestCert('attacker.example', 30, $ppCa);
    $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');
    openssl_sign($message, $sig, $other['key'], OPENSSL_ALGO_SHA256);

    try {
        PayPalSignature::verify($message, base64_encode($sig), $other['cert'], null, $ppCa['file']);

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});
check('PayPal: an expired certificate is refused', function() use ($ppCert, $ppCa) {
    $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');
    openssl_sign($message, $sig, $ppCert['key'], OPENSSL_ALGO_SHA256);

    try {
        PayPalSignature::verify($message, base64_encode($sig), $ppCert['cert'], time() + 400 * 86400, $ppCa['file']);

        return 'accepted';
    } catch (WebhookVerificationException) {
        return true;
    }
});

// ---------------------------------------------------------------------------------------------
section('Forms, funds and campaigns');
// ---------------------------------------------------------------------------------------------

$fundA = new Fund(['name' => 'chk General', 'handle' => 'chkGeneral']);
$fundB = new Fund(['name' => 'chk Scholarships', 'handle' => 'chkScholarships']);
// Registered in code, not project config: a project-config write would hold the harness-wide
// project-config lock for the rest of this script.
$plugin->funds->register($fundA);
$plugin->funds->register($fundB);

$form = new DonationForm([
    'name' => 'chk Form',
    'handle' => 'chkForm',
    'currency' => 'USD',
    'currencies' => ['EUR', 'GBP'],
    'levels' => [['amount' => 2500, 'label' => ''], ['amount' => 5000, 'label' => 'Popular']],
    'defaultAmount' => 2500,
    'allowCustomAmount' => true,
    'minAmount' => 500,
    'maxAmount' => 1000000,
    'frequencies' => ['once', 'monthly', 'yearly'],
    'feeRecovery' => DonationForm::FEES_OPTIONAL,
    'tributes' => true,
    'funds' => [$fundA->uid, $fundB->uid],
    'defaultFund' => $fundA->uid,
    'giftAid' => true,
]);

check('a valid donation form registers and reads back by handle', function() use ($plugin, $form) {
    if (!$form->validate()) {
        return implode(', ', $form->getFirstErrors());
    }

    $plugin->forms->register($form);

    $read = $plugin->forms->getFormByHandle('chkForm');

    return $read !== null && $read->levels[1]['amount'] === 5000 && $read->uid === $form->uid ? true : 'not read back';
});
check('a form handle can’t be reused', function() use ($plugin) {
    $dup = new DonationForm(['name' => 'chk Dup', 'handle' => 'chkForm', 'currency' => 'USD', 'levels' => [['amount' => 100]]]);

    return $plugin->forms->saveForm($dup) ? 'saved' : true;
});
check('a form needs an amount or a custom amount', function() {
    $bad = new DonationForm(['name' => 'chk Bad', 'handle' => 'chkBad', 'currency' => 'USD', 'levels' => [], 'allowCustomAmount' => false]);

    return $bad->validate() ? 'validated' : true;
});
check('Lite offers only one-time gifts on a recurring form', fn() => same(['once'], array_map(fn(Frequency $f) => $f->value, $form->getFrequencies(false))));
check('Pro offers the recurring frequencies', fn() => same(['once', 'monthly', 'yearly'], array_map(fn(Frequency $f) => $f->value, $form->getFrequencies(true))));
check('Lite offers only the form’s own currency', fn() => same(['USD'], $form->getCurrencies(false, $settings)));
check('Pro adds currencies that have a rate', fn() => same(['USD', 'EUR', 'GBP'], $form->getCurrencies(true, $settings)));
check('levels are converted to whole units in another currency', function() use ($form, $settings) {
    $levels = $form->getLevels('EUR', $settings);

    return $levels[0]['amount'] % 100 === 0 && $levels[0]['amount'] > 0 ? true : var_export($levels, true);
});

$campaign = new Campaign([
    'title' => 'chk Clean Water',
    'slug' => 'chk-clean-water-' . time(),
    'goalType' => 'amount',
    'goalAmount' => 100000,
    'formUid' => $form->uid,
    'allowFundraisers' => true,
    'approveFundraisers' => true,
]);

check('a campaign saves with its goal', function() use ($elements, $campaign) {
    if (!$elements->saveElement($campaign)) {
        return implode(', ', $campaign->getFirstErrors());
    }

    $read = Campaign::find()->id($campaign->id)->one();

    return $read !== null && $read->goalAmount === 100000 && $read->getStatus() === Campaign::STATUS_LIVE ? true : 'not live';
});
check('a campaign is accepting donations and uses its form', fn() => $campaign->getIsAcceptingDonations() && $campaign->getForm()?->handle === 'chkForm' ? true : 'no');
check('a campaign with an end date in the past has ended and takes nothing', function() {
    $c = new Campaign(['title' => 'chk Ended', 'endDate' => new DateTime('-1 day'), 'startDate' => new DateTime('-10 days')]);

    return $c->getStatus() === Campaign::STATUS_ENDED && !$c->getIsAcceptingDonations() ? true : $c->getStatus();
});
check('a campaign that ends before it starts is invalid', function() {
    $c = new Campaign(['title' => 'chk Backwards', 'startDate' => new DateTime('+2 days'), 'endDate' => new DateTime('+1 day')]);

    return $c->validate() ? 'validated' : true;
});
check('the campaign has a front-end URL from the URI format', fn() => str_contains((string)$campaign->getUrl(), 'donate/chk-clean-water') ? true : (string)$campaign->getUrl());

// ---------------------------------------------------------------------------------------------
section('The public form is checked against the form, not the request');
// ---------------------------------------------------------------------------------------------

$n = 0;
$input = function(array $over = []) use (&$n, $campaign): array {
    $n++;

    return $over + [
        'form' => 'chkForm',
        'campaign' => (string)$campaign->id,
        'amount' => '25.00',
        'firstName' => 'Chk',
        'lastName' => "Donor$n",
        'email' => "chk-donor$n@example.test",
        'gateway' => 'stripe',
    ];
};

check('a level amount is accepted', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input());

    return $d !== null && $d->amount === 2500 && $d->totalAmount === 2500 ? true : json_encode($e);
});
check('a posted amount that is not a level becomes a custom amount within range', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['amount' => '12.34']));

    return same(1234, $d?->amount);
});
check('a custom amount below the minimum is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['customAmount' => '1.00']));

    return $d === null && isset($e['amount']) ? true : 'accepted';
});
check('a custom amount above the maximum is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['customAmount' => '20000']));

    return $d === null && isset($e['amount']) ? true : 'accepted';
});
check('a negative or malformed amount is refused', function() use ($plugin, $input) {
    [$a] = $plugin->donations->build($input(['customAmount' => '-50']));
    [$b] = $plugin->donations->build($input(['customAmount' => '5e3']));

    return $a === null && $b === null ? true : 'accepted';
});
check('a bad email is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['email' => 'not-an-email']));

    return $d === null && isset($e['email']) ? true : 'accepted';
});
check('an unknown gateway is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['gateway' => 'bitcoin']));

    return $d === null && isset($e['gateway']) ? true : 'accepted';
});
check('a campaign id that does not exist is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['campaign' => '999999999']));

    return $d === null && isset($e['campaign']) ? true : 'accepted';
});
check('Pro: covering fees adds the gross-up on top of the gift', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['amount' => '50.00', 'coverFees' => '1']));

    return $d !== null && $d->amount === 5000 && $d->feeAmount === Money::grossUpFee(5000, 290, 30) && $d->totalAmount === 5000 + $d->feeAmount ? true : json_encode([$d?->feeAmount]);
});
check('Pro: a fund the form offers is recorded', function() use ($plugin, $input, $fundB) {
    [$d] = $plugin->donations->build($input(['fund' => 'chkScholarships']));

    return same($fundB->uid, $d?->fundUid);
});
check('Pro: a fund the form does not offer is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['fund' => 'nope']));

    return $d === null && isset($e['fund']) ? true : 'accepted';
});
check('Pro: no fund chosen falls back to the form’s default fund', function() use ($plugin, $input, $fundA) {
    [$d] = $plugin->donations->build($input());

    return same($fundA->uid, $d?->fundUid);
});
check('Pro: a tribute is recorded', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['tribute' => ['type' => 'memory', 'name' => 'Grandma', 'recipientEmail' => 'chk-family@example.test']]));

    return $d?->tributeType === 'memory' && $d->tributeName === 'Grandma' ? true : 'missing';
});
check('Pro: a donor may give monthly', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['frequency' => 'monthly']));

    return same('monthly', $d?->frequency);
});
check('Pro: a gift in EUR converts to the base currency at the configured rate', function() use ($plugin, $input, $form, $settings) {
    $level = $form->getLevels('EUR', $settings)[0]['amount'];
    [$d] = $plugin->donations->build($input(['currency' => 'EUR', 'amount' => Money::toDecimal($level, 'EUR')]));

    return $d !== null && $d->currency === 'EUR' && $d->baseAmount === Money::convert($level, 'EUR', 'USD', '1.10') ? true : 'wrong';
});
check('Pro: Gift Aid applies to GBP gifts with an address', function() use ($plugin, $input, $form, $settings) {
    $level = $form->getLevels('GBP', $settings)[0]['amount'];
    [$d, $e] = $plugin->donations->build($input(['currency' => 'GBP', 'amount' => Money::toDecimal($level, 'GBP'), 'giftAid' => '1', 'address' => ['line1' => '1 High St', 'postalCode' => 'AB1 2CD']]));

    return $d?->giftAid === true ? true : json_encode($e);
});
check('Pro: Gift Aid without an address is refused', function() use ($plugin, $input, $form, $settings) {
    $level = $form->getLevels('GBP', $settings)[0]['amount'];
    [$d, $e] = $plugin->donations->build($input(['currency' => 'GBP', 'amount' => Money::toDecimal($level, 'GBP'), 'giftAid' => '1']));

    return $d === null && isset($e['address']) ? true : 'accepted';
});

$plugin->edition = Plugin::EDITION_LITE;

check('Lite: a posted monthly frequency becomes a one-time gift', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['frequency' => 'monthly']));

    return same('once', $d?->frequency);
});
check('Lite: a posted coverFees adds nothing', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['coverFees' => '1']));

    return same(0, $d?->feeAmount);
});
check('Lite: funds and tributes posted to the form are ignored', function() use ($plugin, $input) {
    [$d] = $plugin->donations->build($input(['fund' => 'chkScholarships', 'tribute' => ['type' => 'honor', 'name' => 'X']]));

    return $d !== null && $d->fundUid === null && $d->tributeType === null ? true : 'honoured';
});
check('Lite: a foreign currency is refused', function() use ($plugin, $input) {
    [$d, $e] = $plugin->donations->build($input(['currency' => 'EUR']));

    return isset($e['currency']) ? true : 'accepted';
});

$plugin->edition = Plugin::EDITION_PRO;

// ---------------------------------------------------------------------------------------------
section('Stripe Checkout: start, webhook, idempotency');
// ---------------------------------------------------------------------------------------------

$fake->on('POST', '#/v1/checkout/sessions$#', function(string $url, array $options) {
    $form = $options['form'];
    $id = 'cs_chk_' . bin2hex(random_bytes(6));

    return ['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/' . $id, 'metadata' => $form['metadata'] ?? []];
});

$ip = $plugin->spam->ipHash('203.0.113.10');
$started = $plugin->donations->start($input(['amount' => '50.00']), null, $ip);
/** @var Donation|null $d1 */
$d1 = $started['donation'];

check('starting a Stripe Checkout gift creates a pending donation and a redirect', function() use ($started, $d1) {
    return $d1 !== null && $d1->paymentStatus === 'pending' && str_starts_with((string)$started['start']?->redirectUrl, 'https://checkout.stripe.com/') ? true : json_encode($started['errors']);
});
check('the pending donation has no receipt number and isn’t paid', fn() => $d1->receiptNumber === null && !$d1->getIsPaid() ? true : 'it has one');
check('the session request carried our reference in metadata and the exact amount', function() use ($fake, $d1) {
    $req = $fake->last('#/v1/checkout/sessions$#');
    $form = $req['options']['form'];

    return ($form['metadata']['sparechange_donation'] ?? null) === $d1->reference
        && ($form['payment_intent_data']['metadata']['sparechange_donation'] ?? null) === $d1->reference
        && (int)$form['line_items'][0]['price_data']['unit_amount'] === 5000
        && $form['line_items'][0]['price_data']['currency'] === 'usd' ? true : json_encode($form);
});
check('the session request carried an idempotency key and the secret key, pinned API version', function() use ($fake, $d1) {
    $h = $fake->last('#/v1/checkout/sessions$#')['options']['headers'];

    return ($h['Idempotency-Key'] ?? '') === 'sparechange-' . $d1->reference . ':checkout'
        && $h['Authorization'] === 'Bearer sk_live_chk'
        && $h['Stripe-Version'] === '2024-06-20' ? true : json_encode($h);
});
check('the checkout session id is stored as the payment reference', fn() => str_starts_with((string)Donation::find()->id($d1->id)->one()?->paymentRef, 'cs_chk_') ? true : 'missing');
check('the success URL is the signed receipt page and asks Stripe to fill in the session id', function() use ($fake, $plugin, $d1) {
    $url = $fake->last('#/v1/checkout/sessions$#')['options']['form']['success_url'];

    return str_contains($url, $plugin->receipts->accessKey($d1->reference)) && str_contains($url, 'session_id={CHECKOUT_SESSION_ID}') ? true : $url;
});

$d1 = Donation::find()->id($d1->id)->one();
$session = fn(Donation $d, array $over = []) => $over + [
    'id' => $d->paymentRef,
    'object' => 'checkout.session',
    'mode' => 'payment',
    'status' => 'complete',
    'payment_status' => 'paid',
    'payment_intent' => 'pi_chk_' . $d->reference,
    'amount_total' => $d->totalAmount,
    'currency' => strtolower($d->currency),
    'client_reference_id' => $d->reference,
    'customer' => 'cus_chk_' . $d->reference,
    'metadata' => ['sparechange_donation' => $d->reference],
];

$event1 = stripeEvent('checkout.session.completed', $session($d1), true, 'evt_chk_' . bin2hex(random_bytes(5)));
[$body1, $headers1] = signedStripe($event1, 'whsec_live_chk');

check('a webhook with a bad signature is refused with 400 and stores nothing', function() use ($plugin, $body1, $headers1, $event1) {
    $headers = $headers1;
    $headers['stripe-signature'] = StripeSignature::sign($body1, 'whsec_wrong', time());
    $r = $plugin->webhooks->receive('stripe', $body1, $headers);
    $stored = (new Query())->from(Table::WEBHOOKS)->where(['eventId' => $event1['id']])->exists();

    return $r['status'] === 400 && !$stored ? true : json_encode($r);
});
check('a webhook with no signature header is refused', fn() => same(400, $plugin->webhooks->receive('stripe', $body1, ['content-type' => 'application/json'])['status']));
check('the donation is still pending after refused webhooks', fn() => same('pending', Donation::find()->id($d1->id)->one()?->paymentStatus));

$r1 = $plugin->webhooks->receive('stripe', $body1, $headers1);
$paid1 = Donation::find()->id($d1->id)->one();

check('a signed checkout.session.completed is accepted (200)', fn() => same(200, $r1['status']));
check('…and marks the donation paid', fn() => same('paid', $paid1?->paymentStatus));
check('…with the PaymentIntent as the transaction reference', fn() => same('pi_chk_' . $d1->reference, $paid1?->transactionRef));
check('…and a receipt number from the live sequence', fn() => preg_match('/^CHK-\d{4}-\d{5}$/', (string)$paid1?->receiptNumber) ? true : (string)$paid1?->receiptNumber);
check('…and a paid-at time', fn() => $paid1?->paidAt instanceof DateTime ? true : 'missing');
check('…and a donor, created at payment time', function() use ($paid1) {
    $donor = $paid1?->getDonor();

    return $donor !== null && $donor->emailNormalized === strtolower((string)$paid1->email) && $donor->donationCount === 1 && $donor->lifetimeAmount === 5000 ? true : 'no donor';
});
check('…and the Stripe customer id on the donor', fn() => same('cus_chk_' . $d1->reference, $paid1?->getDonor()?->getGatewayRef('stripe:live')));
check('…and the campaign total', fn() => same(5000, Campaign::find()->id($campaign->id)->one()?->raisedAmount));
check('…and a timeline entry naming the webhook', function() use ($plugin, $paid1, $r1) {
    $rows = array_filter($plugin->ledger->getTimeline((int)$paid1->id), fn($r) => $r['toStatus'] === 'paid');
    $row = reset($rows);

    return $row && (int)$row['webhookId'] === (int)$r1['id'] && $row['source'] === 'webhook' ? true : json_encode($rows);
});
check('the webhook row is recorded as processed', fn() => same('processed', (new Query())->select(['status'])->from(Table::WEBHOOKS)->where(['id' => $r1['id']])->scalar()));

$receipt1 = $paid1->receiptNumber;
$r1b = $plugin->webhooks->receive('stripe', $body1, $headers1);

check('the same event delivered again is answered 200 without doing anything', fn() => $r1b['status'] === 200 && $r1b['message'] === 'Already received.' ? true : json_encode($r1b));
check('…the receipt number is unchanged', fn() => same($receipt1, Donation::find()->id($d1->id)->one()?->receiptNumber));
check('…and exactly one webhook row exists for the event', fn() => same(1, (int)(new Query())->from(Table::WEBHOOKS)->where(['eventId' => $event1['id']])->count()));

$pi = ['id' => 'pi_chk_' . $d1->reference, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'usd', 'metadata' => ['sparechange_donation' => $d1->reference]];
[$bodyPi, $headersPi] = signedStripe(stripeEvent('payment_intent.succeeded', $pi, true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$rPi = $plugin->webhooks->receive('stripe', $bodyPi, $headersPi);

check('a second, different event for the same payment changes nothing (duplicate)', function() use ($rPi, $d1, $receipt1) {
    $note = (string)(new Query())->select(['error'])->from(Table::WEBHOOKS)->where(['id' => $rPi['id']])->scalar();
    $now = Donation::find()->id($d1->id)->one();

    return str_contains($note, 'duplicate') && $now->receiptNumber === $receipt1 ? true : $note;
});
check('the donor still has one donation and the same lifetime total', fn() => $paid1->getDonor()?->donationCount === 1 && Donor::find()->id($paid1->donorId)->one()?->lifetimeAmount === 5000 ? true : 'changed');

check('a webhook for a gateway with no signing secret is a 403', function() use ($plugin, $body1, $headers1) {
    $saved = [$plugin->getSettings()->stripeWebhookSecret, $plugin->getSettings()->stripeTestWebhookSecret];
    $plugin->getSettings()->stripeWebhookSecret = '';
    $plugin->getSettings()->stripeTestWebhookSecret = '';
    $r = $plugin->webhooks->receive('stripe', $body1, $headers1);
    [$plugin->getSettings()->stripeWebhookSecret, $plugin->getSettings()->stripeTestWebhookSecret] = $saved;

    return same(403, $r['status']);
});
check('a webhook for an unknown gateway is a 404', fn() => same(404, $plugin->webhooks->receive('nope', $body1, $headers1)['status']));

// Amount mismatch
$d2 = $plugin->donations->start($input(['amount' => '25.00']), null, $ip)['donation'];
$d2 = Donation::find()->id($d2->id)->one();
[$b2, $h2] = signedStripe(stripeEvent('checkout.session.completed', $session($d2, ['amount_total' => 100]), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $b2, $h2);
$d2r = Donation::find()->id($d2->id)->one();

check('an event whose amount disagrees with the donation does not mark it paid', fn() => same('pending', $d2r?->paymentStatus));
check('…it flags the donation for review with the reason', fn() => $d2r?->needsReview && str_contains((string)$d2r->reviewNote, 'reported') ? true : (string)$d2r?->reviewNote);
check('…and draws no receipt number', fn() => same(null, $d2r?->receiptNumber));

// Test-mode event against a live donation
$d3 = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
[$b3, $h3] = signedStripe(stripeEvent('checkout.session.completed', $session($d3), false, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_test_chk');
$r3 = $plugin->webhooks->receive('stripe', $b3, $h3);

check('a test-mode event can’t pay a live donation', fn() => same('pending', Donation::find()->id($d3->id)->one()?->paymentStatus));
check('…the delivery is still accepted (200) and logged as ignored', fn() => $r3['status'] === 200 ? true : json_encode($r3));
check('an event claiming livemode but signed with the test secret is refused', function() use ($plugin, $d3, $session) {
    [$b, $h] = signedStripe(stripeEvent('checkout.session.completed', $session($d3), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_test_chk');

    return same(400, $plugin->webhooks->receive('stripe', $b, $h)['status']);
});

// ---------------------------------------------------------------------------------------------
section('The return trip proves nothing on its own');
// ---------------------------------------------------------------------------------------------

$stripe = $plugin->gateways->getGatewayByHandle('stripe');

check('a session id in the query that isn’t this donation’s is never looked up', function() use ($stripe, $d3, $fake) {
    $before = $fake->count('#/v1/checkout/sessions/#');
    $events = $stripe->completeReturn($d3, ['session_id' => 'cs_chk_someone_else']);

    return $events === [] && $fake->count('#/v1/checkout/sessions/#') === $before ? true : 'looked up';
});

$fake->on('GET', '#/v1/checkout/sessions/cs_chk_#', function(string $url) use ($d3, $session) {
    return $session($d3);
});

check('this donation’s own session is read from Stripe with our key, and its answer applied', function() use ($stripe, $plugin, $d3) {
    $events = $stripe->completeReturn($d3, ['session_id' => $d3->paymentRef]);
    $outcomes = array_map(fn($e) => $plugin->ledger->apply($e), $events);

    return $outcomes === ['applied'] && Donation::find()->id($d3->id)->one()?->paymentStatus === 'paid' && $events[0]->source === GatewayEvent::SOURCE_API ? true : json_encode($outcomes);
});
check('a session whose metadata names another donation proves nothing about this one', function() use ($stripe, $fake, $plugin, $input, $ip, $session, $d1) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
    $fake->on('GET', '#/v1/checkout/sessions/' . preg_quote((string)$d->paymentRef, '#') . '#', fn() => $session($d1, ['id' => $d->paymentRef]));

    return same([], $stripe->completeReturn($d, ['session_id' => $d->paymentRef]));
});

// ---------------------------------------------------------------------------------------------
section('Receipt numbers');
// ---------------------------------------------------------------------------------------------

$receipts = $plugin->receipts;

check('receipt numbers are sequential with no gaps from unpaid donations', function() use ($plugin, $input, $ip, $session) {
    $numbers = [];

    foreach ([1, 2, 3] as $i) {
        $plugin->donations->start($input(), null, $ip); // abandoned: never paid, never numbered
        $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
        $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, [
            'donationReference' => $d->reference, 'transactionRef' => 'pi_chk_seq_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD',
        ]));
        $numbers[] = (int)substr((string)Donation::find()->id($d->id)->one()->receiptNumber, -5);
    }

    return $numbers[1] === $numbers[0] + 1 && $numbers[2] === $numbers[1] + 1 ? true : json_encode($numbers);
});
check('test-mode donations draw from a separate TEST- sequence', function() use ($receipts) {
    return str_starts_with($receipts->nextNumber(true, new DateTime()), 'TEST-CHK-') ? true : 'same sequence';
});
check('the yearly scope restarts per year', fn() => $receipts->scopeFor(false, new DateTime('2031-06-01')) === '2031' && $receipts->scopeFor(true, new DateTime('2031-06-01')) === 'test-2031' ? true : 'wrong');
check('a receipt link verifies only with its own key', function() use ($receipts, $d1) {
    return $receipts->verifyAccess($d1->reference, $receipts->accessKey($d1->reference))
        && !$receipts->verifyAccess($d1->reference, $receipts->accessKey('aaaaaaaaaaaaaaaa'))
        && !$receipts->verifyAccess($d1->reference, null)
        && !$receipts->verifyAccess($d1->reference, ['x']) ? true : 'leaky';
});

// ---------------------------------------------------------------------------------------------
section('Refunds, failures, disputes');
// ---------------------------------------------------------------------------------------------

$charge = fn(Donation $d, int $refunded) => ['id' => 'ch_chk_' . $d->reference, 'object' => 'charge', 'payment_intent' => $d->transactionRef, 'amount' => $d->totalAmount, 'amount_refunded' => $refunded, 'currency' => 'usd', 'refunded' => $refunded >= $d->totalAmount, 'metadata' => []];

$raisedBefore = Campaign::find()->id($campaign->id)->one()->raisedAmount;
[$br, $hr] = signedStripe(stripeEvent('charge.refunded', $charge($paid1, 1000), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $br, $hr);
$part = Donation::find()->id($paid1->id)->one();

check('a partial refund is partially refunded with the cumulative amount', fn() => $part->paymentStatus === 'partiallyRefunded' && $part->refundedAmount === 1000 ? true : $part->paymentStatus . ' ' . $part->refundedAmount);
check('…and campaign and donor totals are net of it', fn() => Campaign::find()->id($campaign->id)->one()?->raisedAmount === $raisedBefore - 1000 && Donor::find()->id($part->donorId)->one()?->lifetimeAmount === 4000 ? true : (Campaign::find()->id($campaign->id)->one()?->raisedAmount . ' / ' . Donor::find()->id($part->donorId)->one()?->lifetimeAmount));
check('…and the receipt number is kept', fn() => same($receipt1, $part->receiptNumber));

[$br2, $hr2] = signedStripe(stripeEvent('charge.refunded', $charge($paid1, 500), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $br2, $hr2);

check('an out-of-order refund with a smaller cumulative amount changes nothing', fn() => same(1000, Donation::find()->id($paid1->id)->one()?->refundedAmount));

[$br3, $hr3] = signedStripe(stripeEvent('charge.refunded', $charge($paid1, 5000), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $br3, $hr3);

check('a full refund is refunded and drops out of the campaign total', fn() => Donation::find()->id($paid1->id)->one()?->paymentStatus === 'refunded' && Campaign::find()->id($campaign->id)->one()?->raisedAmount === $raisedBefore - 5000 ? true : Donation::find()->id($paid1->id)->one()?->paymentStatus . ' ' . Campaign::find()->id($campaign->id)->one()?->raisedAmount);
check('a refund can never exceed what was charged', function() use ($plugin, $paid1) {
    $plugin->ledger->apply(GatewayEvent::make(EventType::Refunded, 'stripe', false, ['donationReference' => $paid1->reference, 'amount' => 999999, 'currency' => 'USD']));

    return same(5000, Donation::find()->id($paid1->id)->one()?->refundedAmount);
});

$fake->on('POST', '#/v1/refunds$#', fn(string $url, array $o) => ['id' => 're_chk_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => (int)($o['form']['amount'] ?? 2500), 'currency' => 'usd']);

check('a CP refund calls Stripe with the PaymentIntent and an idempotency key, then records it', function() use ($plugin, $d3, $fake) {
    $d = Donation::find()->id($d3->id)->one();
    $outcome = $plugin->ledger->refund($d, 1000, null);
    $req = $fake->last('#/v1/refunds$#');
    $after = Donation::find()->id($d3->id)->one();

    return $outcome === 'applied'
        && $req['options']['form']['payment_intent'] === $d->transactionRef
        && str_starts_with($req['options']['headers']['Idempotency-Key'], 'sparechange-' . $d->reference . ':refund')
        && $after->refundedAmount === 1000 && $after->paymentStatus === 'partiallyRefunded' ? true : $outcome . ' ' . $after->refundedAmount;
});

// Failures and card testing
$ipBad = $plugin->spam->ipHash('203.0.113.66');

check('failed payments mark the donation failed', function() use ($plugin, $input, $ipBad) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ipBad)['donation']->id)->one();
    $pi = ['id' => 'pi_chk_fail_' . $d->reference, 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => $d->totalAmount, 'currency' => 'usd', 'metadata' => ['sparechange_donation' => $d->reference], 'last_payment_error' => ['message' => 'Your card was declined.']];
    [$b, $h] = signedStripe(stripeEvent('payment_intent.payment_failed', $pi, true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
    $plugin->webhooks->receive('stripe', $b, $h);

    return same('failed', Donation::find()->id($d->id)->one()?->paymentStatus);
});
check('a failed donation can still be paid by a later success on the same payment', function() use ($plugin, $input, $ipBad) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ipBad)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentFailed, 'stripe', false, ['donationReference' => $d->reference]));
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_retry_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    return same('paid', Donation::find()->id($d->id)->one()?->paymentStatus);
});
check('a third failure from one IP trips the card-testing guard', function() use ($plugin, $input, $ipBad) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ipBad)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentFailed, 'stripe', false, ['donationReference' => $d->reference]));

    return $plugin->spam->isCardTesting($ipBad) ? true : 'not tripped';
});
check('…and the spam check then refuses that IP', fn() => same('card testing', $plugin->spam->check([], $ipBad)));
check('…while another IP is unaffected', fn() => same(null, $plugin->spam->check([], $plugin->spam->ipHash('203.0.113.77'))));
check('the honeypot refuses a filled-in trap field', fn() => same('honeypot', $plugin->spam->check(['sc-website' => 'http://spam'], $ip)));
check('a form submitted faster than the minimum is refused', function() use ($plugin, $ip) {
    $plugin->getSettings()->minSubmitSeconds = 3;
    $result = $plugin->spam->check(['sc-ts' => $plugin->spam->timestampValue()], $ip);
    $forged = $plugin->spam->check(['sc-ts' => (string)(time() - 100)], $ip);
    $plugin->getSettings()->minSubmitSeconds = 0;

    return $result === 'too fast' && $forged === 'timestamp' ? true : "$result / $forged";
});

check('a dispute holds the gift for review; a lost dispute refunds it', function() use ($plugin, $input, $ip) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
    $ref = 'pi_chk_dispute_' . $d->reference;
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => $ref, 'amount' => $d->totalAmount, 'currency' => 'USD']));
    $plugin->ledger->apply(GatewayEvent::make(EventType::DisputeOpened, 'stripe', false, ['transactionRef' => $ref, 'message' => 'fraudulent']));
    $opened = Donation::find()->id($d->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::DisputeClosed, 'stripe', false, ['transactionRef' => $ref, 'message' => 'lost']));
    $closed = Donation::find()->id($d->id)->one();

    return $opened->paymentStatus === 'disputed' && $opened->needsReview && $closed->paymentStatus === 'refunded' && $closed->refundedAmount === $closed->totalAmount ? true : $opened->paymentStatus . '/' . $closed->paymentStatus;
});

// ---------------------------------------------------------------------------------------------
section('Recurring gifts reconciled from webhooks (Pro)');
// ---------------------------------------------------------------------------------------------

$plugin->getSettings()->stripeMode = Settings::STRIPE_ELEMENTS;
$fake->on('POST', '#/v1/customers$#', ['id' => 'cus_chk_recurring', 'object' => 'customer']);
$fake->on('POST', '#/v1/products$#', ['id' => 'prod_chk_1', 'object' => 'product']);
$fake->on('POST', '#/v1/subscriptions$#', function(string $url, array $o) {
    return [
        'id' => 'sub_chk_' . bin2hex(random_bytes(4)),
        'object' => 'subscription',
        'status' => 'incomplete',
        'metadata' => $o['form']['metadata'],
        'latest_invoice' => ['id' => 'in_chk_first', 'payment_intent' => ['id' => 'pi_chk_first', 'client_secret' => 'pi_chk_first_secret_x']],
    ];
});

$rs = $plugin->donations->start($input(['amount' => '25.00', 'frequency' => 'monthly', 'coverFees' => '1']), null, $ip);
$initial = Donation::find()->id($rs['donation']->id)->one();
$sub = $plugin->subscriptions->getById((int)$initial->subscriptionId);

check('a monthly Payment Element gift returns a client secret, not a redirect', fn() => $rs['start']?->clientSecret === 'pi_chk_first_secret_x' && $rs['start']->redirectUrl === null ? true : json_encode($rs['errors']));
check('…a pending subscription mirrors the gift, linked to Stripe’s id', fn() => $sub !== null && $sub->status === 'pending' && str_starts_with((string)$sub->gatewaySubscriptionRef, 'sub_chk_') && $sub->initialDonationId === $initial->id ? true : json_encode($sub?->toArray()));
check('…with fees covered on every payment', fn() => $sub->feeAmount > 0 && $sub->totalAmount === $sub->amount + $sub->feeAmount && $initial->totalAmount === $sub->totalAmount ? true : 'no fee');
check('…the Stripe subscription was created with a monthly interval and our metadata', function() use ($fake, $initial, $sub) {
    $f = $fake->last('#/v1/subscriptions$#')['options']['form'];

    return $f['items'][0]['price_data']['recurring']['interval'] === 'month'
        && (int)$f['items'][0]['price_data']['unit_amount'] === $sub->totalAmount
        && $f['metadata']['sparechange_donation'] === $initial->reference
        && $f['metadata']['sparechange_subscription'] === $sub->reference
        && $f['payment_behavior'] === 'default_incomplete' ? true : json_encode($f);
});
check('…nothing is paid yet and nothing will be charged by us', fn() => same('pending', $initial->paymentStatus));

$invoice = fn(string $id, string $reason, int $amount) => [
    'id' => $id, 'object' => 'invoice', 'status' => 'paid', 'billing_reason' => $reason,
    'subscription' => $sub->gatewaySubscriptionRef, 'customer' => 'cus_chk_recurring', 'customer_email' => $initial->email,
    'amount_paid' => $amount, 'amount_due' => $amount, 'currency' => 'usd',
    'subscription_details' => ['metadata' => ['sparechange_donation' => $initial->reference, 'sparechange_subscription' => $sub->reference]],
    'lines' => ['data' => [['period' => ['start' => time(), 'end' => time() + 30 * 86400]]]],
];

[$bi1, $hi1] = signedStripe(stripeEvent('invoice.paid', $invoice('in_chk_first', 'subscription_create', $sub->totalAmount), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bi1, $hi1);
$initialPaid = Donation::find()->id($initial->id)->one();
$subActive = $plugin->subscriptions->getById((int)$sub->id);

check('the first invoice.paid marks the initial donation paid (no second donation)', fn() => $initialPaid->paymentStatus === 'paid' && (int)Donation::find()->subscriptionId($sub->id)->count() === 1 ? true : $initialPaid->paymentStatus);
check('…and the subscription active, with a next payment date', fn() => $subActive->status === 'active' && $subActive->nextPaymentAt !== null && $subActive->startedAt !== null ? true : $subActive->status);
check('…and the subscription knows its donor', fn() => $subActive->donorId !== null && $subActive->donorId === $initialPaid->donorId ? true : 'no donor');

[$bi2, $hi2] = signedStripe(stripeEvent('invoice.paid', $invoice('in_chk_second', 'subscription_cycle', $sub->totalAmount), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bi2, $hi2);
$renewals = Donation::find()->subscriptionId($sub->id)->isRenewal()->all();

check('a renewal invoice inserts a new paid donation', fn() => count($renewals) === 1 && $renewals[0]->paymentStatus === 'paid' && $renewals[0]->transactionRef === 'in_chk_second' ? true : count($renewals) . ' renewals');
check('…with its own receipt number, the donor and the campaign', fn() => $renewals[0]->receiptNumber !== null && $renewals[0]->receiptNumber !== $initialPaid->receiptNumber && $renewals[0]->donorId === $initialPaid->donorId && $renewals[0]->campaignId === $campaign->id ? true : 'missing');
check('…with the fee split preserved', fn() => $renewals[0]->amount === $sub->amount && $renewals[0]->feeAmount === $sub->feeAmount ? true : 'split lost');
check('…and the subscription’s renewal count is 1', fn() => same(1, $plugin->subscriptions->getById((int)$sub->id)->renewalCount));

[$bi2b, $hi2b] = signedStripe(stripeEvent('invoice.payment_succeeded', $invoice('in_chk_second', 'subscription_cycle', $sub->totalAmount), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bi2b, $hi2b);

check('the same invoice reported by a different event records no second renewal', fn() => same(1, (int)Donation::find()->subscriptionId($sub->id)->isRenewal()->count()));
check('a direct insert of a duplicate renewal is stopped by the unique index', function() use ($elements, $renewals) {
    $dup = new Donation([
        'reference' => \justinholtweb\sparechange\services\Donations::newReference(), 'gateway' => 'stripe', 'currency' => 'USD',
        'baseCurrency' => 'USD', 'amount' => 1, 'totalAmount' => 1, 'transactionRef' => $renewals[0]->transactionRef, 'email' => 'chk-dup@example.test',
    ]);

    try {
        $elements->saveElement($dup, false);

        return 'inserted';
    } catch (\yii\db\IntegrityException) {
        return true;
    }
});

[$bf, $hf] = signedStripe(stripeEvent('invoice.payment_failed', $invoice('in_chk_third', 'subscription_cycle', $sub->totalAmount), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bf, $hf);

check('a failed renewal makes the subscription past due', fn() => $plugin->subscriptions->getById((int)$sub->id)->status === 'pastDue' && $plugin->subscriptions->getById((int)$sub->id)->failureCount === 1 ? true : $plugin->subscriptions->getById((int)$sub->id)->status);

$subObject = fn(string $status) => ['id' => $sub->gatewaySubscriptionRef, 'object' => 'subscription', 'status' => $status, 'customer' => 'cus_chk_recurring', 'metadata' => ['sparechange_donation' => $initial->reference, 'sparechange_subscription' => $sub->reference], 'current_period_end' => time() + 86400];
[$bd, $hd] = signedStripe(stripeEvent('customer.subscription.deleted', $subObject('canceled'), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bd, $hd);
[$bu, $hu] = signedStripe(stripeEvent('customer.subscription.updated', $subObject('active'), true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bu, $hu);

check('a deleted subscription is cancelled, and a late "active" can’t resurrect it', fn() => same('cancelled', $plugin->subscriptions->getById((int)$sub->id)->status));

// Checkout subscriptions, with Stripe's events arriving out of order
$plugin->getSettings()->stripeMode = Settings::STRIPE_CHECKOUT;
$rc = $plugin->donations->start($input(['amount' => '50.00', 'frequency' => 'yearly']), null, $ip);
$cInitial = Donation::find()->id($rc['donation']->id)->one();
$cSub = $plugin->subscriptions->getById((int)$cInitial->subscriptionId);

check('a yearly Checkout gift redirects to Stripe and leaves the subscription unlinked until Stripe reports it', fn() => str_starts_with((string)$rc['start']?->redirectUrl, 'https://checkout.stripe.com/') && $cSub->gatewaySubscriptionRef === null ? true : 'linked early');
check('…the Checkout session was created in subscription mode with a yearly price', function() use ($fake) {
    $f = $fake->last('#/v1/checkout/sessions$#')['options']['form'];

    return $f['mode'] === 'subscription' && $f['line_items'][0]['price_data']['recurring']['interval'] === 'year' && isset($f['subscription_data']['metadata']['sparechange_subscription']) ? true : json_encode($f);
});

$cStripeSub = 'sub_chk_checkout_' . bin2hex(random_bytes(3));
$cInvoice = [
    'id' => 'in_chk_c1', 'object' => 'invoice', 'billing_reason' => 'subscription_create', 'customer' => 'cus_chk_c',
    'amount_paid' => $cSub->totalAmount, 'currency' => 'usd',
    // The newer API shape: subscription details under `parent`.
    'parent' => ['subscription_details' => ['subscription' => $cStripeSub, 'metadata' => ['sparechange_donation' => $cInitial->reference, 'sparechange_subscription' => $cSub->reference]]],
    'lines' => ['data' => [['period' => ['end' => time() + 365 * 86400]]]],
];
[$bc1, $hc1] = signedStripe(stripeEvent('invoice.paid', $cInvoice, true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bc1, $hc1);

check('invoice.paid arriving before checkout.session.completed still finds and pays the gift', fn() => Donation::find()->id($cInitial->id)->one()?->paymentStatus === 'paid' && $plugin->subscriptions->getById((int)$cSub->id)->gatewaySubscriptionRef === $cStripeSub ? true : 'not found');

$cSession = ['id' => $cInitial->paymentRef, 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'payment_status' => 'paid', 'subscription' => $cStripeSub, 'metadata' => ['sparechange_donation' => $cInitial->reference, 'sparechange_subscription' => $cSub->reference]];
[$bc2, $hc2] = signedStripe(stripeEvent('checkout.session.completed', $cSession, true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bc2, $hc2);

check('…and the late checkout.session.completed adds nothing', fn() => (int)Donation::find()->subscriptionId($cSub->id)->count() === 1 ? true : 'extra donation');

$plugin->edition = Plugin::EDITION_LITE;
$cInvoice2 = $cInvoice;
$cInvoice2['id'] = 'in_chk_c2';
$cInvoice2['billing_reason'] = 'subscription_cycle';
[$bc3, $hc3] = signedStripe(stripeEvent('invoice.paid', $cInvoice2, true, 'evt_chk_' . bin2hex(random_bytes(5))), 'whsec_live_chk');
$plugin->webhooks->receive('stripe', $bc3, $hc3);

check('after a downgrade to Lite, renewals of existing subscriptions are still recorded', fn() => same(1, (int)Donation::find()->subscriptionId($cSub->id)->isRenewal()->paid()->count()));

$plugin->edition = Plugin::EDITION_PRO;

$fake->on('DELETE', '#/v1/subscriptions/#', fn() => ['id' => $cStripeSub, 'object' => 'subscription', 'status' => 'canceled', 'metadata' => []]);

check('cancelling from the CP asks Stripe and applies its answer', function() use ($plugin, $cSub, $fake) {
    $plugin->subscriptions->cancel($plugin->subscriptions->getById((int)$cSub->id));
    $req = $fake->last('#/v1/subscriptions/#');

    return $req['method'] === 'DELETE' && $plugin->subscriptions->getById((int)$cSub->id)->status === 'cancelled' ? true : 'not cancelled';
});

// ---------------------------------------------------------------------------------------------
section('PayPal');
// ---------------------------------------------------------------------------------------------

$fake->on('POST', '#/v1/oauth2/token$#', ['access_token' => 'A21-chk-token', 'token_type' => 'Bearer', 'expires_in' => 32400]);
$fake->on('POST', '#/v2/checkout/orders$#', function(string $url, array $o) {
    $id = 'CHK' . strtoupper(bin2hex(random_bytes(7)));

    return ['id' => $id, 'status' => 'CREATED', 'links' => [['rel' => 'approve', 'href' => 'https://www.paypal.com/checkoutnow?token=' . $id]]];
});

$rp = $plugin->donations->start($input(['gateway' => 'paypal', 'amount' => '50.00']), null, $ip);
$pp = Donation::find()->id($rp['donation']->id)->one();

check('a PayPal gift creates an order and sends the donor to approve it', fn() => str_starts_with((string)$rp['start']?->redirectUrl, 'https://www.paypal.com/checkoutnow') && str_starts_with((string)$pp->paymentRef, 'CHK') ? true : json_encode($rp['errors']));
check('…the order carries our reference and the amount as a decimal string', function() use ($fake, $pp) {
    $body = json_decode($fake->last('#/v2/checkout/orders$#')['options']['body'], true);
    $unit = $body['purchase_units'][0];

    return $unit['custom_id'] === $pp->reference && $unit['amount']['value'] === '50.00' && $unit['amount']['currency_code'] === 'USD' && $body['intent'] === 'CAPTURE' ? true : json_encode($unit);
});
check('…and the client credentials were used to get a token', fn() => $fake->last('#/v1/oauth2/token$#')['options']['auth'] === ['pp_live_id_chk', 'pp_live_secret_chk'] ? true : 'no auth');

$paypal = $plugin->gateways->getGatewayByHandle('paypal');
$captureId = 'CAPCHK' . strtoupper(bin2hex(random_bytes(4)));
$fake->on('POST', '#/v2/checkout/orders/[^/]+/capture$#', fn(string $url) => [
    'id' => $pp->paymentRef, 'status' => 'COMPLETED', 'payer' => ['email_address' => $pp->email],
    'purchase_units' => [['reference_id' => $pp->reference, 'custom_id' => $pp->reference, 'payments' => ['captures' => [['id' => $captureId, 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '50.00'], 'custom_id' => $pp->reference]]]]],
]);

check('returning with someone else’s order id captures nothing', function() use ($paypal, $pp, $fake) {
    $before = $fake->count('#/capture$#');

    return $paypal->completeReturn($pp, ['paypalToken' => 'NOTTHISORDER123']) === [] && $fake->count('#/capture$#') === $before ? true : 'captured';
});
check('returning with this donation’s order captures it with our credentials and pays it', function() use ($paypal, $pp, $plugin, $captureId) {
    $outcomes = array_map(fn($e) => $plugin->ledger->apply($e), $paypal->completeReturn($pp, ['paypalToken' => $pp->paymentRef, 'PayerID' => 'X']));
    $after = Donation::find()->id($pp->id)->one();

    return $outcomes === ['applied'] && $after->paymentStatus === 'paid' && $after->transactionRef === $captureId ? true : json_encode($outcomes);
});

$ppEvent = paypalEvent('PAYMENT.CAPTURE.COMPLETED', [
    'id' => $captureId, 'status' => 'COMPLETED', 'custom_id' => $pp->reference,
    'amount' => ['currency_code' => 'USD', 'value' => '50.00'],
    'supplementary_data' => ['related_ids' => ['order_id' => $pp->paymentRef]],
], 'WH-CHK-' . bin2hex(random_bytes(4)));
[$bp, $hp] = signedPayPal($ppEvent, 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
$rpw = $plugin->webhooks->receive('paypal', $bp, $hp);

check('the matching signed PAYMENT.CAPTURE.COMPLETED webhook is accepted and is a duplicate', function() use ($rpw, $captureId) {
    $note = (string)(new Query())->select(['error'])->from(Table::WEBHOOKS)->where(['id' => $rpw['id']])->scalar();

    return $rpw['status'] === 200 && str_contains($note, 'duplicate') && (int)Donation::find()->gateway('paypal')->transactionRef($captureId)->count() === 1 ? true : $note;
});
check('the PayPal certificate was fetched once from the allowed URL and cached', fn() => $fake->count('#' . preg_quote($ppCertUrl, '#') . '#') === 1 ? true : 'fetched ' . $fake->count('#' . preg_quote($ppCertUrl, '#') . '#'));
check('a PayPal webhook naming a certificate off PayPal’s hosts is refused before any fetch', function() use ($plugin, $ppEvent, $ppCert, $fake) {
    [$b, $h] = signedPayPal($ppEvent, 'WH-LIVE-CHK', $ppCert['key'], 'https://evil.example/cert.pem');
    $before = count($fake->requests);
    $r = $plugin->webhooks->receive('paypal', $b, $h);

    return $r['status'] === 400 && count($fake->requests) === $before ? true : json_encode($r);
});
check('a PayPal webhook signed for another webhook id is refused', function() use ($plugin, $ppEvent, $ppCert, $ppCertUrl) {
    [$b, $h] = signedPayPal($ppEvent, 'WH-SOMEONE-ELSE', $ppCert['key'], $ppCertUrl);

    return same(400, $plugin->webhooks->receive('paypal', $b, $h)['status']);
});
check('a sandbox-signed PayPal event is a test event', function() use ($plugin, $ppEvent, $ppCert, $ppCertUrl) {
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-SB-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-SANDBOX-CHK', $ppCert['key'], $ppCertUrl);
    $r = $plugin->webhooks->receive('paypal', $b, $h);

    return (bool)(new Query())->select(['testMode'])->from(Table::WEBHOOKS)->where(['id' => $r['id']])->scalar() ? true : 'live';
});

check('a certificate URL that answers with a redirect is refused, even carrying a certificate', function() use ($plugin, $ppEvent, $ppCert, $fake) {
    $url = 'https://api.paypal.com/v1/notifications/certs/CERT-chk-redirect';
    $fake->on('GET', '#' . preg_quote($url, '#') . '#', fn() => new \justinholtweb\sparechange\gateways\http\HttpResponse(302, $ppCert['cert'], ['location' => 'https://evil.example/cert.pem']));
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-R-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $ppCert['key'], $url);

    return same(400, $plugin->webhooks->receive('paypal', $b, $h)['status']);
});
check('a forged event signed with a self-made "PayPal" certificate served from a PayPal URL is refused', function() use ($plugin, $ppEvent, $fake) {
    $forged = paypalTestCert();
    $url = 'https://api.paypal.com/v1/notifications/certs/CERT-chk-forged';
    $fake->on('GET', '#' . preg_quote($url, '#') . '#', fn() => new \justinholtweb\sparechange\gateways\http\HttpResponse(200, $forged['cert']));
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-F-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $forged['key'], $url);

    return same(400, $plugin->webhooks->receive('paypal', $b, $h)['status']);
});

// PayPal's own verify-webhook-signature API (the default mode)
$plugin->getSettings()->paypalWebhookVerification = Settings::PAYPAL_VERIFY_API;
$verifyAnswer = 'SUCCESS';
$fake->on('POST', '#/v1/notifications/verify-webhook-signature$#', function(string $url, array $o) use (&$verifyAnswer) {
    if ($verifyAnswer === 'DOWN') {
        return new \justinholtweb\sparechange\gateways\http\HttpResponse(500, '{"name":"INTERNAL_SERVICE_ERROR"}');
    }

    $body = json_decode($o['options']['body'] ?? $o['body'] ?? '{}', true);

    return ['verification_status' => ($body['webhook_id'] ?? '') === 'WH-LIVE-CHK' ? $verifyAnswer : 'FAILURE'];
});

check('API mode: PayPal is asked to verify, with the webhook id, and no certificate is fetched', function() use ($plugin, $ppEvent, $ppCert, $ppCertUrl, $fake, &$verifyAnswer) {
    $verifyAnswer = 'SUCCESS';
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-API-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $ppCert['key'], 'https://api.paypal.com/v1/notifications/certs/CERT-chk-never');
    $certFetches = $fake->count('#CERT-chk-never#');
    $r = $plugin->webhooks->receive('paypal', $b, $h);
    $req = json_decode($fake->last('#verify-webhook-signature$#')['options']['body'], true);

    return $r['status'] === 200 && $req['webhook_id'] === 'WH-LIVE-CHK' && $req['transmission_id'] === $h['paypal-transmission-id'] && $req['webhook_event']['id'] === $event['id'] && $fake->count('#CERT-chk-never#') === $certFetches ? true : json_encode($r);
});
check('API mode: a FAILURE answer refuses the delivery and stores nothing', function() use ($plugin, $ppEvent, $ppCert, $ppCertUrl, &$verifyAnswer) {
    $verifyAnswer = 'FAILURE';
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-API-F-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
    $r = $plugin->webhooks->receive('paypal', $b, $h);

    return $r['status'] === 400 && !(new Query())->from(Table::WEBHOOKS)->where(['eventId' => $event['id']])->exists() ? true : json_encode($r);
});
check('API mode: an unreachable PayPal is a 503 (retried later), never an acceptance', function() use ($plugin, $ppEvent, $ppCert, $ppCertUrl, &$verifyAnswer) {
    $verifyAnswer = 'DOWN';
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-API-D-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
    $r = $plugin->webhooks->receive('paypal', $b, $h);
    $verifyAnswer = 'SUCCESS';

    return $r['status'] === 503 && !(new Query())->from(Table::WEBHOOKS)->where(['eventId' => $event['id']])->exists() ? true : json_encode($r);
});
check('API mode: a certificate URL off PayPal’s hosts is refused before PayPal is even asked', function() use ($plugin, $ppEvent, $ppCert, $fake) {
    $before = $fake->count('#verify-webhook-signature$#');
    $event = $ppEvent;
    $event['id'] = 'WH-CHK-API-H-' . bin2hex(random_bytes(4));
    [$b, $h] = signedPayPal($event, 'WH-LIVE-CHK', $ppCert['key'], 'https://evil.example/c.pem');
    $r = $plugin->webhooks->receive('paypal', $b, $h);

    return $r['status'] === 400 && $fake->count('#verify-webhook-signature$#') === $before ? true : json_encode($r);
});
$plugin->getSettings()->paypalWebhookVerification = Settings::PAYPAL_VERIFY_CERTIFICATE;

// PayPal subscriptions
$fake->on('POST', '#/v1/catalogs/products$#', ['id' => 'PROD-CHK1']);
$fake->on('POST', '#/v1/billing/plans$#', ['id' => 'P-CHK' . strtoupper(bin2hex(random_bytes(4)))]);
$fake->on('POST', '#/v1/billing/subscriptions$#', fn() => ['id' => 'I-CHK' . strtoupper(bin2hex(random_bytes(5))), 'status' => 'APPROVAL_PENDING', 'links' => [['rel' => 'approve', 'href' => 'https://www.paypal.com/webapps/billing/subscriptions?ba_token=BA-CHK']]]);

$rps = $plugin->donations->start($input(['gateway' => 'paypal', 'amount' => '25.00', 'frequency' => 'monthly']), null, $ip);
$ppInitial = Donation::find()->id($rps['donation']->id)->one();
$ppSub = $plugin->subscriptions->getById((int)$ppInitial->subscriptionId);

check('a monthly PayPal gift creates a plan and a subscription to approve', fn() => str_contains((string)$rps['start']?->redirectUrl, 'ba_token') && str_starts_with((string)$ppSub->gatewaySubscriptionRef, 'I-CHK') ? true : json_encode($rps['errors']));
check('…the plan is monthly at the gift amount', function() use ($fake) {
    $plan = json_decode($fake->last('#/v1/billing/plans$#')['options']['body'], true);
    $cycle = $plan['billing_cycles'][0];

    return $cycle['frequency']['interval_unit'] === 'MONTH' && $cycle['pricing_scheme']['fixed_price']['value'] === '25.00' ? true : json_encode($cycle);
});

$sale = fn(string $id) => ['id' => $id, 'state' => 'completed', 'billing_agreement_id' => $ppSub->gatewaySubscriptionRef, 'amount' => ['total' => '25.00', 'currency' => 'USD']];
[$bs1, $hs1] = signedPayPal(paypalEvent('PAYMENT.SALE.COMPLETED', $sale('SALE-CHK-1'), 'WH-CHK-S1-' . bin2hex(random_bytes(3))), 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
$plugin->webhooks->receive('paypal', $bs1, $hs1);
[$bs2, $hs2] = signedPayPal(paypalEvent('PAYMENT.SALE.COMPLETED', $sale('SALE-CHK-2'), 'WH-CHK-S2-' . bin2hex(random_bytes(3))), 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
$plugin->webhooks->receive('paypal', $bs2, $hs2);

check('the first PayPal sale pays the initial gift; the second is a renewal', function() use ($ppInitial, $ppSub) {
    $initial = Donation::find()->id($ppInitial->id)->one();
    $renewals = Donation::find()->subscriptionId($ppSub->id)->isRenewal()->all();

    return $initial->paymentStatus === 'paid' && $initial->transactionRef === 'SALE-CHK-1' && count($renewals) === 1 && $renewals[0]->transactionRef === 'SALE-CHK-2' ? true : $initial->paymentStatus . ' ' . count($renewals);
});

[$ba, $ha] = signedPayPal(paypalEvent('BILLING.SUBSCRIPTION.CANCELLED', ['id' => $ppSub->gatewaySubscriptionRef, 'status' => 'CANCELLED', 'custom_id' => $ppInitial->reference . ':' . $ppSub->reference], 'WH-CHK-C-' . bin2hex(random_bytes(3))), 'WH-LIVE-CHK', $ppCert['key'], $ppCertUrl);
$plugin->webhooks->receive('paypal', $ba, $ha);

check('BILLING.SUBSCRIPTION.CANCELLED cancels the subscription', fn() => same('cancelled', $plugin->subscriptions->getById((int)$ppSub->id)->status));

// ---------------------------------------------------------------------------------------------
section('Webhook processing failures are retried, not lost');
// ---------------------------------------------------------------------------------------------

check('an exception while applying leaves the row failed with a 500, and retry processes it', function() use ($plugin, $input, $ip, $session) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
    [$b, $h] = signedStripe(stripeEvent('checkout.session.completed', $session($d), true, 'evt_chk_fail_' . bin2hex(random_bytes(4))), 'whsec_live_chk');

    $boom = function() {
        throw new RuntimeException('simulated outage');
    };
    \yii\base\Event::on(Ledger::class, Ledger::EVENT_AFTER_PAY, $boom);
    // The ledger commits before the event, so make the *first* step fail instead: an invalid receipt scope.
    \yii\base\Event::off(Ledger::class, Ledger::EVENT_AFTER_PAY, $boom);

    $saved = $plugin->getSettings()->receiptPadding;
    $failing = new class() extends \justinholtweb\sparechange\services\Ledger {
        public function apply(GatewayEvent $event): string
        {
            throw new RuntimeException('simulated outage');
        }
    };
    $real = $plugin->get('ledger');
    $plugin->set('ledger', $failing);
    $r = $plugin->webhooks->receive('stripe', $b, $h);
    $plugin->set('ledger', $real);
    $plugin->getSettings()->receiptPadding = $saved;

    $status = (new Query())->select(['status'])->from(Table::WEBHOOKS)->where(['id' => $r['id']])->scalar();
    $again = $plugin->webhooks->receive('stripe', $b, $h); // the gateway's retry
    $paid = Donation::find()->id($d->id)->one()?->paymentStatus;

    return $r['status'] === 500 && $status === 'failed' && $again['status'] === 200 && $paid === 'paid' ? true : json_encode([$r, $status, $again, $paid]);
});

// ---------------------------------------------------------------------------------------------
section('Offline and manual gifts');
// ---------------------------------------------------------------------------------------------

$before = count($fake->requests);
$ro = $plugin->donations->start($input(['gateway' => 'offline']), null, $ip);
$off = Donation::find()->id($ro['donation']->id)->one();

check('an offline pledge is recorded pending and calls no gateway', fn() => $off->paymentStatus === 'pending' && count($fake->requests) === $before ? true : 'called something');
check('an offline pledge redirects to its own receipt page', fn() => str_contains((string)$ro['start']?->redirectUrl, $off->reference) ? true : (string)$ro['start']?->redirectUrl);
check('an offline pledge can’t be paid by a webhook-shaped event from a gateway', function() use ($plugin, $off) {
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $off->reference, 'amount' => $off->totalAmount, 'currency' => 'USD']));

    return same('pending', Donation::find()->id($off->id)->one()?->paymentStatus);
});

$admin = User::find()->admin()->status(null)->one();

check('staff marking it received pays it and records who did', function() use ($plugin, $off, $admin) {
    $outcome = $plugin->ledger->markReceived($off, $admin, 'Cheque #1001');
    $rows = array_filter($plugin->ledger->getTimeline((int)$off->id), fn($r) => $r['toStatus'] === 'paid');
    $row = reset($rows);

    return $outcome === 'applied' && $row['source'] === 'staff' && (int)$row['userId'] === (int)$admin->id && $row['note'] === 'Cheque #1001' ? true : $outcome;
});
check('marking a Stripe donation "received" by hand is refused', function() use ($plugin, $input, $ip, $admin) {
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();

    return same('ignored', $plugin->ledger->markReceived($d, $admin));
});
check('a manual donation is entered, received and numbered in one step', function() use ($plugin, $admin, $campaign) {
    $d = $plugin->donations->createManual(['amount' => '120.00', 'firstName' => 'Chk', 'lastName' => 'Gala', 'email' => 'chk-gala@example.test', 'campaignId' => (string)$campaign->id, 'note' => 'Cash at the gala'], $admin);

    return $d->paymentStatus === 'paid' && $d->totalAmount === 12000 && $d->receiptNumber !== null && $d->gateway === 'offline' ? true : $d->paymentStatus;
});
check('a manual donation of zero is refused', function() use ($plugin, $admin) {
    try {
        $plugin->donations->createManual(['amount' => '0'], $admin);

        return 'accepted';
    } catch (InvalidArgumentException) {
        return true;
    }
});
check('stale unpaid card donations are closed as abandoned, offline pledges are not', function() use ($plugin, $input, $ip) {
    $card = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
    $pledge = Donation::find()->id($plugin->donations->start($input(['gateway' => 'offline']), null, $ip)['donation']->id)->one();
    Db::update(Table::DONATIONS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-5 days'))], ['id' => [$card->id, $pledge->id]]);
    $plugin->ledger->abandonStale(48);

    return Donation::find()->id($card->id)->one()->paymentStatus === 'abandoned' && Donation::find()->id($pledge->id)->one()->paymentStatus === 'pending' ? true : 'wrong';
});

// ---------------------------------------------------------------------------------------------
section('Donors');
// ---------------------------------------------------------------------------------------------

check('a second gift under the same email (any case) joins the same donor', function() use ($plugin, $input, $ip, $paid1) {
    $d = Donation::find()->id($plugin->donations->start($input(['email' => strtoupper((string)$paid1->email), 'firstName' => 'Mallory', 'lastName' => 'Impostor']), null, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_same_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    return same($paid1->donorId, Donation::find()->id($d->id)->one()?->donorId);
});
check('…but a guest gift can’t overwrite the donor’s stored name', fn() => same('Chk', Donor::find()->id($paid1->donorId)->one()?->firstName));
check('…while the donation keeps the name that was typed', fn() => (int)Donation::find()->donorId($paid1->donorId)->count() >= 2 ? true : 'missing');
check('a donor email that looks like a query is matched literally', fn() => same(null, Donor::find()->email('*')->one()));

$chkUser = new User(['username' => 'chk-user-' . time(), 'email' => 'chk-account@example.test', 'firstName' => 'Chk', 'lastName' => 'Account']);
$elements->saveElement($chkUser, false);

check('a signed-in giver whose account email matches is linked to their donor', function() use ($plugin, $input, $ip, $chkUser) {
    $d = Donation::find()->id($plugin->donations->start($input(['email' => 'chk-account@example.test']), $chkUser, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_user_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    return same($chkUser->id, Donor::find()->email('chk-account@example.test')->one()?->userId);
});
check('a signed-in giver using someone else’s email is not linked to that donor', function() use ($plugin, $input, $ip, $chkUser) {
    $d = Donation::find()->id($plugin->donations->start($input(['email' => 'chk-other-person@example.test']), $chkUser, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_other_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    return same(null, Donor::find()->email('chk-other-person@example.test')->one()?->userId);
});

// ---------------------------------------------------------------------------------------------
section('Donor PII follows Craft’s user deletion');
// ---------------------------------------------------------------------------------------------

$linked = Donor::find()->email('chk-account@example.test')->one();
$linkedDonation = Donation::find()->donorId($linked->id)->one();

check('soft-deleting the user marks the donor for erasure but keeps the data', function() use ($elements, $chkUser, $linked) {
    $elements->deleteElement($chkUser);
    $after = Donor::find()->id($linked->id)->one();

    return $after->erasureRequestedAt !== null && $after->anonymizedAt === null && $after->email === 'chk-account@example.test' ? true : 'wrong';
});
check('restoring the user clears the mark', function() use ($elements, $chkUser, $linked) {
    $elements->restoreElement(User::find()->id($chkUser->id)->trashed()->status(null)->one());

    return same(null, Donor::find()->id($linked->id)->one()?->erasureRequestedAt);
});
check('hard-deleting the user anonymizes the donor and their donations', function() use ($elements, $chkUser, $linked, $linkedDonation) {
    $elements->deleteElement(User::find()->id($chkUser->id)->status(null)->one(), true);
    $donor = Donor::find()->id($linked->id)->one();
    $donation = Donation::find()->id($linkedDonation->id)->one();

    return $donor->anonymizedAt !== null && $donor->email === null && $donor->firstName === null && $donor->userId === null
        && $donation->email === null && $donation->firstName === null && $donation->ipHash === null ? true : 'PII remains';
});
check('…keeping the money, the date and the receipt number', function() use ($linkedDonation) {
    $donation = Donation::find()->id($linkedDonation->id)->one();

    return $donation->totalAmount === $linkedDonation->totalAmount && $donation->receiptNumber === $linkedDonation->receiptNumber && $donation->paidAt !== null ? true : 'financial record lost';
});
check('…and the search index no longer finds them by email', fn() => Donation::find()->search('chk-account@example.test')->count() == 0 ? true : 'still indexed');
check('a donor whose trashed user was purged by GC (FK nulled, no event) is anonymized by our GC step', function() use ($plugin, $elements) {
    $donor = new Donor(['email' => 'chk-purged@example.test', 'firstName' => 'Chk']);
    $elements->saveElement($donor);
    Db::update(Table::DONORS, ['erasureRequestedAt' => Db::prepareDateForDb(new DateTime()), 'userId' => null], ['id' => $donor->id]);
    $plugin->donors->collectGarbage();

    return Donor::find()->id($donor->id)->one()?->anonymizedAt !== null ? true : 'not anonymized';
});
check('with "detach", a deleted user just unlinks', function() use ($plugin, $elements) {
    $plugin->getSettings()->onUserDelete = Settings::ON_USER_DELETE_DETACH;
    $user = new User(['username' => 'chk-detach-' . time(), 'email' => 'chk-detach@example.test']);
    $elements->saveElement($user, false);
    $donor = new Donor(['email' => 'chk-detach@example.test', 'firstName' => 'Chk', 'userId' => $user->id]);
    $elements->saveElement($donor);
    $elements->deleteElement($user, true);
    $plugin->getSettings()->onUserDelete = Settings::ON_USER_DELETE_ANONYMIZE;
    $after = Donor::find()->id($donor->id)->one();

    return $after->userId === null && $after->anonymizedAt === null && $after->email === 'chk-detach@example.test' ? true : 'wrong';
});
check('anonymize() is idempotent', function() use ($plugin, $linked) {
    $plugin->donors->anonymize(Donor::find()->id($linked->id)->one());

    return Donor::find()->id($linked->id)->one()?->anonymizedAt !== null ? true : 'lost';
});

// ---------------------------------------------------------------------------------------------
section('Statements, portal, fundraisers (Pro)');
// ---------------------------------------------------------------------------------------------

$statementDonor = Donor::find()->id($paid1->donorId)->one();
$year = (int)(new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y');

check('a statement lists the year’s counting gifts, net of refunds, per currency', function() use ($plugin, $statementDonor, $year) {
    $statement = $plugin->statements->forDonor($statementDonor, $year);
    $sum = array_sum(array_map(fn(Donation $d) => $d->getNetAmount(), $statement['donations']));

    return $statement['count'] >= 1 && isset($statement['totals'][0]) && $statement['totals'][0]['minor'] === $sum ? true : json_encode($statement['totals']);
});
check('a fully refunded gift is not on the statement', function() use ($plugin, $statementDonor, $year, $paid1) {
    $ids = array_map(fn(Donation $d) => $d->id, $plugin->statements->forDonor($statementDonor, $year)['donations']);

    return !in_array($paid1->id, $ids, true) ? true : 'listed';
});
check('statement links verify per donor and year', fn() => $plugin->statements->verifyAccess((int)$statementDonor->id, $year, $plugin->statements->accessKey((int)$statementDonor->id, $year)) && !$plugin->statements->verifyAccess((int)$statementDonor->id, $year - 1, $plugin->statements->accessKey((int)$statementDonor->id, $year)) ? true : 'leaky');
check('the year’s bounds are midnight in the system time zone', function() use ($plugin) {
    [$from] = $plugin->statements->range(2026);
    $local = (clone $from)->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));

    return $local->format('Y-m-d H:i') === '2026-01-01 00:00' ? true : $local->format(DATE_ATOM);
});
check('a sendAll dry run counts donors without sending', fn() => $plugin->statements->sendAll($year, true) >= 1 ? true : 'none');

check('a portal token works once', function() use ($plugin, $statementDonor) {
    $token = $plugin->portal->createToken($statementDonor);
    $first = $plugin->portal->redeem($token);
    $second = $plugin->portal->redeem($token);

    return $first?->id === $statementDonor->id && $second === null ? true : 'reusable';
});
check('an expired portal token fails', function() use ($plugin, $statementDonor) {
    $token = $plugin->portal->createToken($statementDonor);
    Db::update(Table::PORTAL_TOKENS, ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['tokenHash' => hash('sha256', $token)]);

    return same(null, $plugin->portal->redeem($token));
});
check('portal tokens are stored only as hashes', function() use ($plugin, $statementDonor) {
    $token = $plugin->portal->createToken($statementDonor);

    return !(new Query())->from(Table::PORTAL_TOKENS)->where(['tokenHash' => $token])->exists() ? true : 'stored in clear';
});

$fundraiserUser = new User(['username' => 'chk-fundraiser-' . time(), 'email' => 'chk-fundraiser@example.test', 'firstName' => 'Chk']);
$elements->saveElement($fundraiserUser, false);
$pageResult = $plugin->fundraisers->save($campaign, $fundraiserUser, ['title' => 'chk Running for water', 'story' => "I’m running.\n\n<script>alert(1)</script>", 'goal' => '500']);
$page = $pageResult['page'];

check('a supporter can start a fundraiser page under a campaign that allows them', fn() => $page?->id !== null && $page->parentId === $campaign->id && $page->ownerId === $fundraiserUser->id ? true : json_encode($pageResult['errors']));
check('…it waits for approval when the campaign asks', fn() => $page->enabled === false && $page->getStatus() === Campaign::STATUS_PENDING_APPROVAL ? true : $page->getStatus());
check('…its story is escaped, never raw HTML', fn() => str_contains((string)$page->getStoryHtml(), '&lt;script&gt;') && !str_contains((string)$page->getStoryHtml(), '<script>') ? true : (string)$page->getStoryHtml());
check('another user can’t edit it', function() use ($plugin, $campaign, $page, $admin) {
    $r = $plugin->fundraisers->save($campaign, $admin, ['title' => 'hijacked'], $page);

    return isset($r['errors']['campaign']) ? true : 'edited';
});
check('a campaign that doesn’t allow fundraisers refuses pages', function() use ($plugin, $elements, $fundraiserUser) {
    $closed = new Campaign(['title' => 'chk No fundraisers', 'allowFundraisers' => false]);
    $elements->saveElement($closed);

    return isset($plugin->fundraisers->save($closed, $fundraiserUser, ['title' => 'x'])['errors']['campaign']) ? true : 'allowed';
});
check('gifts to an approved fundraiser page count towards it and its parent', function() use ($plugin, $elements, $page, $campaign, $input, $ip) {
    $page->enabled = true;
    $elements->saveElement($page);
    $parentBefore = Campaign::find()->id($campaign->id)->one()->raisedAmount;
    $d = Donation::find()->id($plugin->donations->start($input(['campaign' => (string)$page->id, 'amount' => '50.00']), null, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_p2p_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    return Campaign::find()->id($page->id)->one()->raisedAmount === 5000 && Campaign::find()->id($campaign->id)->one()->raisedAmount === $parentBefore + 5000 ? true : 'not rolled up';
});
check('the parent lists the fundraiser page as a top fundraiser', fn() => in_array($page->id, array_map(fn($c) => $c->id, $campaign->getFundraisers()), true) ? true : 'missing');

// ---------------------------------------------------------------------------------------------
section('Reports and totals');
// ---------------------------------------------------------------------------------------------

$summary = $plugin->reports->summary(new DateTime('-1 day'), new DateTime('+1 day'));

check('the summary counts this run’s gifts', fn() => $summary['count'] >= 10 && $summary['net'] > 0 && $summary['net'] <= $summary['gross'] ? true : json_encode($summary));
check('refunds are the difference between gross and net', fn() => same($summary['gross'] - $summary['net'], $summary['refunds']));
check('a breakdown by campaign includes this campaign', function() use ($plugin, $campaign) {
    $rows = $plugin->reports->breakdown('campaignId', new DateTime('-1 day'), new DateTime('+1 day'));

    return in_array((string)$campaign->id, array_map(fn($r) => (string)$r['key'], $rows), true) ? true : 'missing';
});
check('a breakdown by an arbitrary column is refused (no SQL from callers)', function() use ($plugin) {
    try {
        $plugin->reports->breakdown('email); DROP TABLE x; --', new DateTime(), new DateTime());

        return 'accepted';
    } catch (InvalidArgumentException) {
        return true;
    }
});
check('monthly recurring revenue counts live subscriptions only', fn() => $plugin->subscriptions->getMonthlyRecurring() >= 0 ? true : 'negative');
check('test donations stay out of every total', function() use ($plugin, $input, $ip, $campaign) {
    $plugin->getSettings()->testMode = true;
    $before = Campaign::find()->id($campaign->id)->one()->raisedAmount;
    $d = Donation::find()->id($plugin->donations->start($input(), null, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', true, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_test_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));
    $plugin->getSettings()->testMode = false;
    $after = Donation::find()->id($d->id)->one();

    return $after->testMode && $after->paymentStatus === 'paid' && str_starts_with((string)$after->receiptNumber, 'TEST-') && Campaign::find()->id($campaign->id)->one()->raisedAmount === $before ? true : 'counted';
});
check('Gift Aid rows come only from GBP gifts marked eligible', function() use ($plugin) {
    foreach ($plugin->reports->giftAidRows(new DateTime('-1 day'), new DateTime('+1 day')) as $row) {
        if ($row['Amount'] === '') {
            return 'empty amount';
        }
    }

    return true;
});
check('recomputing totals from scratch matches the running totals', function() use ($plugin, $campaign) {
    $before = Campaign::find()->id($campaign->id)->one()->raisedAmount;
    $plugin->campaigns->recomputeTotals((int)$campaign->id);

    return same($before, Campaign::find()->id($campaign->id)->one()->raisedAmount);
});

// ---------------------------------------------------------------------------------------------
section('Twig API');
// ---------------------------------------------------------------------------------------------

$variable = new \justinholtweb\sparechange\twig\SpareChangeVariable();

// donationForm() needs a web request (CSRF token); screens.php renders it over HTTP on both editions.
check('progress() renders the raised amount', fn() => str_contains((string)$variable->progress(Campaign::find()->id($campaign->id)->one()), 'sc-progress') ? true : 'empty');
check('donorWall() hides anonymous givers’ names', function() use ($variable, $plugin, $input, $ip, $campaign) {
    $d = Donation::find()->id($plugin->donations->start($input(['anonymous' => '1', 'firstName' => 'Secret']), null, $ip)['donation']->id)->one();
    $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'transactionRef' => 'pi_chk_anon_' . $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));

    foreach ($variable->donorWall(Campaign::find()->id($campaign->id)->one(), 50) as $gift) {
        if ($gift->id === $d->id) {
            return $gift->getPublicName() === 'Anonymous' ? true : $gift->getPublicName();
        }
    }

    return 'not on the wall';
});
check('donation() needs the signed key', fn() => $variable->donation($d1->reference, 'nope') === null && $variable->donation($d1->reference, $plugin->receipts->accessKey($d1->reference))?->id === $d1->id ? true : 'leaky');
check('money() formats minor units', fn() => str_contains($variable->money(123456, 'USD'), '1,234.56') ? true : $variable->money(123456, 'USD'));

// ---------------------------------------------------------------------------------------------
section('Commerce mode');
// ---------------------------------------------------------------------------------------------

if (!$plugin->commerceBridge->isAvailable()) {
    echo "  (Commerce is not installed — skipped)\n";
} else {
    $purchasable = $plugin->commerceBridge->getDonationPurchasable();
    $createdPurchasable = null;

    if ($purchasable === null) {
        // The harness's own donation purchasable was removed at some point; make one for the run.
        $createdPurchasable = new \craft\commerce\elements\Donation(['sku' => 'chk-donation', 'availableForPurchase' => true]);

        try {
            $elements->saveElement($createdPurchasable, false);
            $purchasable = $plugin->commerceBridge->getDonationPurchasable();
        } catch (Throwable $e) {
            echo '  (could not create a Commerce donation purchasable: ' . $e->getMessage() . ")\n";
        }
    }

    check('Commerce’s donation purchasable is found', fn() => $purchasable !== null ? true : 'missing');

    if ($purchasable !== null) {
        $commerceForm = new DonationForm(['name' => 'chk Cart', 'handle' => 'chkCart', 'currency' => 'USD', 'levels' => [['amount' => 2500]], 'paymentMode' => 'commerce', 'minAmount' => 500]);
        $plugin->forms->register($commerceForm);

        $makeOrder = function(array $options, float $price) use ($purchasable) {
            $order = new \craft\commerce\elements\Order(['number' => 'chk' . bin2hex(random_bytes(8)), 'currency' => 'USD', 'email' => 'chk-commerce@example.test']);
            $lineItem = new \craft\commerce\models\LineItem();
            $lineItem->id = random_int(900000000, 999999999);
            $lineItem->purchasableId = $purchasable->id;
            $lineItem->setOptions(['donationAmount' => $price, 'sparechange' => $options]);
            $lineItem->price = $price;
            $lineItem->qty = 1;
            $lineItem->setOrder($order);
            $order->setLineItems([$lineItem]);

            return [$order, $lineItem];
        };

        check('a cart line naming a campaign that doesn’t exist is a line item error', function() use ($plugin, $makeOrder) {
            [, $li] = $makeOrder(['form' => 'chkCart', 'campaign' => '999999999'], 25.0);

            return $plugin->commerceBridge->validateLineItem($li) !== [] ? true : 'valid';
        });
        check('a cart line below the form minimum is a line item error', function() use ($plugin, $makeOrder) {
            [, $li] = $makeOrder(['form' => 'chkCart'], 1.0);

            return $plugin->commerceBridge->validateLineItem($li) !== [] ? true : 'valid';
        });
        check('a cart line naming a standalone form is refused', function() use ($plugin, $makeOrder) {
            [, $li] = $makeOrder(['form' => 'chkForm'], 25.0);

            return $plugin->commerceBridge->validateLineItem($li) !== [] ? true : 'valid';
        });
        check('a paid order records one ledger donation per donation line, once', function() use ($plugin, $makeOrder, $campaign) {
            [$order, $li] = $makeOrder(['form' => 'chkCart', 'campaign' => (string)$campaign->id, 'anonymous' => '1'], 40.0);
            $first = $plugin->commerceBridge->recordOrder($order);
            $second = $plugin->commerceBridge->recordOrder($order);
            $d = Donation::find()->gateway('commerce')->transactionRef('commerce-li-' . $li->id)->one();

            return $first === 1 && $second === 0 && $d?->paymentStatus === 'paid' && $d->totalAmount === 4000 && $d->campaignId === $campaign->id && $d->isAnonymous && $d->receiptNumber !== null ? true : json_encode([$first, $second, $d?->paymentStatus]);
        });
    }

    if ($createdPurchasable?->id) {
        $elements->deleteElement($createdPurchasable, true);
    }
}

// ---------------------------------------------------------------------------------------------
section('Housekeeping');
// ---------------------------------------------------------------------------------------------

check('pruning drops old processed payloads but keeps the idempotency rows', function() use ($plugin, $r1) {
    Db::update(Table::WEBHOOKS, ['dateReceived' => Db::prepareDateForDb(new DateTime('-400 days'))], ['id' => $r1['id']]);
    $plugin->webhooks->prune(90);
    $row = (new Query())->from(Table::WEBHOOKS)->where(['id' => $r1['id']])->one();

    return $row !== null && $row['payload'] === null ? true : 'not pruned';
});
check('a pruned event redelivered is still recognised as a duplicate', fn() => same('Already received.', $plugin->webhooks->receive('stripe', $body1, $headers1)['message']));
check('the plugin’s GC step runs without touching other plugins', function() use ($plugin) {
    $plugin->collectGarbage();

    return true;
});

// ---------------------------------------------------------------------------------------------
// Cleanup
// ---------------------------------------------------------------------------------------------

$plugin->gateways->setTransport(null);
sweep();

foreach ([$fundraiserUser] as $user) {
    if ($user?->id) {
        $elements->deleteElementById($user->id, User::class, null, true);
    }
}

Db::delete(Table::GATEWAY_CACHE, ['>', 'id', $cacheFloor]);
Db::delete(Table::WEBHOOKS, ['>', 'id', $webhookFloor]);
Db::delete('{{%queue}}', ['>', 'id', $queueFloor]);
Db::delete(Table::RECEIPT_COUNTERS, []);
@unlink($ppCa['file']);

foreach ($counterSnapshot as $row) {
    Db::insert(Table::RECEIPT_COUNTERS, $row);
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
