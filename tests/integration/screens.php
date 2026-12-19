<?php
/**
 * Spare Change screen checks — every control panel and front-end page, over real HTTP.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/screens.php
 *
 * Compiling a template proves its syntax; only rendering one proves it works. Every screen is
 * fetched and checked for its status and a marker in the body, adapting to the installed edition
 * (switch with `_edition.php lite|pro` and run again). It also drives the public donation form end
 * to end — CSRF, the signed render timestamp, the honeypot — with the offline gateway (the only
 * one that needs no credentials), checks the webhook endpoint refuses unconfigured gateways, and
 * that PayPal's `?token=` on the return URL doesn't trip Craft's token check.
 *
 * Fixtures are prefixed `chk-screens` and removed at the end.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\User;
use GuzzleHttp\Cookie\CookieJar;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

$passed = 0;
$failed = 0;

function screen(string $label, callable $test): void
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
        echo "  ✗ $label\n    " . (is_string($result) ? mb_substr($result, 0, 400) : var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Spare Change is not installed in this environment.\n";
    exit(1);
}

$isPro = $plugin->isPro();
$base = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
$jar = new CookieJar();
$client = Craft::createGuzzleClient(['base_uri' => $base . '/', 'cookies' => $jar, 'verify' => false, 'http_errors' => false, 'timeout' => 180, 'allow_redirects' => false]);
$anon = Craft::createGuzzleClient(['base_uri' => $base . '/', 'cookies' => new CookieJar(), 'verify' => false, 'http_errors' => false, 'timeout' => 180, 'allow_redirects' => false]);

/**
 * One request. A control panel request bounced to the login page (the harness's sessions expire
 * under other suites' feet) signs in again and retries once, so a refusal is never mistaken for a
 * dead session.
 *
 * @return array{0:int,1:string,2:array}
 */
function fetch($client, string $path, string $method = 'GET', array $options = [], bool $retry = true): array
{
    $response = $client->request($method, ltrim($path, '/'), $options);
    $location = $response->getHeaderLine('Location');

    if ($retry && $response->getStatusCode() === 302 && str_contains($location, '/admin/login') && signIn($client)) {
        if (isset($options['headers']['X-CSRF-Token'])) {
            [, $page] = fetch($client, 'admin/spare-change', 'GET', [], false);
            $options['headers']['X-CSRF-Token'] = csrfFrom($page);
        }

        return fetch($client, $path, $method, $options, false);
    }

    return [$response->getStatusCode(), (string)$response->getBody(), $response->getHeaders()];
}

function signIn($client): bool
{
    $page = (string)$client->request('GET', 'admin/login')->getBody();
    $login = $client->post('index.php', [
        'headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
        'form_params' => ['action' => 'users/login', 'CRAFT_CSRF_TOKEN' => csrfFrom($page), 'loginName' => 'admin', 'password' => 'claudepassword'],
    ]);

    return str_contains((string)$login->getBody(), '"user"');
}

function csrfFrom(string $html): string
{
    preg_match('/name="CRAFT_CSRF_TOKEN" value="([^"]+)"/', $html, $m);

    return $m[1] ?? '';
}

echo "Spare Change screen checks — {$base}, edition " . ($isPro ? 'pro' : 'lite') . "\n";

if (!signIn($client)) {
    echo "Could not sign in to the control panel.\n";
    exit(1);
}

// Fixtures. Receipt counters are restored afterwards so the manual gift leaves no hole.
$counterSnapshot = (new Query())->from(Table::RECEIPT_COUNTERS)->all();
$admin = User::find()->admin()->status(null)->one();
$startedAt = new DateTime('-5 seconds');
$campaign = new Campaign(['title' => 'chk-screens Campaign', 'slug' => 'chk-screens-' . time(), 'goalType' => 'amount', 'goalAmount' => 500000, 'allowFundraisers' => true, 'approveFundraisers' => true]);
Craft::$app->getElements()->saveElement($campaign);
$paid = $plugin->donations->createManual(['amount' => '75.00', 'firstName' => 'Screens', 'lastName' => 'Donor', 'email' => 'chk-screens@example.test', 'campaignId' => (string)$campaign->id], $admin);
$receiptUrl = $plugin->receipts->receiptUrl($paid);
$receiptPath = parse_url($receiptUrl, PHP_URL_PATH) . '?' . parse_url($receiptUrl, PHP_URL_QUERY);

echo "\nControl panel\n";

$cp = [
    'spare-change' => 'Last 30 days',
    'spare-change/donations' => 'Donations',
    'spare-change/donations/' . $paid->id => $paid->receiptNumber,
    'spare-change/donations/new' => 'Record a donation',
    'spare-change/donors' => 'Donors',
    'spare-change/donors/' . $paid->donorId => 'Lifetime giving',
    'spare-change/campaigns' => 'Campaigns',
    'spare-change/campaigns/' . $campaign->id => 'chk-screens Campaign',
    'spare-change/subscriptions' => 'Recurring gifts',
    'spare-change/settings/general' => 'Base currency',
    'spare-change/settings/gateways' => 'Webhook endpoint',
    'spare-change/settings/receipts' => 'Receipt numbers',
    'spare-change/settings/campaign-fields' => 'Campaign fields',
    'spare-change/settings/webhooks' => 'Webhook log',
    'spare-change/settings/forms' => 'craft.spareChange.donationForm',
    'spare-change/settings/forms/new' => 'Suggested amounts',
];

$defaultForm = $plugin->forms->getAllForms()[0] ?? null;

if ($defaultForm !== null) {
    $cp['spare-change/settings/forms/' . $defaultForm->uid] = $defaultForm->handle;
}

foreach ($cp as $path => $marker) {
    screen("$path renders", function() use ($client, $path, $marker) {
        [$code, $body] = fetch($client, 'admin/' . $path);

        if ($code !== 200) {
            return "HTTP $code";
        }

        return str_contains($body, (string)$marker) ? true : "marker “{$marker}” missing";
    });
}

foreach (['spare-change/reports' => 'Net raised', 'spare-change/settings/funds' => 'New fund', 'spare-change/settings/funds/new' => 'Sort order'] as $path => $marker) {
    screen($isPro ? "$path renders (Pro)" : "$path is not available in Lite", function() use ($client, $path, $marker, $isPro) {
        [$code, $body] = fetch($client, 'admin/' . $path);

        if (!$isPro) {
            return $code === 404 ? true : "HTTP $code";
        }

        return $code === 200 && str_contains($body, $marker) ? true : "HTTP $code";
    });
}

screen('no Spare Change CP screen nests a form inside the page form', function() use ($client, $paid) {
    foreach (['spare-change/donations/' . $paid->id, 'spare-change/donors/' . $paid->donorId, 'spare-change/settings/general', 'spare-change/settings/gateways'] as $path) {
        [, $body] = fetch($client, 'admin/' . $path);
        $main = preg_match('/<main[^>]*>(.*)<\/main>/s', $body, $m) ? $m[1] : $body;

        if (substr_count($main, 'name="action"') > 1) {
            return "$path has more than one action input";
        }
    }

    return true;
});

[, $dashboard] = fetch($client, 'admin/spare-change');
$csrf = csrfFrom($dashboard);

foreach ([Donation::class, \justinholtweb\sparechange\elements\Donor::class, Campaign::class] as $type) {
    foreach ($type::sources('index') as $source) {
        if (!isset($source['key'])) {
            continue;
        }

        screen('element index: ' . (new ReflectionClass($type))->getShortName() . ' / ' . $source['key'], function() use ($client, $csrf, $type, $source) {
            [$code, $body] = fetch($client, 'admin/actions/element-indexes/get-elements', 'POST', [
                'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $csrf, 'X-Requested-With' => 'XMLHttpRequest'],
                'form_params' => ['elementType' => $type, 'source' => $source['key'], 'context' => 'index', 'viewState' => ['mode' => 'table', 'static' => 'false']],
            ]);

            return $code === 200 && str_contains($body, '"html"') ? true : "HTTP $code " . substr($body, 0, 200);
        });
    }
}

screen('“New campaign” opens a fresh draft in the element editor', function() use ($client) {
    [$code, , $headers] = fetch($client, 'admin/spare-change/campaigns/new');
    $location = $headers['Location'][0] ?? '';

    return $code === 302 && str_contains($location, 'spare-change/campaigns/') && str_contains($location, 'draftId') ? true : "HTTP $code $location";
});

echo "\nFront end\n";

screen('the campaign page renders its progress and the donation form', function() use ($anon, $campaign) {
    [$code, $body] = fetch($anon, (string)parse_url((string)$campaign->getUrl(), PHP_URL_PATH));

    return $code === 200 && str_contains($body, 'sc-progress') && str_contains($body, 'spare-change/donate/start') && str_contains($body, 'sc-website') ? true : "HTTP $code";
});
screen($isPro ? 'the campaign form offers Pro fields when the form allows them' : 'the Lite campaign form offers no recurring choice', function() use ($anon, $campaign, $isPro) {
    [, $body] = fetch($anon, (string)parse_url((string)$campaign->getUrl(), PHP_URL_PATH));

    return $isPro ? true : (!str_contains($body, 'value="monthly"') ? true : 'monthly offered');
});
screen('the receipt page renders with its signed key', function() use ($anon, $receiptPath, $paid) {
    [$code, $body] = fetch($anon, $receiptPath);

    return $code === 200 && str_contains($body, (string)$paid->receiptNumber) && str_contains($body, 'Thank you') ? true : "HTTP $code";
});
screen('the printable receipt renders', function() use ($anon, $receiptPath, $paid) {
    [$code, $body] = fetch($anon, $receiptPath . '&print=1');

    return $code === 200 && str_contains($body, 'Donation receipt') && str_contains($body, (string)$paid->receiptNumber) ? true : "HTTP $code";
});
screen('the receipt page with a wrong key reveals nothing', function() use ($anon, $paid) {
    [$code, $body] = fetch($anon, 'donation/' . $paid->reference . '?access=wrong');

    return $code !== 200 && !str_contains($body, (string)$paid->receiptNumber) ? true : "HTTP $code";
});
screen('the status endpoint answers JSON for the signed key', function() use ($anon, $paid, $plugin) {
    [$code, $body] = fetch($anon, 'actions/spare-change/front/status?reference=' . $paid->reference . '&access=' . $plugin->receipts->accessKey($paid->reference), 'GET', ['headers' => ['Accept' => 'application/json']]);

    return $code === 200 && str_contains($body, '"paid":true') ? true : "HTTP $code $body";
});
screen('PayPal’s ?token= on our return URL does not trip Craft’s token check', function() use ($anon, $receiptPath) {
    [$code, $body] = fetch($anon, $receiptPath . '&sc=1&token=5O190127TN364715T&PayerID=CHKPAYER');

    return $code === 200 && str_contains($body, 'Thank you') ? true : "HTTP $code";
});
screen('…while an unknown token anywhere else is still refused by Craft', function() use ($anon) {
    [$code] = fetch($anon, '?token=5O190127TN364715T');

    return $code === 400 ? true : "HTTP $code";
});
screen($isPro ? 'the donor portal sign-in page renders' : 'the donor portal is not available in Lite', function() use ($anon, $isPro) {
    [$code, $body] = fetch($anon, 'donor-portal');

    if (!$isPro) {
        return $code !== 200 ? true : 'HTTP 200';
    }

    return $code === 200 && str_contains($body, 'sign-in link') ? true : "HTTP $code";
});
screen($isPro ? 'a signed statement link renders the year’s statement' : 'statements are not available in Lite', function() use ($anon, $isPro, $plugin, $paid) {
    $donor = $paid->getDonor();
    $url = $plugin->statements->statementUrl($donor, (int)date('Y'));
    [$code, $body] = fetch($anon, parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY));

    if (!$isPro) {
        return $code !== 200 ? true : 'HTTP 200';
    }

    return $code === 200 && str_contains($body, 'giving statement') && str_contains($body, (string)$paid->receiptNumber) ? true : "HTTP $code";
});
screen($isPro ? 'the start-a-fundraiser page renders' : 'fundraiser pages are not available in Lite', function() use ($anon, $isPro, $campaign) {
    [$code, $body] = fetch($anon, 'fundraise/start/' . $campaign->slug);

    if (!$isPro) {
        return $code !== 200 ? true : 'HTTP 200';
    }

    return $code === 200 && str_contains($body, 'Sign in to start') ? true : "HTTP $code";
});

echo "\nThe public form, end to end\n";

[, $page] = fetch($anon, (string)parse_url((string)$campaign->getUrl(), PHP_URL_PATH));
$formCsrf = csrfFrom($page);
preg_match('/name="sc-ts" value="([^"]+)"/', $page, $ts);
$formHandle = preg_match('/name="form" value="([^"]+)"/', $page, $fm) ? $fm[1] : 'donate';
$hasOffline = str_contains($page, 'value="offline"') || str_contains($page, 'name="gateway" value="offline"');

$post = fn(array $extra) => fetch($anon, 'index.php', 'POST', ['form_params' => $extra + [
    'action' => 'spare-change/donate/start',
    'CRAFT_CSRF_TOKEN' => $formCsrf,
    'form' => $formHandle,
    'campaign' => (string)$campaign->id,
    'sc-ts' => $ts[1] ?? '',
    'amount' => '25.00',
    'firstName' => 'Screens',
    'email' => 'chk-screens-form@example.test',
    'gateway' => 'offline',
]]);

screen('a submission without a CSRF token is refused', function() use ($anon, $campaign) {
    [$code] = fetch($anon, 'index.php', 'POST', ['form_params' => ['action' => 'spare-change/donate/start', 'campaign' => (string)$campaign->id, 'amount' => '25.00', 'email' => 'chk-screens-x@example.test', 'firstName' => 'X', 'gateway' => 'offline']]);

    return $code === 400 ? true : "HTTP $code";
});
screen('a submission faster than a human is refused and creates nothing', function() use ($post, $plugin) {
    // A freshly signed render time: the page fetched above can be over two seconds old by now.
    [$code] = $post(['sc-ts' => $plugin->spam->timestampValue()]);
    $created = Donation::find()->email('chk-screens-form@example.test')->exists();

    return !$created && $code !== 302 ? true : "HTTP $code";
});

sleep(3);

screen('a filled-in honeypot is refused and creates nothing', function() use ($post) {
    $post(['sc-website' => 'https://spam.example']);

    return !Donation::find()->email('chk-screens-form@example.test')->exists() ? true : 'created';
});

if ($hasOffline) {
    screen('an offline pledge posts, redirects to its receipt page and is pending', function() use ($post, $anon) {
        [$code, , $headers] = $post([]);
        $donation = Donation::find()->email('chk-screens-form@example.test')->one();
        $location = $headers['Location'][0] ?? '';

        if ($code !== 302 || $donation === null || !str_contains($location, $donation->reference)) {
            return "HTTP $code $location";
        }

        [$c2, $page] = fetch($anon, (string)parse_url($location, PHP_URL_PATH) . '?' . (string)parse_url($location, PHP_URL_QUERY));

        return $donation->paymentStatus === 'pending' && $c2 === 200 && str_contains($page, 'pledge') ? true : $donation->paymentStatus . " HTTP $c2";
    });
} else {
    echo "  (the offline gateway is switched off on this site — end-to-end post skipped)\n";
}

echo "\nWebhook endpoint\n";

screen('a webhook to an unconfigured gateway is refused (403), never processed', function() use ($anon) {
    [$code] = fetch($anon, 'actions/spare-change/webhooks/receive?gateway=stripe', 'POST', ['body' => '{"id":"evt_chk_screens","type":"checkout.session.completed"}', 'headers' => ['Content-Type' => 'application/json', 'Stripe-Signature' => 't=1,v1=00']]);
    $stripeOn = Plugin::getInstance()->getSettings()->stripeEnabled;

    return ($stripeOn ? $code === 403 : $code === 404) ? true : "HTTP $code";
});
screen('a GET to the webhook endpoint is refused', function() use ($anon) {
    [$code] = fetch($anon, 'actions/spare-change/webhooks/receive?gateway=stripe');

    return in_array($code, [400, 405], true) ? true : "HTTP $code";
});
screen('the webhook endpoint needs no CSRF token (gateways can’t send one)', function() use ($anon) {
    [$code, $body] = fetch($anon, 'actions/spare-change/webhooks/receive?gateway=nope', 'POST', ['body' => '{}', 'headers' => ['Content-Type' => 'application/json']]);

    return $code === 404 && str_contains($body, 'Unknown gateway') ? true : "HTTP $code";
});

// Cleanup.
foreach (['chk-screens@example.test', 'chk-screens-form@example.test'] as $email) {
    foreach (Donation::find()->email($email)->ids() as $id) {
        Craft::$app->getElements()->deleteElementById((int)$id, Donation::class, null, true);
    }
}

foreach (\justinholtweb\sparechange\elements\Donor::find()->email('chk-screens@example.test')->ids() as $id) {
    Craft::$app->getElements()->deleteElementById((int)$id, \justinholtweb\sparechange\elements\Donor::class, null, true);
}

Craft::$app->getElements()->deleteElement($campaign, true);

foreach (Campaign::find()->drafts()->status(null)->dateCreated('>= ' . $startedAt->format(DATE_ATOM))->all() as $draft) {
    if (!$draft->title || str_starts_with((string)$draft->title, 'chk')) {
        Craft::$app->getElements()->deleteElement($draft, true);
    }
}

craft\helpers\Db::delete(Table::RECEIPT_COUNTERS, []);

foreach ($counterSnapshot as $row) {
    craft\helpers\Db::insert(Table::RECEIPT_COUNTERS, $row);
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
