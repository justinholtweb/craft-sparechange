<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\TitleField;
use CraftCms\Cms\GarbageCollection\Actions\DeletePartialElements;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Http\Middleware\PreventRequestForgery;
use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\ProjectConfig\Events\ProjectConfigRebuilt;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Twig\Variables\CraftVariable;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\Events\TemplateGlobalsResolving;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Console\Commands\DonationsRecomputeCommand;
use JustinHoltWeb\SpareChange\Console\Commands\DonationsReconcileCommand;
use JustinHoltWeb\SpareChange\Console\Commands\DonorsAnonymizeCommand;
use JustinHoltWeb\SpareChange\Console\Commands\StatementsSendCommand;
use JustinHoltWeb\SpareChange\Console\Commands\WebhooksListCommand;
use JustinHoltWeb\SpareChange\Console\Commands\WebhooksRetryCommand;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Models\Edition;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Models\SettingsUi;
use JustinHoltWeb\SpareChange\Services\Campaigns;
use JustinHoltWeb\SpareChange\Services\Donations;
use JustinHoltWeb\SpareChange\Services\Donors;
use JustinHoltWeb\SpareChange\Services\Forms;
use JustinHoltWeb\SpareChange\Services\Fundraisers;
use JustinHoltWeb\SpareChange\Services\Funds;
use JustinHoltWeb\SpareChange\Services\Gateways;
use JustinHoltWeb\SpareChange\Services\Ledger;
use JustinHoltWeb\SpareChange\Services\Notifications;
use JustinHoltWeb\SpareChange\Services\Portal;
use JustinHoltWeb\SpareChange\Services\Receipts;
use JustinHoltWeb\SpareChange\Services\Reports;
use JustinHoltWeb\SpareChange\Services\Spam;
use JustinHoltWeb\SpareChange\Services\Statements;
use JustinHoltWeb\SpareChange\Services\Subscriptions;
use JustinHoltWeb\SpareChange\Services\Webhooks;
use JustinHoltWeb\SpareChange\Twig\SpareChangeVariable;
use LogicException;
use Override;
use Throwable;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Spare Change — donations and fundraising for Craft CMS.
 *
 * The donor ledger is the product and the gateways are plumbing: every route a gift can take —
 * Stripe, PayPal, a cheque, a staff-entered gift — ends as the same row in the same ledger, with
 * the same receipt sequence, donor, campaign total and annual statement. And it never guesses
 * whether money moved: a donation is paid only on a verified gateway event or a named staff
 * member's say-so, never because a browser came back to a thank-you URL.
 *
 * Services are container singletons. `Plugin::getInstance()->ledger` (and the rest) still works,
 * as it did in 5.x, so site modules written against Spare Change 5 keep running.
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
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';

    public const EDITION_PRO = 'pro';

    /**
     * Whether Pro is on offer. Off until Pro is approved in the Plugin Store: the Store refuses a
     * plugin whose `editions()` lists an edition its listing doesn't sell. Until then Spare Change
     * has one edition, Lite, and every Pro feature stays switched off behind {@see isPro()}. The
     * test suite turns it on in-process to keep the Pro code covered.
     */
    public static bool $offerPro = false;

    public const HANDLE = 'spare-change';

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

    /** The services, by the property name Spare Change 5 exposed them under. */
    public const SERVICES = [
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
    ];

    /** 5.x's schema was 5.0.0; the bump runs the Craft 6 upgrade migration. */
    public string $schemaVersion = '6.0.0';

    /** Sites come from the 5.x schema, so the upgrade migration only has class names to rename. */
    public string $minVersionRequired = '5.0.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $elementTypes = [
        Campaign::class,
        Donation::class,
        Donor::class,
    ];

    protected array $commands = [
        DonationsReconcileCommand::class,
        DonationsRecomputeCommand::class,
        DonorsAnonymizeCommand::class,
        StatementsSendCommand::class,
        WebhooksListCommand::class,
        WebhooksRetryCommand::class,
    ];

    /**
     * The front-end templates. A project's `templates/_spare-change/<name>.twig` wins, and so does
     * 5.x's `templates/spare-change/_front/<name>.twig` ({@see Helpers\Templates}).
     */
    protected array $siteTemplateRoots = [
        '_spare-change' => __DIR__.'/../resources/site',
    ];

    /** The donation form's script and styles, served from `public/vendor/<package>/spare-change/`. */
    protected array $publishables = [
        __DIR__.'/../resources/public' => 'spare-change',
    ];

    protected array $scripts = [
        __DIR__.'/../resources/js/cp.js' => 'js/cp.js',
    ];

    protected array $styles = [
        __DIR__.'/../resources/css/cp.css' => 'css/cp.css',
    ];

    public static function editions(): array
    {
        return self::$offerPro ? [self::EDITION_LITE, self::EDITION_PRO] : [self::EDITION_LITE];
    }

    #[Override]
    public static function getInstance(): static
    {
        /** @var static $plugin */
        $plugin = parent::getInstance();

        return $plugin;
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    public function register(): void
    {
        parent::register();

        foreach (self::SERVICES as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(): void
    {
        $this->app->bind(Settings::class, fn () => $this->getSettings());

        // A webhook is authenticated by the gateway's signature, never by a session.
        PreventRequestForgery::except(['actions/spare-change/webhooks/receive']);

        $this->registerProjectConfig();
        $this->registerTwig();
        $this->registerUserDeletion();
        $this->registerGarbageCollection();
    }

    /** 5.x's service properties: `Plugin::getInstance()->ledger`. */
    public function __get(string $name): mixed
    {
        if (isset(self::SERVICES[$name])) {
            return $this->app->make(self::SERVICES[$name]);
        }

        if ($name === 'settings') {
            return $this->getSettings();
        }

        throw new LogicException(sprintf('Unknown property %s::$%s.', static::class, $name));
    }

    /**
     * The donation form's script and styles, on the page being rendered. Front-end pages and
     * `craft.spareChange.donationForm()` call it; a site that brings its own assets can skip it.
     */
    public function registerFrontendAssets(): void
    {
        $version = '?v='.rawurlencode($this->version);

        HtmlStack::cssFile($this->asset('spare-change/spare-change.css').$version, [], 'spare-change-css');
        HtmlStack::jsFile($this->asset('spare-change/spare-change.js').$version, ['defer' => true], 'spare-change-js');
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
        $method = 'allows'.ucfirst($feature);

        return method_exists(Edition::class, $method) ? Edition::$method($this->isPro()) : $this->isPro();
    }

    /**
     * Housekeeping, run with Craft's garbage collection. A named method so tests can call it
     * without running everyone else's garbage collection.
     */
    public function collectGarbage(): void
    {
        $settings = $this->getSettings();

        $this->ledger->abandonStale($settings->abandonAfterHours);
        $this->webhooks->prune($settings->webhookRetentionDays);
        $this->portal->prune();
        $this->donors->collectGarbage();
    }

    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $item = parent::getCpNavItem();
        $user = currentUserElement();

        if (! $item instanceof NavItem || $user === null) {
            return $item;
        }

        $subnav = [];

        if ($user->can(self::PERMISSION_VIEW_DONATIONS)) {
            $subnav[] = new NavItem()->label(t('Overview', category: 'spare-change'))->href('spare-change');
            $subnav[] = new NavItem()->label(t('Donations', category: 'spare-change'))->href('spare-change/donations');
        }

        if ($user->can(self::PERMISSION_VIEW_DONORS)) {
            $subnav[] = new NavItem()->label(t('Donors', category: 'spare-change'))->href('spare-change/donors');
        }

        if ($user->can(self::PERMISSION_MANAGE_CAMPAIGNS) || $user->can(self::PERMISSION_VIEW_DONATIONS)) {
            $subnav[] = new NavItem()->label(t('Campaigns', category: 'spare-change'))->href('spare-change/campaigns');
        }

        if ($this->isPro() && $user->can(self::PERMISSION_VIEW_DONATIONS)) {
            $subnav[] = new NavItem()->label(t('Recurring', category: 'spare-change'))->href('spare-change/subscriptions');
        }

        if ($this->isPro() && $user->can(self::PERMISSION_VIEW_REPORTS)) {
            $subnav[] = new NavItem()->label(t('Reports', category: 'spare-change'))->href('spare-change/reports');
        }

        if ($user->admin && app(GeneralConfig::class)->allowAdminChanges) {
            $subnav[] = new NavItem()->label(t('Settings'))->href('spare-change/settings');
        }

        if ($subnav === []) {
            return null;
        }

        $item->subnav($subnav);

        // Donations a person must look at — amount mismatches, disputes. Zero on a good day, so a
        // number here is worth noticing.
        if ($user->can(self::PERMISSION_VIEW_DONATIONS)) {
            try {
                $review = Donation::find()->needsReview()->count();

                if ($review > 0) {
                    $item->badgeCount($review);
                }
            } catch (Throwable) {
                // The nav is drawn before the schema exists during an install.
            }
        }

        return $item;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return SettingsUi::make($this);
    }

    /** @return Permission[] */
    #[Override]
    protected function getPermissions(): array
    {
        $p = static fn (string $key, string $label, array $nested = []) => new Permission(
            key: $key,
            label: $label,
            nested: collect($nested),
        );

        return [
            $p(self::PERMISSION_VIEW_DONATIONS, t('View donations', category: 'spare-change'), [
                $p(self::PERMISSION_MANAGE_DONATIONS, t('Record offline and manual donations, resend receipts', category: 'spare-change')),
                $p(self::PERMISSION_REFUND_DONATIONS, t('Refund donations', category: 'spare-change')),
                $p(self::PERMISSION_MANAGE_SUBSCRIPTIONS, t('Cancel recurring gifts', category: 'spare-change')),
            ]),
            $p(self::PERMISSION_VIEW_DONORS, t('View donors', category: 'spare-change'), [
                $p(self::PERMISSION_MANAGE_DONORS, t('Edit donor details', category: 'spare-change')),
                $p(self::PERMISSION_ANONYMIZE_DONORS, t('Anonymize donors', category: 'spare-change')),
            ]),
            $p(self::PERMISSION_MANAGE_CAMPAIGNS, t('Create and edit campaigns', category: 'spare-change'), [
                $p(self::PERMISSION_DELETE_CAMPAIGNS, t('Delete campaigns', category: 'spare-change')),
            ]),
            $p(self::PERMISSION_VIEW_REPORTS, t('View reports', category: 'spare-change')),
        ];
    }

    /** @return array<string, \Closure> */
    #[Override]
    protected function getSystemMessages(): array
    {
        $messages = [];

        foreach (Notifications::systemMessages() as $message) {
            $messages[(string) $message->getAttribute('key')] = static fn () => $message;
        }

        return $messages;
    }

    /** A campaign's title is part of its layout, like an entry's. */
    #[Override]
    protected function getNativeFields(): ?\Closure
    {
        return static function (FieldLayout $layout, array $fields): array {
            if ($layout->type === Campaign::class) {
                $fields[] = TitleField::class;
            }

            return $fields;
        };
    }

    /** A starter form, unless the configuration is arriving from another environment. */
    #[Override]
    protected function afterInstall(): void
    {
        if (app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->isApplyingExternalChanges) {
            return;
        }

        // A convenience, so never a reason for the install to fail: if project config is busy,
        // the admin creates a form under Spare Change → Settings → Donation forms instead.
        try {
            $this->forms->createDefault($this->getSettings()->getBaseCurrency());
        } catch (Throwable $e) {
            Log::warning('Spare Change could not create its starter donation form: '.$e->getMessage());
        }
    }

    /** Take Spare Change's own configuration with it, or a reinstall inherits stale forms. */
    #[Override]
    protected function afterUninstall(): void
    {
        if (! app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->isApplyingExternalChanges) {
            ProjectConfig::remove(self::HANDLE, 'Remove the Spare Change configuration');
        }
    }

    private function registerProjectConfig(): void
    {
        ProjectConfig::onAdd(Campaigns::CONFIG_FIELD_LAYOUT_KEY, fn ($event) => $this->campaigns->handleChangedFieldLayout($event))
            ->onUpdate(Campaigns::CONFIG_FIELD_LAYOUT_KEY, fn ($event) => $this->campaigns->handleChangedFieldLayout($event))
            ->onRemove(Campaigns::CONFIG_FIELD_LAYOUT_KEY, fn ($event) => $this->campaigns->handleChangedFieldLayout($event));

        // Forms and funds have no derived records; just forget the memoized copies.
        $reset = function (): void {
            $this->forms->reset();
            $this->funds->reset();
        };

        foreach ([Forms::CONFIG_KEY, Funds::CONFIG_KEY] as $key) {
            ProjectConfig::onAdd($key.'.{uid}', $reset)->onUpdate($key.'.{uid}', $reset)->onRemove($key.'.{uid}', $reset);
        }

        Event::listen(ProjectConfigRebuilt::class, function (ProjectConfigRebuilt $event): void {
            $config = [];

            foreach ($this->forms->getAllForms() as $form) {
                $config['forms'][$form->uid] = $form->getConfig();
            }

            foreach ($this->funds->getAllFunds() as $fund) {
                $config['funds'][$fund->uid] = $fund->getConfig();
            }

            $layout = Fields::getLayoutByType(Campaign::class);

            if ($layout->id !== null && ($layoutConfig = $layout->getConfig()) !== null) {
                $config['campaignFieldLayout'] = [$layout->uid => $layoutConfig];
            }

            $event->config[self::HANDLE] = $config;
        });
    }

    /** `craft.spareChange` in Twig, and a `spareChange` global for Twig and Blade alike. */
    private function registerTwig(): void
    {
        CraftVariable::macro('spareChange', fn () => app(SpareChangeVariable::class));

        Event::listen(TemplateGlobalsResolving::class, function (TemplateGlobalsResolving $event): void {
            $event->globals['spareChange'] = app(SpareChangeVariable::class);
        });
    }

    /**
     * Donor PII follows the user. Before-delete, because a hard delete nulls `donors.userId`
     * before anything that runs after the delete could read it.
     */
    private function registerUserDeletion(): void
    {
        Event::listen(ElementDeleting::class, function (ElementDeleting $event): void {
            if ($event->element instanceof User) {
                try {
                    $this->donors->handleUserBeforeDelete($event->element, $event->hardDelete);
                } catch (Throwable $e) {
                    Log::error('Spare Change could not process donor data for a deleted user: '.$e->getMessage());
                }
            }
        });

        Event::listen(ElementRestored::class, function (ElementRestored $event): void {
            if ($event->element instanceof User) {
                $this->donors->handleUserRestored($event->element);
            }
        });
    }

    private function registerGarbageCollection(): void
    {
        Event::listen(RunningGarbageCollection::class, function (RunningGarbageCollection $event): void {
            $event->garbageCollection->runActions([
                [DeletePartialElements::class, ['elementType' => Campaign::class, 'table' => Tables::CAMPAIGNS]],
                [DeletePartialElements::class, ['elementType' => Donation::class, 'table' => Tables::DONATIONS]],
                [DeletePartialElements::class, ['elementType' => Donor::class, 'table' => Tables::DONORS]],
            ]);

            $this->collectGarbage();
        });
    }
}
