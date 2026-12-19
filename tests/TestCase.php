<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Tests;

use CraftCms\Cms\Edition;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Support\Facades\Plugins;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Tests\Support\FakeTransport;
use JustinHoltWeb\SpareChange\Tests\Support\SpareChangeHelpers;
use Override;

/**
 * Every test runs on a real Craft 6 install with Spare Change installed, on in-memory SQLite, in a
 * transaction that's rolled back. Settings are set in memory with literal test keys; gateways
 * talk to a FakeTransport; no mail leaves.
 */
abstract class TestCase extends PluginTestCase
{
    use SpareChangeHelpers;

    protected FakeTransport $fake;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Solo allows one user; several tests need a second.
        Edition::set(Edition::Team);

        // Persisted (not just in memory), so it survives the plugin being reloaded per request.
        $this->switchEdition(Plugin::EDITION_PRO);

        $plugin = Plugin::getInstance();
        $plugin->getSettings()->setAttributes(self::SETTINGS);

        $this->fake = new FakeTransport;
        $plugin->gateways->setTransport($this->fake);
        $plugin->gateways->reset();
    }

    protected function switchEdition(string $edition): void
    {
        Plugins::switchEdition(Plugin::HANDLE, $edition);
        Plugin::getInstance()->edition = $edition;

        // Switching queues a license refresh that would call Craft's API after the next request
        // (the suite never touches the network) and re-save the session, aging flashed data.
        app(LicenseInfoRefresh::class)->cancel();
    }

    /** Literal keys (no env lookups), no mail, no limits unless a test sets them. */
    public const SETTINGS = [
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
    ];

    /**
     * SQLite only enforces foreign keys when asked, and the pragma is ignored inside a
     * transaction, so it's set first. Donor erasure and the donation ⇄ subscription links rely on
     * ON DELETE SET NULL / CASCADE.
     */
    #[Override]
    public function beginDatabaseTransaction(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        parent::beginDatabaseTransaction();
    }
}
