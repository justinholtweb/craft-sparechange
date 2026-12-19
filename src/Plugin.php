<?php

declare(strict_types=1);

namespace justinholtweb\sparechange;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\User;
use craft\events\DeleteElementEvent;
use craft\events\ElementEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterEmailMessagesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\SystemMessages;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\models\Edition;
use justinholtweb\sparechange\models\Settings;
use justinholtweb\sparechange\services\Campaigns;
use justinholtweb\sparechange\services\CommerceBridge;
use justinholtweb\sparechange\services\Donations;
use justinholtweb\sparechange\services\Donors;
use justinholtweb\sparechange\services\Forms;
use justinholtweb\sparechange\services\Fundraisers;
use justinholtweb\sparechange\services\Funds;
use justinholtweb\sparechange\services\Gateways;
use justinholtweb\sparechange\services\Ledger;
use justinholtweb\sparechange\services\Notifications;
use justinholtweb\sparechange\services\Portal;
use justinholtweb\sparechange\services\Receipts;
use justinholtweb\sparechange\services\Reports;
use justinholtweb\sparechange\services\Spam;
use justinholtweb\sparechange\services\Statements;
use justinholtweb\sparechange\services\Subscriptions;
use justinholtweb\sparechange\services\Webhooks;
use justinholtweb\sparechange\twig\SpareChangeVariable;
use justinholtweb\sparechange\web\assets\cp\CpAsset;
use yii\base\Event;

/**
 * Spare Change — donations and fundraising for Craft CMS.
 *
 * The donor ledger is the product and the gateways are plumbing: every route a gift can take —
 * Stripe, PayPal, a cheque, a staff-entered gift, a Commerce checkout — ends as the same row in
 * the same ledger, with the same receipt sequence, donor, campaign total and annual statement.
 * And it never guesses whether money moved: a donation is paid only on a verified gateway event
 * or a named staff member's say-so, never because a browser came back to a thank-you URL.
 *
 * @property-read Gateways $gateways
 * @property-read Ledger $ledger
 * @property-read Webhooks $webhooks
 * @property-read Donations $donations
 * @property-read Donors $donors
 * @property-read Campaigns $campaigns
 * @property-read Forms $forms
 * @property-read Funds $funds
 * @property-read Receipts $receipts
 * @property-read Subscriptions $subscriptions
 * @property-read Notifications $notifications
 * @property-read Spam $spam
 * @property-read Statements $statements
 * @property-read Portal $portal
 * @property-read Fundraisers $fundraisers
 * @property-read Reports $reports
 * @property-read CommerceBridge $commerceBridge
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Plugin extends BasePlugin
{
    // Constants
    // =========================================================================

    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    /**
     * Whether Pro is on offer. Off until Pro is approved in the Plugin Store: the Store refuses a
     * plugin whose `editions()` lists an edition its listing doesn't sell. Until then Spare Change
     * has one edition, Lite, and every Pro feature stays switched off behind {@see isPro()}. The
     * test suites turn it on in-process to keep the Pro code covered.
     */
    public static bool $offerPro = false;

    public const PERMISSION_VIEW_DONATIONS = 'spare-change:viewDonations';
    public const PERMISSION_MANAGE_DONATIONS = 'spare-change:manageDonations';
    public const PERMISSION_REFUND_DONATIONS = 'spare-change:refundDonations';
    public const PERMISSION_VIEW_DONORS = 'spare-change:viewDonors';
    public const PERMISSION_MANAGE_DONORS = 'spare-change:manageDonors';
    public const PERMISSION_ANONYMIZE_DONORS = 'spare-change:anonymizeDonors';
    public const PERMISSION_MANAGE_CAMPAIGNS = 'spare-change:manageCampaigns';
    public const PERMISSION_DELETE_CAMPAIGNS = 'spare-change:deleteCampaigns';
    public const PERMISSION_MANAGE_SUBSCRIPTIONS = 'spare-change:manageSubscriptions';
    public const PERMISSION_VIEW_REPORTS = 'spare-change:viewReports';

    public const LOG_CATEGORY = 'spare-change';

    // Properties
    // =========================================================================

    public string $schemaVersion = '5.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    // Static Methods
    // =========================================================================

    public static function editions(): array
    {
        return self::$offerPro ? [self::EDITION_LITE, self::EDITION_PRO] : [self::EDITION_LITE];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'gateways' => Gateways::class,
                'ledger' => Ledger::class,
                'webhooks' => Webhooks::class,
                'donations' => Donations::class,
                'donors' => Donors::class,
                'campaigns' => Campaigns::class,
                'forms' => Forms::class,
                'funds' => Funds::class,
                'receipts' => Receipts::class,
                'subscriptions' => Subscriptions::class,
                'notifications' => Notifications::class,
                'spam' => Spam::class,
                'statements' => Statements::class,
                'portal' => Portal::class,
                'fundraisers' => Fundraisers::class,
                'reports' => Reports::class,
                'commerceBridge' => CommerceBridge::class,
            ],
        ];
    }

    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        $this->rescuePayPalReturnToken();
        $this->registerElementTypes();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerPermissions();
        $this->registerProjectConfig();
        $this->registerSystemMessages();
        $this->registerTwig();
        $this->registerCpAssets();
        $this->registerUserDeletion();
        $this->registerGarbageCollection();

        Craft::$app->onInit(function() {
            $this->commerceBridge->registerHandlers();
        });
    }

    /** Whether the Pro feature set is available. Every edition check goes through here. */
    public function isPro(): bool
    {
        // `is()` throws for an edition `editions()` doesn't list, so ask only while Pro is offered.
        return self::$offerPro && $this->is(self::EDITION_PRO, '>=');
    }

    /** Whether a Pro feature is available, by the name of its {@see Edition} method. */
    public function allows(string $feature): bool
    {
        $method = 'allows' . ucfirst($feature);

        return method_exists(Edition::class, $method) ? Edition::$method($this->isPro()) : $this->isPro();
    }

    /**
     * Housekeeping, hooked to Craft's garbage collection. A named method so the test suite can
     * call it without running every other plugin's garbage collection.
     */
    public function collectGarbage(): void
    {
        $settings = $this->getSettings();

        $this->ledger->abandonStale($settings->abandonAfterHours);
        $this->webhooks->prune($settings->webhookRetentionDays);
        $this->portal->prune();
        $this->donors->collectGarbage();
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();

        if ($item === null) {
            return null;
        }

        $user = Craft::$app->getUser();
        $subNav = [];

        if ($user->checkPermission(self::PERMISSION_VIEW_DONATIONS)) {
            $subNav['overview'] = ['label' => Craft::t('spare-change', 'Overview'), 'url' => 'spare-change'];
            $subNav['donations'] = ['label' => Craft::t('spare-change', 'Donations'), 'url' => 'spare-change/donations'];
        }

        if ($user->checkPermission(self::PERMISSION_VIEW_DONORS)) {
            $subNav['donors'] = ['label' => Craft::t('spare-change', 'Donors'), 'url' => 'spare-change/donors'];
        }

        if ($user->checkPermission(self::PERMISSION_MANAGE_CAMPAIGNS) || $user->checkPermission(self::PERMISSION_VIEW_DONATIONS)) {
            $subNav['campaigns'] = ['label' => Craft::t('spare-change', 'Campaigns'), 'url' => 'spare-change/campaigns'];
        }

        if ($this->isPro() && $user->checkPermission(self::PERMISSION_VIEW_DONATIONS)) {
            $subNav['subscriptions'] = ['label' => Craft::t('spare-change', 'Recurring'), 'url' => 'spare-change/subscriptions'];
        }

        if ($this->isPro() && $user->checkPermission(self::PERMISSION_VIEW_REPORTS)) {
            $subNav['reports'] = ['label' => Craft::t('spare-change', 'Reports'), 'url' => 'spare-change/reports'];
        }

        if ($user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $subNav['settings'] = ['label' => Craft::t('app', 'Settings'), 'url' => 'spare-change/settings'];
        }

        if ($subNav === []) {
            return null;
        }

        $item['subnav'] = $subNav;

        // The badge is donations a person must look at — amount mismatches, disputes — which
        // should be zero on a good day, so a number there is worth noticing.
        if ($user->checkPermission(self::PERMISSION_VIEW_DONATIONS)) {
            try {
                $review = (int)Donation::find()->needsReview()->count();

                if ($review > 0) {
                    $item['badgeCount'] = $review;
                }
            } catch (\Throwable) {
                // The nav is drawn before the schema exists during an install.
            }
        }

        return $item;
    }

    /** Settings live on Spare Change's own screens. Not `settings/plugins/…`, which would loop. */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('spare-change/settings'));
    }

    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * A starter form, unless the configuration is arriving from another environment (which would
     * create a duplicate with a different uid everywhere).
     */
    protected function afterInstall(): void
    {
        parent::afterInstall();

        if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
            $this->forms->createDefault($this->getSettings()->getBaseCurrency());
        }
    }

    /** Take Spare Change's own configuration with it, or a reinstall inherits stale forms. */
    protected function afterUninstall(): void
    {
        parent::afterUninstall();

        if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
            Craft::$app->getProjectConfig()->remove('spare-change', 'Remove the Spare Change configuration');
        }
    }

    // Private Methods
    // =========================================================================

    /**
     * PayPal appends `?token=<order id>` to the return URL, and since Craft 5.9 an unrecognised
     * `token` is a hard 400 before any controller runs. Rename it — only on our own return URL
     * (marked `sc=1`) and only for a value shaped like a PayPal id; Craft's own tokens are 32
     * URL-safe characters and never match. Must run during plugin init, before Craft resolves the
     * request's token.
     */
    private function rescuePayPalReturnToken(): void
    {
        $request = Craft::$app->getRequest();

        if (!$request instanceof \craft\web\Request || $request->getIsCpRequest()) {
            return;
        }

        $params = $request->getQueryParams();
        $token = $params['token'] ?? null;

        if (($params['sc'] ?? null) !== '1' || !is_string($token) || !preg_match('/^(EC-)?[A-Z0-9]{8,30}$/', $token)) {
            return;
        }

        unset($params['token']);
        $params['paypalToken'] = $token;
        $request->setQueryParams($params);

        try {
            (function(): void {
                $this->_hasInvalidToken = false;
                $this->_hadToken = false;
                $this->_token = null;
                $this->_tokenRoute = null;
            })->call($request);
        } catch (\Throwable) {
            // Craft's internals changed: the worst case is the old 400, never a new failure.
        }
    }

    private function registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, static function(RegisterComponentTypesEvent $event) {
            $event->types[] = Campaign::class;
            $event->types[] = Donation::class;
            $event->types[] = Donor::class;
        });

        // A campaign's title is part of its layout, like an entry's.
        Event::on(\craft\models\FieldLayout::class, \craft\models\FieldLayout::EVENT_DEFINE_NATIVE_FIELDS, static function(\craft\events\DefineFieldLayoutFieldsEvent $event) {
            /** @var \craft\models\FieldLayout $layout */
            $layout = $event->sender;

            if ($layout->type === Campaign::class) {
                $event->fields[] = \craft\fieldlayoutelements\TitleField::class;
            }
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, static function(RegisterUrlRulesEvent $event) {
            $event->rules['spare-change'] = 'spare-change/overview/index';
            $event->rules['spare-change/donations'] = 'spare-change/donations/index';
            $event->rules['spare-change/donations/new'] = 'spare-change/donations/new';
            $event->rules['spare-change/donations/<donationId:\d+>'] = 'spare-change/donations/view';
            $event->rules['spare-change/donors'] = 'spare-change/donors/index';
            $event->rules['spare-change/donors/<donorId:\d+>'] = 'spare-change/donors/view';
            $event->rules['spare-change/campaigns'] = 'spare-change/campaigns/index';
            $event->rules['spare-change/campaigns/new'] = 'spare-change/campaigns/create';
            $event->rules['spare-change/campaigns/<elementId:\d+><slug:(?:-[^\/]*)?>'] = 'elements/edit';
            $event->rules['spare-change/subscriptions'] = 'spare-change/subscriptions/index';
            $event->rules['spare-change/subscriptions/<subscriptionId:\d+>'] = 'spare-change/subscriptions/view';
            $event->rules['spare-change/reports'] = 'spare-change/reports/index';
            $event->rules['spare-change/settings'] = 'spare-change/settings/general';
            $event->rules['spare-change/settings/general'] = 'spare-change/settings/general';
            $event->rules['spare-change/settings/gateways'] = 'spare-change/settings/gateways';
            $event->rules['spare-change/settings/receipts'] = 'spare-change/settings/receipts';
            $event->rules['spare-change/settings/campaign-fields'] = 'spare-change/settings/campaign-fields';
            $event->rules['spare-change/settings/webhooks'] = 'spare-change/settings/webhooks';
            $event->rules['spare-change/settings/forms'] = 'spare-change/forms/index';
            $event->rules['spare-change/settings/forms/new'] = 'spare-change/forms/edit';
            $event->rules['spare-change/settings/forms/<formUid:[0-9a-f\-]{36}>'] = 'spare-change/forms/edit';
            $event->rules['spare-change/settings/funds'] = 'spare-change/funds/index';
            $event->rules['spare-change/settings/funds/new'] = 'spare-change/funds/edit';
            $event->rules['spare-change/settings/funds/<fundUid:[0-9a-f\-]{36}>'] = 'spare-change/funds/edit';
        });
    }

    private function registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $settings = $this->getSettings();
            $donation = trim($settings->donationPath, '/');
            $portal = trim($settings->portalPath, '/');
            $start = trim($settings->fundraiserStartPath, '/');

            if ($donation !== '') {
                $event->rules[$donation . '/<reference:[a-z0-9]{16}>'] = 'spare-change/front/donation';
            }

            if ($portal !== '') {
                $event->rules[$portal] = 'spare-change/portal/index';
                $event->rules[$portal . '/statement/<year:\d{4}>'] = 'spare-change/portal/statement';
            }

            if ($start !== '') {
                $event->rules[$start . '/<campaignSlug:[^\/]+>'] = 'spare-change/fundraisers/start';
            }
        });
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, static function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('spare-change', 'Spare Change'),
                'permissions' => [
                    self::PERMISSION_VIEW_DONATIONS => [
                        'label' => Craft::t('spare-change', 'View donations'),
                        'nested' => [
                            self::PERMISSION_MANAGE_DONATIONS => ['label' => Craft::t('spare-change', 'Record offline and manual donations, resend receipts')],
                            self::PERMISSION_REFUND_DONATIONS => ['label' => Craft::t('spare-change', 'Refund donations')],
                            self::PERMISSION_MANAGE_SUBSCRIPTIONS => ['label' => Craft::t('spare-change', 'Cancel recurring gifts')],
                        ],
                    ],
                    self::PERMISSION_VIEW_DONORS => [
                        'label' => Craft::t('spare-change', 'View donors'),
                        'nested' => [
                            self::PERMISSION_MANAGE_DONORS => ['label' => Craft::t('spare-change', 'Edit donor details')],
                            self::PERMISSION_ANONYMIZE_DONORS => ['label' => Craft::t('spare-change', 'Anonymize donors')],
                        ],
                    ],
                    self::PERMISSION_MANAGE_CAMPAIGNS => [
                        'label' => Craft::t('spare-change', 'Create and edit campaigns'),
                        'nested' => [
                            self::PERMISSION_DELETE_CAMPAIGNS => ['label' => Craft::t('spare-change', 'Delete campaigns')],
                        ],
                    ],
                    self::PERMISSION_VIEW_REPORTS => ['label' => Craft::t('spare-change', 'View reports')],
                ],
            ];
        });
    }

    private function registerProjectConfig(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();

        $projectConfig
            ->onAdd(Campaigns::CONFIG_FIELD_LAYOUT_KEY, [$this->campaigns, 'handleChangedFieldLayout'])
            ->onUpdate(Campaigns::CONFIG_FIELD_LAYOUT_KEY, [$this->campaigns, 'handleChangedFieldLayout'])
            ->onRemove(Campaigns::CONFIG_FIELD_LAYOUT_KEY, [$this->campaigns, 'handleChangedFieldLayout']);

        // Forms and funds have no derived records; just forget the memoized copies.
        foreach ([Forms::CONFIG_KEY, Funds::CONFIG_KEY] as $key) {
            $reset = function() {
                $this->forms->reset();
                $this->funds->reset();
            };
            $projectConfig->onAdd($key . '.{uid}', $reset)->onUpdate($key . '.{uid}', $reset)->onRemove($key . '.{uid}', $reset);
        }

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, function(RebuildConfigEvent $event) {
            $config = [];

            foreach ($this->forms->getAllForms() as $form) {
                $config['forms'][$form->uid] = $form->getConfig();
            }

            foreach ($this->funds->getAllFunds() as $fund) {
                $config['funds'][$fund->uid] = $fund->getConfig();
            }

            $layout = Craft::$app->getFields()->getLayoutByType(Campaign::class);

            if ($layout->id !== null && ($layoutConfig = $layout->getConfig()) !== null) {
                $config['campaignFieldLayout'] = [$layout->uid => $layoutConfig];
            }

            $event->config['spare-change'] = $config;
        });
    }

    private function registerSystemMessages(): void
    {
        Event::on(SystemMessages::class, SystemMessages::EVENT_REGISTER_MESSAGES, static function(RegisterEmailMessagesEvent $event) {
            foreach (Notifications::systemMessages() as $message) {
                $event->messages[] = $message;
            }
        });
    }

    private function registerTwig(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event) {
            $event->sender->set('spareChange', SpareChangeVariable::class);
        });
    }

    private function registerCpAssets(): void
    {
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, static function(TemplateEvent $event) {
            if (str_starts_with($event->template, 'spare-change/')) {
                Craft::$app->getView()->registerAssetBundle(CpAsset::class);
            }
        });
    }

    /**
     * Donor PII follows the user. Before-delete, because a hard delete nulls `donors.userId`
     * before any after-delete event could read it.
     */
    private function registerUserDeletion(): void
    {
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, function(DeleteElementEvent $event) {
            if ($event->element instanceof User) {
                try {
                    $this->donors->handleUserBeforeDelete($event);
                } catch (\Throwable $e) {
                    Craft::error('Could not process donor data for a deleted user: ' . $e->getMessage(), self::LOG_CATEGORY);
                }
            }
        });

        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, function(ElementEvent $event) {
            if ($event->element instanceof User) {
                $this->donors->handleUserRestored($event);
            }
        });
    }

    private function registerGarbageCollection(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->collectGarbage();
        });
    }
}
