<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\models;

use craft\base\Model;
use craft\helpers\App;
use justinholtweb\sparechange\helpers\Money;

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
 * @since 5.0.0
 */
class Settings extends Model
{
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
    public string $offlineInstructions = "Please make your check payable to our organization and include your donation reference.";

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

        if (preg_match('/^\$(\w+)$/', $value, $m) && App::env($m[1]) === null) {
            return '';
        }

        return (string)App::parseEnv($value);
    }

    public function isTestMode(): bool
    {
        if (is_bool($this->testMode)) {
            return $this->testMode;
        }

        return (bool)App::parseBooleanEnv($this->testMode);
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

            if (is_string($code) && strtoupper(trim($code)) === $currency && is_numeric($rate) && (float)$rate > 0) {
                return (string)$rate;
            }
        }

        return null;
    }

    /** @return string[] */
    public function getNotifyEmails(): array
    {
        $emails = array_filter(array_map('trim', preg_split('/[,;\s]+/', $this->notifyEmails) ?: []));

        return array_values(array_filter($emails, static fn(string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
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

            if (Money::isCurrency($code) && is_numeric($rate) && (float)$rate > 0) {
                $map[strtoupper(trim((string)$code))] = (string)$rate;
            }
        }

        return $map;
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        return [
            [['baseCurrency'], 'match', 'pattern' => '/^[A-Za-z]{3}$/'],
            [['stripeMode'], 'in', 'range' => [self::STRIPE_CHECKOUT, self::STRIPE_ELEMENTS]],
            [['paypalWebhookVerification'], 'in', 'range' => [self::PAYPAL_VERIFY_API, self::PAYPAL_VERIFY_CERTIFICATE]],
            [['onUserDelete'], 'in', 'range' => [self::ON_USER_DELETE_ANONYMIZE, self::ON_USER_DELETE_DETACH]],
            [['stripeFeePercent', 'paypalFeePercent'], 'integer', 'min' => 0, 'max' => 5000],
            [['stripeFeeFixed', 'paypalFeeFixed', 'rateLimit', 'minSubmitSeconds', 'cardTestingThreshold'], 'integer', 'min' => 0],
            [['receiptPadding'], 'integer', 'min' => 1, 'max' => 12],
            [['abandonAfterHours'], 'integer', 'min' => 1],
            [['webhookRetentionDays', 'portalLinkMinutes'], 'integer', 'min' => 1],
            [['stripeWebhookTolerance'], 'integer', 'min' => 0],
            [['receiptPrefix'], 'match', 'pattern' => '/^[A-Za-z0-9\-_\/]*$/'],
            [['campaignUriFormat', 'fundraiserUriFormat'], 'validateUriFormat'],
            [['donationPath', 'portalPath', 'fundraiserStartPath'], 'match', 'pattern' => '/^[a-z0-9\-_\/]+$/i'],
            [['notifyEmails'], 'validateEmails'],
        ];
    }

    /** A URI format must contain `{slug}`, or every campaign would claim the same URL. */
    public function validateUriFormat(string $attribute): void
    {
        $value = trim((string)$this->$attribute, '/');

        if ($value !== '' && !str_contains($value, '{slug}')) {
            $this->addError($attribute, \Craft::t('spare-change', 'The URI format must contain {slug}.', ['slug' => '{slug}']));
        }
    }

    public function validateEmails(string $attribute): void
    {
        foreach (array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)$this->$attribute) ?: [])) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->addError($attribute, \Craft::t('spare-change', '{email} is not a valid email address.', ['email' => $email]));
            }
        }
    }

    /**
     * Typed int properties fatal on the empty string a cleared number field posts, so blanks keep
     * the default.
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        if (is_array($values)) {
            $defaults = new \ReflectionClass(self::class);

            foreach ($values as $name => $value) {
                if (!$defaults->hasProperty($name)) {
                    continue;
                }

                $type = $defaults->getProperty($name)->getType();

                if ($type instanceof \ReflectionNamedType && $type->getName() === 'int') {
                    if ($value === '' || $value === null) {
                        unset($values[$name]);
                    } elseif (is_numeric($value)) {
                        $values[$name] = (int)$value;
                    }
                }

                if ($type instanceof \ReflectionNamedType && $type->getName() === 'bool' && is_string($value)) {
                    $values[$name] = in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
                }

                if ($name === 'exchangeRates') {
                    $map = [];

                    foreach (is_array($value) ? $value : [] as $key => $row) {
                        $code = is_array($row) ? ($row['currency'] ?? null) : $key;
                        $rate = is_array($row) ? ($row['rate'] ?? null) : $row;

                        if (Money::isCurrency($code) && is_numeric($rate) && (float)$rate > 0) {
                            $map[strtoupper(trim((string)$code))] = (string)$rate;
                        }
                    }

                    $values[$name] = $map;
                }
            }
        }

        parent::setAttributes($values, $safeOnly);
    }
}
