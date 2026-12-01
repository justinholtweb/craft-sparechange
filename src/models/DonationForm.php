<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\models;

use Craft;
use craft\base\Model;
use craft\validators\HandleValidator;
use justinholtweb\sparechange\enums\Frequency;
use justinholtweb\sparechange\enums\PaymentMode;
use justinholtweb\sparechange\helpers\Money;

/**
 * A donation form: what a donor may choose. Project config (`spare-change.forms.{uid}`).
 *
 * Everything the public form accepts is checked against *this*, never against the request — a
 * level, a frequency, a currency or a fund the form doesn't offer is refused even when somebody
 * posts it.
 *
 * Amounts are minor units of {@see self::$currency}.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationForm extends Model
{
    // Constants
    // =========================================================================

    public const FEES_OFF = 'off';
    public const FEES_OPTIONAL = 'optional';
    public const FEES_ALWAYS = 'always';

    // Properties
    // =========================================================================

    public ?string $uid = null;
    public string $name = '';
    public string $handle = '';
    public string $currency = 'USD';

    /** Other currencies the donor may pick (Pro multi-currency). Levels are converted at the configured rate. */
    public array $currencies = [];

    /** @var array<int,array<string,mixed>> Suggested amounts: `amount` (minor units) and an optional `label`. */
    public array $levels = [];

    /** Which level is preselected, by amount. 0 = none. */
    public int $defaultAmount = 0;

    public bool $allowCustomAmount = true;
    public int $minAmount = 100;
    /** 0 = no maximum. */
    public int $maxAmount = 0;

    /** @var string[] Frequency values. Anything but `once` needs Pro. */
    public array $frequencies = ['once'];
    public string $defaultFrequency = 'once';

    public string $feeRecovery = self::FEES_OFF;
    public bool $feeRecoveryDefault = true;

    public bool $tributes = false;

    /** @var string[] Fund uids the donor may choose from. Empty = no choice. */
    public array $funds = [];
    /** Fund uid applied when the donor doesn't choose (or there's no choice). */
    public string $defaultFund = '';

    /** @var string[] Gateway handles; empty = every enabled gateway. */
    public array $gateways = [];

    public bool $askAddress = false;
    public bool $askPhone = false;
    public bool $allowAnonymous = true;
    public bool $allowComment = true;
    public bool $giftAid = false;

    public string $paymentMode = 'standalone';

    public string $heading = '';
    public string $intro = '';
    public string $submitLabel = '';

    // Public Methods
    // =========================================================================

    public function getPaymentMode(): PaymentMode
    {
        return PaymentMode::tryFrom($this->paymentMode) ?? PaymentMode::Standalone;
    }

    /**
     * The frequencies on offer in this edition.
     *
     * @return Frequency[]
     */
    public function getFrequencies(bool $isPro): array
    {
        $out = [];

        foreach ($this->frequencies as $value) {
            $frequency = Frequency::tryFrom((string)$value);

            if ($frequency === null || ($frequency->isRecurring() && (!$isPro || $this->getPaymentMode() === PaymentMode::Commerce))) {
                continue;
            }

            $out[$frequency->value] = $frequency;
        }

        if ($out === []) {
            $out['once'] = Frequency::Once;
        }

        return array_values($out);
    }

    /**
     * Currencies the donor may choose: the form's own, plus (Pro) others with a configured rate.
     *
     * @return string[]
     */
    public function getCurrencies(bool $isPro, ?Settings $settings = null): array
    {
        $out = [Money::currency($this->currency)];

        if ($isPro && $this->getPaymentMode() === PaymentMode::Standalone) {
            foreach ($this->currencies as $code) {
                if (!Money::isCurrency($code)) {
                    continue;
                }

                $code = strtoupper((string)$code);

                if ($settings === null || $settings->rateFor($code) !== null) {
                    $out[] = $code;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Suggested amounts, converted into `$currency` when it isn't the form's own and rounded to a
     * whole unit so a converted level still reads like a level ("€23", not "€23.17").
     *
     * @return array<int,array{amount:int,label:string,default:bool}>
     */
    public function getLevels(?string $currency = null, ?Settings $settings = null): array
    {
        $currency = $currency !== null ? strtoupper($currency) : strtoupper($this->currency);
        $levels = [];

        foreach ($this->levels as $level) {
            $amount = (int)($level['amount'] ?? 0);

            if ($amount <= 0) {
                continue;
            }

            if ($currency !== strtoupper($this->currency) && $settings !== null) {
                $from = $settings->rateFor($this->currency);
                $to = $settings->rateFor($currency);

                if ($from === null || $to === null) {
                    continue;
                }

                $rate = (string)((float)$from / (float)$to);
                $unit = 10 ** Money::exponent($currency);
                $amount = max($unit, (int)(round(Money::convert($amount, $this->currency, $currency, $rate) / $unit) * $unit));
            }

            $levels[] = [
                'amount' => $amount,
                'label' => (string)($level['label'] ?? ''),
                'default' => (int)($level['amount'] ?? 0) === $this->defaultAmount,
            ];
        }

        return $levels;
    }

    public function getSubmitLabel(): string
    {
        return $this->submitLabel !== '' ? $this->submitLabel : Craft::t('spare-change', 'Donate');
    }

    /** @return array<string,mixed> */
    public function getConfig(): array
    {
        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'currency' => strtoupper($this->currency),
            'currencies' => array_values(array_map('strtoupper', array_filter($this->currencies, [Money::class, 'isCurrency']))),
            'levels' => array_values(array_map(static fn(array $l) => ['amount' => (int)$l['amount'], 'label' => (string)($l['label'] ?? '')], $this->levels)),
            'defaultAmount' => $this->defaultAmount,
            'allowCustomAmount' => $this->allowCustomAmount,
            'minAmount' => $this->minAmount,
            'maxAmount' => $this->maxAmount,
            'frequencies' => array_values($this->frequencies),
            'defaultFrequency' => $this->defaultFrequency,
            'feeRecovery' => $this->feeRecovery,
            'feeRecoveryDefault' => $this->feeRecoveryDefault,
            'tributes' => $this->tributes,
            'funds' => array_values($this->funds),
            'defaultFund' => $this->defaultFund,
            'gateways' => array_values($this->gateways),
            'askAddress' => $this->askAddress,
            'askPhone' => $this->askPhone,
            'allowAnonymous' => $this->allowAnonymous,
            'allowComment' => $this->allowComment,
            'giftAid' => $this->giftAid,
            'paymentMode' => $this->paymentMode,
            'heading' => $this->heading,
            'intro' => $this->intro,
            'submitLabel' => $this->submitLabel,
        ];
    }

    /**
     * Project config unpacks lists into arrays and may hand back packed associative arrays and
     * strings for bools; normalise on the way in.
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        if (is_array($values)) {
            foreach (['currencies', 'levels', 'frequencies', 'funds', 'gateways'] as $list) {
                if (array_key_exists($list, $values) && !is_array($values[$list])) {
                    $values[$list] = $values[$list] === '' || $values[$list] === null ? [] : (array)$values[$list];
                }
            }

            foreach (['defaultAmount', 'minAmount', 'maxAmount'] as $int) {
                if (array_key_exists($int, $values)) {
                    $values[$int] = is_numeric($values[$int]) ? (int)$values[$int] : 0;
                }
            }

            foreach (['allowCustomAmount', 'feeRecoveryDefault', 'tributes', 'askAddress', 'askPhone', 'allowAnonymous', 'allowComment', 'giftAid'] as $bool) {
                if (array_key_exists($bool, $values)) {
                    $values[$bool] = (bool)$values[$bool];
                }
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        return [
            [['name', 'handle', 'currency'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['handle'], HandleValidator::class],
            [['currency'], 'match', 'pattern' => '/^[A-Za-z]{3}$/'],
            [['minAmount', 'maxAmount', 'defaultAmount'], 'integer', 'min' => 0],
            [['feeRecovery'], 'in', 'range' => [self::FEES_OFF, self::FEES_OPTIONAL, self::FEES_ALWAYS]],
            [['paymentMode'], 'in', 'range' => [PaymentMode::Standalone->value, PaymentMode::Commerce->value]],
            [['defaultFrequency'], 'in', 'range' => array_map(static fn(Frequency $f) => $f->value, Frequency::cases())],
            [['levels'], 'validateLevels', 'skipOnEmpty' => false],
            [['maxAmount'], 'validateRange'],
        ];
    }

    public function validateLevels(string $attribute): void
    {
        if ($this->levels === [] && !$this->allowCustomAmount) {
            $this->addError($attribute, Craft::t('spare-change', 'Add at least one amount, or allow a custom amount.'));

            return;
        }

        foreach ($this->levels as $level) {
            if (!is_array($level) || !isset($level['amount']) || (int)$level['amount'] <= 0) {
                $this->addError($attribute, Craft::t('spare-change', 'Every amount must be greater than zero.'));

                return;
            }
        }
    }

    public function validateRange(string $attribute): void
    {
        if ($this->maxAmount > 0 && $this->maxAmount < $this->minAmount) {
            $this->addError($attribute, Craft::t('spare-change', 'The maximum must be at least the minimum.'));
        }
    }
}
