<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Enums\Frequency;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Plugin;

beforeEach(function () {
    $this->form = $this->makeForm();
    $this->campaign = $this->makeCampaign(['formUid' => $this->form->uid]);
    $this->build = fn (array $over = []) => $this->plugin()->donations->build($this->input($this->campaign, $over));
});

describe('forms', function () {
    it('registers a valid form and reads it back by handle', function () {
        expect($this->form->validate())->toBeTrue();
        $read = $this->plugin()->forms->getFormByHandle('chkForm');
        expect($read?->uid)->toBe($this->form->uid)->and($read->levels[1]['amount'])->toBe(5000);
    });

    it('won’t reuse a handle', function () {
        $dup = new DonationForm(['name' => 'chk Dup', 'handle' => 'chkForm', 'currency' => 'USD', 'levels' => [['amount' => 100]]]);
        expect($this->plugin()->forms->saveForm($dup))->toBeFalse();
    });

    it('needs an amount or a custom amount, and a sane range', function () {
        expect((new DonationForm(['name' => 'chk Bad', 'handle' => 'chkBad', 'currency' => 'USD', 'levels' => [], 'allowCustomAmount' => false]))->validate())->toBeFalse()
            ->and((new DonationForm(['name' => 'chk R', 'handle' => 'chkR', 'currency' => 'USD', 'minAmount' => 500, 'maxAmount' => 100]))->validate())->toBeFalse();
    });

    it('offers recurring frequencies and other currencies only on Pro', function () {
        $settings = $this->plugin()->getSettings();
        $values = fn (array $fs) => array_map(fn (Frequency $f) => $f->value, $fs);

        expect($values($this->form->getFrequencies(false)))->toBe(['once'])
            ->and($values($this->form->getFrequencies(true)))->toBe(['once', 'monthly', 'yearly'])
            ->and($this->form->getCurrencies(false, $settings))->toBe(['USD'])
            ->and($this->form->getCurrencies(true, $settings))->toBe(['USD', 'EUR', 'GBP']);
    });

    it('converts levels to whole units in another currency', function () {
        $levels = $this->form->getLevels('EUR', $this->plugin()->getSettings());
        expect($levels[0]['amount'] % 100)->toBe(0)->and($levels[0]['amount'])->toBeGreaterThan(0);
    });
});

describe('campaigns', function () {
    it('saves live with its goal, its form and a URL from the URI format', function () {
        $read = Campaign::find()->id($this->campaign->id)->one();

        expect($read->goalAmount)->toBe(100000)
            ->and($read->getStatus())->toBe(Campaign::STATUS_LIVE)
            ->and($read->getIsAcceptingDonations())->toBeTrue()
            ->and($read->getForm()?->handle)->toBe('chkForm')
            ->and((string) $read->getUrl())->toContain('donate/chk-clean-water');
    });

    it('has ended after its end date and takes nothing', function () {
        $c = new Campaign(['title' => 'chk Ended', 'endDate' => new DateTime('-1 day'), 'startDate' => new DateTime('-10 days')]);
        expect($c->getStatus())->toBe(Campaign::STATUS_ENDED)->and($c->getIsAcceptingDonations())->toBeFalse();
    });

    it('refuses an end before the start, and an unreadable goal', function () {
        $c = new Campaign(['title' => 'chk Backwards', 'startDate' => new DateTime('+2 days'), 'endDate' => new DateTime('+1 day')]);
        expect($c->validate())->toBeFalse()->and($c->errors()->has('endDate'))->toBeTrue();

        $g = new Campaign(['title' => 'chk Goal']);
        $g->setGoalAmountDecimal('lots');
        expect($g->validate())->toBeFalse()->and($g->errors()->has('goalAmount'))->toBeTrue();
    });
});

describe('the public form is checked against the form, not the request', function () {
    it('accepts a level, and a non-level amount as a custom amount', function () {
        [$d] = ($this->build)();
        [$c] = ($this->build)(['amount' => '12.34']);
        expect($d?->amount)->toBe(2500)->and($d->totalAmount)->toBe(2500)->and($c?->amount)->toBe(1234);
    });

    it('refuses out-of-range, negative and malformed amounts', function (array $over, string $field) {
        [$d, $e] = ($this->build)($over);
        expect($d)->toBeNull()->and($e)->toHaveKey($field);
    })->with([
        'below minimum' => [['customAmount' => '1.00'], 'amount'],
        'above maximum' => [['customAmount' => '20000'], 'amount'],
        'negative' => [['customAmount' => '-50'], 'amount'],
        'exponent' => [['customAmount' => '5e3'], 'amount'],
        'bad email' => [['email' => 'not-an-email'], 'email'],
        'unknown gateway' => [['gateway' => 'bitcoin'], 'gateway'],
        'missing campaign' => [['campaign' => '999999999'], 'campaign'],
        'fund not offered' => [['fund' => 'nope'], 'fund'],
    ]);

    it('Pro: adds the fee gross-up on top when the donor covers fees', function () {
        [$d] = ($this->build)(['amount' => '50.00', 'coverFees' => '1']);
        $fee = Money::grossUpFee(5000, 290, 30);
        expect($d->amount)->toBe(5000)->and($d->feeAmount)->toBe($fee)->and($d->totalAmount)->toBe(5000 + $fee);
    });

    it('Pro: records a chosen fund, else the form’s default', function () {
        $funds = $this->plugin()->funds;
        [$chosen] = ($this->build)(['fund' => 'chkScholarships']);
        [$default] = ($this->build)();
        expect($chosen->fundUid)->toBe($funds->getFundByHandle('chkScholarships')->uid)
            ->and($default->fundUid)->toBe($funds->getFundByHandle('chkGeneral')->uid);
    });

    it('Pro: records a tribute and a monthly frequency', function () {
        [$t] = ($this->build)(['tribute' => ['type' => 'memory', 'name' => 'Grandma', 'recipientEmail' => 'chk-family@example.test']]);
        [$m] = ($this->build)(['frequency' => 'monthly']);
        expect($t->tributeType)->toBe('memory')->and($t->tributeName)->toBe('Grandma')->and($m->frequency)->toBe('monthly');
    });

    it('Pro: converts a EUR gift to the base currency at the configured rate', function () {
        $level = $this->form->getLevels('EUR', $this->plugin()->getSettings())[0]['amount'];
        [$d] = ($this->build)(['currency' => 'EUR', 'amount' => Money::toDecimal($level, 'EUR')]);
        expect($d->currency)->toBe('EUR')->and($d->baseAmount)->toBe(Money::convert($level, 'EUR', 'USD', '1.10'));
    });

    it('Pro: applies Gift Aid to GBP gifts with an address, and refuses it without one', function () {
        $level = Money::toDecimal($this->form->getLevels('GBP', $this->plugin()->getSettings())[0]['amount'], 'GBP');
        [$ok] = ($this->build)(['currency' => 'GBP', 'amount' => $level, 'giftAid' => '1', 'address' => ['line1' => '1 High St', 'postalCode' => 'AB1 2CD']]);
        [$no, $e] = ($this->build)(['currency' => 'GBP', 'amount' => $level, 'giftAid' => '1']);
        expect($ok?->giftAid)->toBeTrue()->and($no)->toBeNull()->and($e)->toHaveKey('address');
    });

    it('Lite: ignores Pro options a request posts', function () {
        $this->plugin()->edition = Plugin::EDITION_LITE;

        [$monthly] = ($this->build)(['frequency' => 'monthly']);
        [$fees] = ($this->build)(['coverFees' => '1']);
        [$extras] = ($this->build)(['fund' => 'chkScholarships', 'tribute' => ['type' => 'memory', 'name' => 'X']]);
        [, $currencyErrors] = ($this->build)(['currency' => 'EUR']);

        expect($monthly->frequency)->toBe('once')
            ->and($fees->feeAmount)->toBe(0)
            ->and($extras->fundUid)->toBeNull()
            ->and($extras->tributeType)->toBeNull()
            ->and($currencyErrors)->toHaveKey('currency');
    });

    it('refuses a 5.x Commerce-mode form until Commerce 6 is out', function () {
        $this->plugin()->forms->register(new DonationForm(['name' => 'chk Cart', 'handle' => 'chkCart', 'currency' => 'USD', 'levels' => [['amount' => 2500]], 'paymentMode' => 'commerce']));
        [$d, $e] = $this->plugin()->donations->build($this->input(null, ['form' => 'chkCart']));
        expect($d)->toBeNull()->and($e)->toHaveKey('form');
    });
});
