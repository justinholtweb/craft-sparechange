<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Twig\SpareChangeVariable;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->fakeStripeCheckout();
    $this->year = (int) (new DateTime('now', new DateTimeZone(date_default_timezone_get())))->format('Y');

    $this->kept = $this->start($this->input($this->campaign, ['email' => 'chk-statement@example.test', 'amount' => '50.00']));
    $this->pay($this->kept);
    $this->refunded = $this->start($this->input($this->campaign, ['email' => 'chk-statement@example.test']));
    $this->pay($this->refunded);
    $this->plugin()->ledger->apply(GatewayEvent::make(EventType::Refunded, 'stripe', false, ['donationReference' => $this->refunded->reference, 'amount' => $this->refunded->totalAmount, 'currency' => 'USD']));
    $this->donor = Donor::find()->email('chk-statement@example.test')->one();
});

describe('statements', function () {
    it('list the year’s counting gifts net of refunds, leaving out a fully refunded one', function () {
        $statement = $this->plugin()->statements->forDonor($this->donor, $this->year);
        $ids = array_map(fn (Donation $d) => $d->id, $statement['donations']);

        expect($statement['count'])->toBe(1)
            ->and($statement['totals'][0]['minor'])->toBe(5000)
            ->and($ids)->not->toContain($this->refunded->id);
    });

    it('have links that verify per donor and year', function () {
        $s = $this->plugin()->statements;
        $key = $s->accessKey((int) $this->donor->id, $this->year);

        expect($s->verifyAccess((int) $this->donor->id, $this->year, $key))->toBeTrue()
            ->and($s->verifyAccess((int) $this->donor->id, $this->year - 1, $key))->toBeFalse();
    });

    it('bound the year at midnight in the system time zone, and dry-run sends count donors', function () {
        [$from] = $this->plugin()->statements->range(2026);

        expect((clone $from)->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i'))->toBe('2026-01-01 00:00')
            ->and($this->plugin()->statements->sendAll($this->year, true))->toBe(1);
    });
});

describe('the donor portal', function () {
    it('takes a token once, stored only as a hash, and refuses an expired one', function () {
        $portal = $this->plugin()->portal;
        $token = $portal->createToken($this->donor);

        expect(DB::table(Tables::PORTAL_TOKENS)->where('tokenHash', $token)->exists())->toBeFalse()
            ->and($portal->redeem($token)?->id)->toBe($this->donor->id)
            ->and($portal->redeem($token))->toBeNull();

        $expired = $portal->createToken($this->donor);
        DB::table(Tables::PORTAL_TOKENS)->where('tokenHash', hash('sha256', $expired))->update(['expiresAt' => Sql::date(new DateTime('-1 minute'))]);

        expect($portal->redeem($expired))->toBeNull();
    });
});

describe('fundraiser pages', function () {
    beforeEach(function () {
        $this->supporter = $this->makeUser('chk-fundraiser@example.test');
        $this->result = $this->plugin()->fundraisers->save($this->campaign, $this->supporter, ['title' => 'chk Running for water', 'story' => "I’m running.\n\n<script>alert(1)</script>", 'goal' => '500']);
        $this->page = $this->result['page'];
    });

    it('start under a campaign that allows them, waiting for approval, with an escaped story', function () {
        expect($this->page?->parentId)->toBe($this->campaign->id)
            ->and($this->page->ownerId)->toBe($this->supporter->id)
            ->and($this->page->enabled)->toBeFalse()
            ->and($this->page->getStatus())->toBe(Campaign::STATUS_PENDING_APPROVAL)
            ->and((string) $this->page->getStoryHtml())->toContain('&lt;script&gt;')
            ->and((string) $this->page->getStoryHtml())->not->toContain('<script>');
    });

    it('can’t be edited by another user, or started where the campaign doesn’t allow them', function () {
        $other = $this->makeUser('chk-other@example.test');
        $closed = $this->makeCampaign(['title' => 'chk Closed', 'slug' => 'chk-closed', 'allowFundraisers' => false]);

        expect($this->plugin()->fundraisers->save($this->campaign, $other, ['title' => 'hijacked'], $this->page)['errors'])->toHaveKey('campaign')
            ->and($this->plugin()->fundraisers->save($closed, $this->supporter, ['title' => 'x'])['errors'])->toHaveKey('campaign');
    });

    it('count gifts towards the page and its parent, and appear as a top fundraiser', function () {
        $this->page->enabled = true;
        Elements::saveElement($this->page);
        $before = Campaign::find()->id($this->campaign->id)->one()->raisedAmount;

        $d = $this->start($this->input($this->campaign, ['campaign' => (string) $this->page->id, 'amount' => '50.00']));
        $this->pay($d);

        expect(Campaign::find()->id($this->page->id)->one()->raisedAmount)->toBe(5000)
            ->and(Campaign::find()->id($this->campaign->id)->one()->raisedAmount)->toBe($before + 5000)
            ->and(array_map(fn ($c) => $c->id, Campaign::find()->id($this->campaign->id)->one()->getFundraisers()))->toContain($this->page->id);
    });
});

describe('reports', function () {
    it('summarise the period with refunds as gross minus net', function () {
        $summary = $this->plugin()->reports->summary(new DateTime('-1 day'), new DateTime('+1 day'));

        expect($summary['count'])->toBe(2)
            ->and($summary['net'])->toBe(5000)
            ->and($summary['refunds'])->toBe($summary['gross'] - $summary['net']);
    });

    it('break down by an allowlisted column and refuse anything else', function () {
        $rows = $this->plugin()->reports->breakdown('campaignId', new DateTime('-1 day'), new DateTime('+1 day'));

        expect(array_map(fn ($r) => (string) $r['key'], $rows))->toContain((string) $this->campaign->id)
            ->and(fn () => $this->plugin()->reports->breakdown('email); DROP TABLE x; --', new DateTime, new DateTime))->toThrow(InvalidArgumentException::class);
    });

    it('give monthly totals and Gift Aid rows, and recomputing matches the running totals', function () {
        $from = new DateTime('-1 day');
        $to = new DateTime('+1 day');

        expect(array_sum($this->plugin()->reports->monthly($from, $to)))->toBe(5000)
            ->and($this->plugin()->reports->giftAidRows($from, $to))->toBe([]);

        $before = Campaign::find()->id($this->campaign->id)->one()->raisedAmount;
        $this->plugin()->campaigns->recomputeTotals((int) $this->campaign->id);

        expect(Campaign::find()->id($this->campaign->id)->one()->raisedAmount)->toBe($before);
    });
});

describe('the Twig API', function () {
    beforeEach(fn () => $this->twig = new SpareChangeVariable);

    it('renders progress and formats money', function () {
        expect((string) $this->twig->progress(Campaign::find()->id($this->campaign->id)->one()))->toContain('sc-progress')
            ->and($this->twig->money(123456, 'USD'))->toContain('1,234.56')
            ->and($this->twig->decimal(1999, 'USD'))->toBe('19.99');
    });

    it('hides anonymous givers on the donor wall', function () {
        $d = $this->start($this->input($this->campaign, ['anonymous' => '1', 'firstName' => 'Secret']));
        $this->pay($d);
        $gift = collect($this->twig->donorWall(Campaign::find()->id($this->campaign->id)->one(), 50))->firstWhere('id', $d->id);

        expect($gift?->getPublicName())->toBe('Anonymous');
    });

    it('needs the signed key to return a donation', function () {
        expect($this->twig->donation($this->kept->reference, 'nope'))->toBeNull()
            ->and($this->twig->donation($this->kept->reference, $this->plugin()->receipts->accessKey($this->kept->reference))?->id)->toBe($this->kept->id);
    });

    it('queries campaigns and donations with criteria', function () {
        expect($this->twig->campaigns()->ids())->toContain($this->campaign->id)
            ->and($this->twig->donations(['email' => 'chk-statement@example.test'])->count())->toBe(2);
    });
});
