<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Env;
use Illuminate\Validation\Rule;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\Concerns\NormalizesInput;

use function CraftCms\Cms\t;

/**
 * Spare Change's settings.
 *
 * Stored in project config through Craft's plugin settings. Every credential is meant to be an
 * environment variable reference (`$STRIPE_SECRET_KEY`) and is read through {@see self::env()};
 * the settings screens say so, and the YAML never needs to hold a live key.
 *
 * Nothing here is `required`: a fresh install must be able to save any one setting before the
 * gateway credentials exist.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Settings extends PluginSettings
{
    use NormalizesInput;

    // Constants
    // =========================================================================

    public const STRIPE_CHECKOUT = 'checkout';

    public const STRIPE_ELEMENTS = 'elements';

    public const PAYPAL_VERIFY_API = 'api';

    public const PAYPAL_VERIFY_CERTIFICATE = 'certificate';

    public const ON_USER_DELETE_ANONYMIZE = 'anonymize';

    public const ON_USER_DELETE_DETACH = 'detach';

    // Properties
    // =========================================================================

    // General ------------------------------------------------------------------

    /** The currency goals, totals and reports are kept in. */
    public string $baseCurrency = 'USD';

    /** Test mode: test keys, donations flagged as tests and kept out of every total. Env-able. */
    public string|bool $testMode = false;

    /** URI format for campaign pages. `{slug}` is the campaign's slug. */
    public string $campaignUriFormat = 'donate/{slug}';

    /** URI format for peer-to-peer fundraiser pages (Pro). */
    public string $fundraiserUriFormat = 'fundraise/{slug}';

    /** Site template for campaign pages. Empty = the plugin's own, overridable by copying it. */
    public string $campaignTemplate = '';

    /** The thank-you / receipt page: `<path>/<reference>`. */
    public string $donationPath = 'donation';

    /** The donor portal (Pro). */
    public string $portalPath = 'donor-portal';

    /** Where supporters start a fundraiser page (Pro): `<path>/<campaign slug>`. */
    public string $fundraiserStartPath = 'fundraise/start';

    // Stripe -------------------------------------------------------------------

    public bool $stripeEnabled = false;

    public string $stripeMode = self::STRIPE_CHECKOUT;

    public string $stripePublishableKey = '$STRIPE_PUBLISHABLE_KEY';

    public string $stripeSecretKey = '$STRIPE_SECRET_KEY';

    public string $stripeWebhookSecret = '$STRIPE_WEBHOOK_SECRET';

    public string $stripeTestPublishableKey = '$STRIPE_TEST_PUBLISHABLE_KEY';

    public string $stripeTestSecretKey = '$STRIPE_TEST_SECRET_KEY';

    public string $stripeTestWebhookSecret = '$STRIPE_TEST_WEBHOOK_SECRET';

    /** Seconds a Stripe signature stays valid, as in Stripe's own libraries. */
    public int $stripeWebhookTolerance = 300;

    /** Fee recovery rate, basis points (290 = 2.9%). */
    public int $stripeFeePercent = 290;

    /** Fee recovery fixed part, minor units of the donation's currency. */
    public int $stripeFeeFixed = 30;

    // PayPal -------------------------------------------------------------------

    public bool $paypalEnabled = false;

    public string $paypalClientId = '$PAYPAL_CLIENT_ID';

    public string $paypalSecret = '$PAYPAL_SECRET';

    public string $paypalWebhookId = '$PAYPAL_WEBHOOK_ID';

    public string $paypalSandboxClientId = '$PAYPAL_SANDBOX_CLIENT_ID';

    public string $paypalSandboxSecret = '$PAYPAL_SANDBOX_SECRET';

    public string $paypalSandboxWebhookId = '$PAYPAL_SANDBOX_WEBHOOK_ID';

    public string $paypalBrandName = '';

    /**
     * How PayPal webhooks are verified: `api` asks PayPal's verify-webhook-signature endpoint
     * (no certificate trust needed); `certificate` verifies offline against PayPal's certificate,
     * fetched without redirects from PayPal's hosts and chained to a trusted CA.
     */
    public string $paypalWebhookVerification = self::PAYPAL_VERIFY_API;

    public int $paypalFeePercent = 349;

    public int $paypalFeeFixed = 49;

    // Offline ------------------------------------------------------------------

    public bool $offlineEnabled = true;

    public string $offlineLabel = 'Pay by check or bank transfer';

    public string $offlineInstructions = 'Please make your check payable to our organization and include your donation reference.';

    // Receipts -----------------------------------------------------------------

    public string $receiptPrefix = 'SC-';

    public int $receiptPadding = 5;

    /** Restart the sequence every calendar year (`SC-2026-00001`). */
    public bool $receiptYearly = true;

    public string $organizationName = '';

    public string $organizationAddress = '';

    /** EIN, registered charity number, etc. Printed on receipts and statements. */
    public string $organizationTaxId = '';

    public string $receiptFooter = 'No goods or services were provided in exchange for this contribution.';

    // Email --------------------------------------------------------------------

    public bool $sendReceipts = true;

    /** Comma-separated addresses told about every paid donation. */
    public string $notifyEmails = '';

    /** Send email from a queue job rather than during the webhook request. */
    public bool $queueEmails = true;

    // Spam & abuse -------------------------------------------------------------

    /** Payments a single IP may start per hour. 0 = unlimited. */
    public int $rateLimit = 10;

    /** A form submitted faster than this after rendering is a bot. */
    public int $minSubmitSeconds = 2;

    /** Failed payments from one IP in an hour before it may not start another. 0 = off. */
    public int $cardTestingThreshold = 3;

    // Privacy & housekeeping ---------------------------------------------------

    public string $onUserDelete = self::ON_USER_DELETE_ANONYMIZE;

    /** Pending donations older than this are closed as abandoned. */
    public int $abandonAfterHours = 48;

    /** Processed webhook payloads are pruned after this many days (the rows stay). */
    public int $webhookRetentionDays = 90;

    // Pro ----------------------------------------------------------------------

    /** Rates into the base currency: `['EUR' => '1.08']` means 1 EUR = 1.08 base. */
    public array $exchangeRates = [];

    public bool $giftAidEnabled = false;

    public string $giftAidDeclaration = 'I am a UK taxpayer and understand that if I pay less Income Tax and/or Capital Gains Tax than the amount of Gift Aid claimed on all my donations in that tax year it is my responsibility to pay any difference.';

    public bool $portalEnabled = true;

    public int $portalLinkMinutes = 60;

    public bool $fundraisersEnabled = true;

    public bool $sendTributeCards = true;

    // Public Methods
    // =========================================================================

    /** Resolves a setting that may be an environment variable reference. Unset variables → `''`. */
    public static function env(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (preg_match('/^\$(\w+)$/', $value, $m) && Env::get($m[1]) === null) {
            return '';
        }

        return (string) Env::parse($value);
    }

    public function isTestMode(): bool
    {
        if (is_bool($this->testMode)) {
            return $this->testMode;
        }

        return (bool) Env::parseBoolean($this->testMode);
    }

    public function getBaseCurrency(): string
    {
        return Money::isCurrency($this->baseCurrency) ? strtoupper($this->baseCurrency) : 'USD';
    }

    /** The rate converting one unit of `$currency` into the base currency, or null if unknown. */
    public function rateFor(string $currency): ?string
    {
        $currency = strtoupper($currency);

        if ($currency === $this->getBaseCurrency()) {
            return '1';
        }

        foreach ($this->exchangeRates as $key => $row) {
            // Editable tables post rows as lists; settings saved by hand are a map.
            $code = is_array($row) ? ($row['currency'] ?? null) : $key;
            $rate = is_array($row) ? ($row['rate'] ?? null) : $row;

            if (is_string($code) && strtoupper(trim($code)) === $currency && is_numeric($rate) && (float) $rate > 0) {
                return (string) $rate;
            }
        }

        return null;
    }

    /** @return string[] */
    public function getNotifyEmails(): array
    {
        $emails = array_filter(array_map('trim', preg_split('/[,;\s]+/', $this->notifyEmails) ?: []));

        return array_values(array_filter($emails, static fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /**
     * Normalises the exchange-rate table to `[CODE => 'rate']` whichever shape it arrived in.
     *
     * @return array<string,string>
     */
    public function getExchangeRateMap(): array
    {
        $map = [];

        foreach ($this->exchangeRates as $key => $row) {
            $code = is_array($row) ? ($row['currency'] ?? null) : $key;
            $rate = is_array($row) ? ($row['rate'] ?? null) : $row;

            if (Money::isCurrency($code) && is_numeric($rate) && (float) $rate > 0) {
                $map[strtoupper(trim((string) $code))] = (string) $rate;
            }
        }

        return $map;
    }

    /** @param array<string, mixed>|object $config */
    public function __construct(array|object $config = [])
    {
        parent::__construct(static::normalizeInput(self::prepare(is_object($config) ? (array) $config : $config)));
    }

    /** @param array<string, mixed> $values */
    #[\Override]
    public function setAttributes($values): void
    {
        parent::setAttributes(static::normalizeInput(self::prepare($values)));
    }

    #[\Override]
    public function getRules(): array
    {
        $path = ['nullable', 'regex:/^[a-z0-9\-_\/]+$/i'];

        return [
            'baseCurrency' => ['regex:/^[A-Za-z]{3}$/'],
            'stripeMode' => [Rule::in([self::STRIPE_CHECKOUT, self::STRIPE_ELEMENTS])],
            'paypalWebhookVerification' => [Rule::in([self::PAYPAL_VERIFY_API, self::PAYPAL_VERIFY_CERTIFICATE])],
            'onUserDelete' => [Rule::in([self::ON_USER_DELETE_ANONYMIZE, self::ON_USER_DELETE_DETACH])],
            'stripeFeePercent' => ['integer', 'min:0', 'max:5000'],
            'paypalFeePercent' => ['integer', 'min:0', 'max:5000'],
            'stripeFeeFixed' => ['integer', 'min:0'],
            'paypalFeeFixed' => ['integer', 'min:0'],
            'rateLimit' => ['integer', 'min:0'],
            'minSubmitSeconds' => ['integer', 'min:0'],
            'cardTestingThreshold' => ['integer', 'min:0'],
            'receiptPadding' => ['integer', 'min:1', 'max:12'],
            'abandonAfterHours' => ['integer', 'min:1'],
            'webhookRetentionDays' => ['integer', 'min:1'],
            'portalLinkMinutes' => ['integer', 'min:1'],
            'stripeWebhookTolerance' => ['integer', 'min:0'],
            'receiptPrefix' => ['nullable', 'regex:/^[A-Za-z0-9\-_\/]*$/'],
            'donationPath' => $path,
            'portalPath' => $path,
            'fundraiserStartPath' => $path,
        ];
    }

    /**
     * The settings as the settings screen and project config see them. The exchange rates are a
     * `CODE => rate` map in the model but rows (`currency`, `rate`) for the screen's table, which
     * fails on a map; {@see self::prepare()} turns rows back into the map on load.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function validationData(): array
    {
        $data = parent::validationData();
        $data['exchangeRates'] = array_map(
            static fn (string $code, string $rate) => ['currency' => $code, 'rate' => $rate],
            array_keys($this->getExchangeRateMap()),
            array_values($this->getExchangeRateMap()),
        );

        return $data;
    }

    #[\Override]
    public function attributeLabels(): array
    {
        return [
            'baseCurrency' => t('Base currency', category: 'spare-change'),
            'receiptPrefix' => t('Receipt prefix', category: 'spare-change'),
            'notifyEmails' => t('Staff notification emails', category: 'spare-change'),
            'campaignUriFormat' => t('Campaign URI format', category: 'spare-change'),
            'fundraiserUriFormat' => t('Fundraiser URI format', category: 'spare-change'),
        ];
    }

    #[\Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        parent::validate($attributeNames, $clearErrors);

        if ($attributeNames === null) {
            $this->validateUriFormat('campaignUriFormat');
            $this->validateUriFormat('fundraiserUriFormat');
            $this->validateEmails('notifyEmails');
        }

        return $this->errors()->isEmpty();
    }

    /** A URI format must contain `{slug}`, or every campaign would claim the same URL. */
    public function validateUriFormat(string $attribute): void
    {
        $value = trim((string) $this->$attribute, '/');

        if ($value !== '' && ! str_contains($value, '{slug}')) {
            $this->errors()->add($attribute, t('The URI format must contain {slug}.', ['slug' => '{slug}'], category: 'spare-change'));
        }
    }

    public function validateEmails(string $attribute): void
    {
        foreach (array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $this->$attribute) ?: [])) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->errors()->add($attribute, t('{email} is not a valid email address.', ['email' => $email], category: 'spare-change'));
            }
        }
    }

    /**
     * The exchange-rate table arrives as a list of rows from the CP and as a map from config
     * files; store it as a map.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function prepare(array $values): array
    {
        if (array_key_exists('testMode', $values) && $values['testMode'] === null) {
            $values['testMode'] = false;
        }

        if (array_key_exists('exchangeRates', $values)) {
            $map = [];

            foreach (is_array($values['exchangeRates']) ? $values['exchangeRates'] : [] as $key => $row) {
                $code = is_array($row) ? ($row['currency'] ?? null) : $key;
                $rate = is_array($row) ? ($row['rate'] ?? null) : $row;

                if (Money::isCurrency($code) && is_numeric($rate) && (float) $rate > 0) {
                    $map[strtoupper(trim((string) $code))] = (string) $rate;
                }
            }

            $values['exchangeRates'] = $map;
        }

        return $values;
    }
}
