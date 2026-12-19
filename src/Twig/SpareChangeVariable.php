<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Twig;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Support\Query;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Elements\Queries\CampaignQuery;
use JustinHoltWeb\SpareChange\Elements\Queries\DonationQuery;
use JustinHoltWeb\SpareChange\Gateways\GatewayInterface;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Plugin;
use Twig\Markup;

use function CraftCms\Cms\site_url;

/**
 * `craft.spareChange` — the Twig API.
 *
 * ```twig
 * {{ craft.spareChange.donationForm('donate', { campaign: campaign }) }}
 * {{ craft.spareChange.progress(campaign) }}
 * {% for gift in craft.spareChange.donorWall(campaign, 12) %}{{ gift.publicName }}{% endfor %}
 * ```
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class SpareChangeVariable
{
    /** Campaigns (live, top-level by default). */
    public function campaigns(array $criteria = []): CampaignQuery
    {
        return new CampaignQuery(['topLevel' => true] + $criteria);
    }

    /** One campaign by slug or id. */
    public function campaign(string|int $slugOrId): ?Campaign
    {
        return is_int($slugOrId) || ctype_digit((string) $slugOrId)
            ? Campaign::find()->id((int) $slugOrId)->one()
            : Campaign::find()->slug(Query::escapeParam((string) $slugOrId))->one();
    }

    /** Donations — a full element query, for templates that list gifts. */
    public function donations(array $criteria = []): DonationQuery
    {
        return new DonationQuery($criteria);
    }

    /**
     * A donation by reference, only with its signed access key (the one in its receipt link).
     */
    public function donation(string $reference, ?string $access = null): ?Donation
    {
        $plugin = Plugin::getInstance();

        if (! $plugin->receipts->verifyAccess($reference, $access)) {
            return null;
        }

        return $plugin->donations->getDonationByReference($reference);
    }

    public function form(string $handle): ?DonationForm
    {
        return Plugin::getInstance()->forms->getFormByHandle($handle);
    }

    /** @return DonationForm[] */
    public function forms(): array
    {
        return Plugin::getInstance()->forms->getAllForms();
    }

    /**
     * Renders the donation form (`_front/_form.twig`, overridable).
     *
     * @param  array{campaign?: Campaign|null, registerAssets?: bool}  $options
     */
    public function donationForm(?string $handle = null, array $options = []): Markup
    {
        $plugin = Plugin::getInstance();
        $campaign = $options['campaign'] ?? null;
        $form = $handle !== null ? $plugin->forms->getFormByHandle($handle) : null;
        $form ??= $campaign instanceof Campaign ? $campaign->getForm() : ($plugin->forms->getAllForms()[0] ?? null);

        if ($form === null) {
            return new Markup('', 'UTF-8');
        }

        if (($options['registerAssets'] ?? true) !== false) {
            $plugin->registerFrontendAssets();
        }

        return new Markup(Templates::render('_form', [
            'form' => $form,
            'campaign' => $campaign instanceof Campaign ? $campaign : null,
            'options' => $options,
        ] + $this->formContext($form)), 'UTF-8');
    }

    /** A progress bar for a campaign (`_front/_progress.twig`). */
    public function progress(Campaign $campaign): Markup
    {
        return new Markup(Templates::render('_progress', ['campaign' => $campaign]), 'UTF-8');
    }

    /**
     * Recent gifts for a donor wall; `gift.publicName` honours "give anonymously".
     *
     * @return Donation[]
     */
    public function donorWall(Campaign $campaign, int $limit = 10): array
    {
        return Plugin::getInstance()->campaigns->getRecentDonations($campaign, max(1, min(100, $limit)));
    }

    /**
     * Live fundraiser pages under a campaign, top raisers first (Pro).
     *
     * @return Campaign[]
     */
    public function fundraisers(Campaign $campaign, int $limit = 10): array
    {
        return Plugin::getInstance()->allows('fundraisers') ? $campaign->getFundraisers($limit) : [];
    }

    /** @return Fund[] */
    public function funds(): array
    {
        return Plugin::getInstance()->allows('funds') ? Plugin::getInstance()->funds->getEnabledFunds() : [];
    }

    /** The donor signed in to the portal, or null (Pro). */
    public function currentDonor(): ?Donor
    {
        return Plugin::getInstance()->allows('portal') ? Plugin::getInstance()->portal->getCurrentDonor() : null;
    }

    /** Formats minor units: `{{ craft.spareChange.money(2500, 'USD') }}` → "$25.00". */
    /** Minor units as a plain decimal string ("19.99"), for form values. Never through a float. */
    public function decimal(int $minor, ?string $currency = null): string
    {
        return Money::toDecimal($minor, $currency ?? Plugin::getInstance()->getSettings()->getBaseCurrency());
    }

    /** A freshly signed render time for the form's `sc-ts` field, for a hand-built form. */
    public function timestamp(): string
    {
        return Plugin::getInstance()->spam->timestampValue();
    }

    /** A donation's printable receipt. */
    public function printUrl(Donation $donation): string
    {
        return Plugin::getInstance()->receipts->printUrl($donation);
    }

    /**
     * The name to extend or include for one of Spare Change's front-end templates, honouring a
     * site's override: `{% extends craft.spareChange.template('_layout') %}`.
     */
    public function template(string $name): string
    {
        return Templates::path($name);
    }

    /** A donor's statement for a year, by its signed link (Pro). */
    public function statementUrl(Donor $donor, int $year): string
    {
        return Plugin::getInstance()->statements->statementUrl($donor, $year);
    }

    /** The site's sign-in page. */
    public function loginUrl(): string
    {
        $path = app(GeneralConfig::class)->routing->loginPath ?? null;

        return site_url(is_string($path) && $path !== '' ? $path : 'login');
    }

    public function money(int $minor, ?string $currency = null, bool $trimWhole = false): string
    {
        return Money::format($minor, $currency ?? Plugin::getInstance()->getSettings()->getBaseCurrency(), $trimWhole);
    }

    public function isPro(): bool
    {
        return Plugin::getInstance()->isPro();
    }

    /** Whether Pro can be bought yet. The control panel hides Pro upsells until it can. */
    public function offersPro(): bool
    {
        return Plugin::$offerPro;
    }

    /** Where the donor portal lives. */
    public function portalUrl(): string
    {
        return site_url(trim(Plugin::getInstance()->getSettings()->portalPath, '/'));
    }

    /** The URL a supporter starts a fundraiser page under `$campaign` at (Pro). */
    public function startFundraiserUrl(Campaign $campaign): ?string
    {
        if (! Plugin::getInstance()->allows('fundraisers') || ! $campaign->allowFundraisers || ! Plugin::getInstance()->getSettings()->fundraisersEnabled) {
            return null;
        }

        return site_url(trim(Plugin::getInstance()->getSettings()->fundraiserStartPath, '/').'/'.$campaign->slug);
    }

    /**
     * Everything the form template needs besides the form, computed once.
     *
     * @return array<string,mixed>
     */
    public function formContext(DonationForm $form): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $isPro = $plugin->isPro();
        $frequencies = $form->getFrequencies($isPro);
        $recurring = count($frequencies) > 1 || $frequencies[0]->isRecurring();
        $gateways = $plugin->gateways->getAvailableGateways($form, false);
        $funds = [];

        if ($plugin->allows('funds')) {
            foreach ($form->funds as $uid) {
                $fund = $plugin->funds->getFundByUid((string) $uid);

                if ($fund !== null && $fund->enabled) {
                    $funds[] = $fund;
                }
            }
        }

        $feeRates = [];

        foreach ($gateways as $gateway) {
            $feeRates[$gateway->getHandle()] = $gateway->getFeeRate();
        }

        return [
            'isPro' => $isPro,
            'frequencies' => $frequencies,
            'currencies' => $form->getCurrencies($isPro, $settings),
            'levels' => $form->getLevels(null, $settings),
            'gateways' => $gateways,
            'recurringGateways' => array_values(array_map(static fn (GatewayInterface $g) => $g->getHandle(), array_filter($gateways, static fn (GatewayInterface $g) => $g->supportsRecurring()))),
            'hasRecurring' => $recurring,
            'funds' => $funds,
            'feeRecovery' => $plugin->allows('feeRecovery') ? $form->feeRecovery : DonationForm::FEES_OFF,
            'feeRates' => $feeRates,
            'tributes' => $plugin->allows('tributes') && $form->tributes,
            'giftAid' => $plugin->allows('giftAid') && $settings->giftAidEnabled && $form->giftAid,
            'giftAidDeclaration' => $settings->giftAidDeclaration,
            'timestamp' => $plugin->spam->timestampValue(),
            'stripe' => $plugin->gateways->getGatewayByHandle('stripe')?->getClientConfig($settings->isTestMode()) ?? [],
            'testMode' => $settings->isTestMode(),
            // Commerce mode returns with Commerce 6; until then a 5.x Commerce form shows a notice.
            'commerceMode' => $form->getPaymentMode()->value === 'commerce',
            'exponent' => Money::exponent($form->currency),
        ];
    }
}
