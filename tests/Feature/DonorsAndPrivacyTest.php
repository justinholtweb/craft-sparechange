<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\Settings;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->fakeStripeCheckout();
    $this->admin = User::find()->admin()->status(null)->one();
});

describe('offline and manual gifts', function () {
    it('records an offline pledge pending, calls no gateway and redirects to its receipt page', function () {
        $result = $this->plugin()->donations->start($this->input($this->campaign, ['gateway' => 'offline']), null, 'ip');
        $d = $this->fresh($result['donation']);

        expect($d->paymentStatus)->toBe('pending')
            ->and($this->fake->requests)->toBe([])
            ->and((string) $result['start']->redirectUrl)->toContain($d->reference);
    });

    it('can’t be paid by a gateway-shaped event; staff marking it received pays it and records who', function () {
        $d = $this->start($this->input($this->campaign, ['gateway' => 'offline']));
        $this->plugin()->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, 'stripe', false, ['donationReference' => $d->reference, 'amount' => $d->totalAmount, 'currency' => 'USD']));
        expect($this->fresh($d)->paymentStatus)->toBe('pending');

        $outcome = $this->plugin()->ledger->markReceived($d, $this->admin, 'Cheque #1001');
        $row = array_values(array_filter($this->plugin()->ledger->getTimeline((int) $d->id), fn ($r) => $r['toStatus'] === 'paid'))[0];

        expect($outcome)->toBe('applied')
            ->and($row['source'])->toBe('staff')
            ->and((int) $row['userId'])->toBe((int) $this->admin->id)
            ->and($row['note'])->toBe('Cheque #1001')
            ->and($this->plugin()->ledger->markReceived($this->fresh($d), $this->admin))->not->toBe('applied');
    });

    it('refuses to mark a Stripe donation received by hand', function () {
        expect($this->plugin()->ledger->markReceived($this->start($this->input($this->campaign)), $this->admin))->toBe('ignored');
    });

    it('enters, receives and numbers a manual gift in one step; refuses zero', function () {
        $d = $this->plugin()->donations->createManual(['amount' => '120.00', 'firstName' => 'Chk', 'lastName' => 'Gala', 'email' => 'chk-gala@example.test', 'campaignId' => (string) $this->campaign->id, 'note' => 'Cash at the gala'], $this->admin);

        expect($d->paymentStatus)->toBe('paid')
            ->and($d->totalAmount)->toBe(12000)
            ->and($d->receiptNumber)->not->toBeNull()
            ->and($d->gateway)->toBe('offline')
            ->and(fn () => $this->plugin()->donations->createManual(['amount' => '0'], $this->admin))->toThrow(InvalidArgumentException::class);
    });

    it('abandons stale unpaid card donations but not offline pledges', function () {
        $card = $this->start($this->input($this->campaign));
        $pledge = $this->start($this->input($this->campaign, ['gateway' => 'offline']));
        DB::table(Tables::DONATIONS)->whereIn('id', [$card->id, $pledge->id])->update(['dateCreated' => Sql::date(new DateTime('-5 days'))]);
        $this->plugin()->ledger->abandonStale(48);

        expect($this->fresh($card)->paymentStatus)->toBe('abandoned')
            ->and($this->fresh($pledge)->paymentStatus)->toBe('pending');
    });
});

describe('donors', function () {
    it('are created on payment, never on intent', function () {
        $d = $this->start($this->input($this->campaign, ['email' => 'chk-intent@example.test']));
        expect(Donor::find()->email('chk-intent@example.test')->exists())->toBeFalse();

        $this->pay($d);
        expect(Donor::find()->email('chk-intent@example.test')->exists())->toBeTrue();
    });

    it('join the same donor across cases, and a guest gift can’t overwrite the stored name', function () {
        $first = $this->start($this->input($this->campaign, ['email' => 'chk-same@example.test', 'firstName' => 'Chk']));
        $this->pay($first);
        $second = $this->start($this->input($this->campaign, ['email' => 'CHK-SAME@example.test', 'firstName' => 'Mallory', 'lastName' => 'Impostor']));
        $this->pay($second);

        expect($this->fresh($second)->donorId)->toBe($this->fresh($first)->donorId)
            ->and(Donor::find()->id($this->fresh($first)->donorId)->one()->firstName)->toBe('Chk')
            ->and($this->fresh($second)->firstName)->toBe('Mallory');
    });

    it('match an email literally, never as a query', function () {
        expect(Donor::find()->email('*')->one())->toBeNull();
    });

    it('link a signed-in giver only when their account email matches', function () {
        $user = $this->makeUser('chk-account@example.test');
        $mine = $this->start($this->input($this->campaign, ['email' => 'chk-account@example.test']), $user);
        $this->pay($mine);
        $other = $this->start($this->input($this->campaign, ['email' => 'chk-other-person@example.test']), $user);
        $this->pay($other);

        expect(Donor::find()->email('chk-account@example.test')->one()->userId)->toBe($user->id)
            ->and(Donor::find()->email('chk-other-person@example.test')->one()->userId)->toBeNull();
    });

    it('refuse a second donor with the same email', function () {
        Elements::saveElement(new Donor(['email' => 'chk-dupe@example.test']));
        $dupe = new Donor(['email' => 'CHK-dupe@example.test']);

        expect(Elements::saveElement($dupe))->toBeFalse()
            ->and($dupe->errors()->has('email'))->toBeTrue();
    });
});

describe('donor PII follows Craft’s user deletion', function () {
    beforeEach(function () {
        $this->user = $this->makeUser('chk-account@example.test');
        $d = $this->start($this->input($this->campaign, ['email' => 'chk-account@example.test', 'phone' => '555', 'comment' => 'Hi']), $this->user);
        $this->pay($d);
        $this->donation = $this->fresh($d);
        $this->donor = Donor::find()->email('chk-account@example.test')->one();
        $this->token = $this->plugin()->portal->createToken($this->donor);
    });

    it('marks the donor for erasure on soft delete, keeping the data, and a restore clears it', function () {
        Elements::deleteElement($this->user);
        $after = Donor::find()->id($this->donor->id)->one();

        expect($after->erasureRequestedAt)->not->toBeNull()
            ->and($after->anonymizedAt)->toBeNull()
            ->and($after->email)->toBe('chk-account@example.test');

        Elements::restoreElement(User::find()->id($this->user->id)->trashed()->status(null)->one());

        expect(Donor::find()->id($this->donor->id)->one()->erasureRequestedAt)->toBeNull();
    });

    it('anonymizes the donor and their donations on hard delete, keeping the financial record', function () {
        Elements::deleteElement($this->user, true);

        $donor = (array) DB::table(Tables::DONORS)->where('id', $this->donor->id)->first();
        $donation = (array) DB::table(Tables::DONATIONS)->where('id', $this->donation->id)->first();

        foreach (['userId', 'email', 'emailNormalized', 'firstName', 'lastName', 'phone', 'address', 'gatewayRefs'] as $column) {
            expect($donor[$column])->toBeNull($column);
        }

        foreach (['userId', 'email', 'firstName', 'lastName', 'phone', 'address', 'comment', 'ipHash', 'tributeRecipientEmail'] as $column) {
            expect($donation[$column])->toBeNull($column);
        }

        expect($donor['anonymizedAt'])->not->toBeNull()
            ->and((int) $donation['totalAmount'])->toBe($this->donation->totalAmount)
            ->and($donation['receiptNumber'])->toBe($this->donation->receiptNumber)
            ->and($donation['paidAt'])->not->toBeNull()
            ->and(DB::table(Tables::PORTAL_TOKENS)->where('donorId', $this->donor->id)->exists())->toBeFalse()
            ->and($this->plugin()->portal->redeem($this->token))->toBeNull();
    });

    it('anonymizes a donor whose trashed user was purged by GC (FK nulled, no event)', function () {
        $donor = new Donor(['email' => 'chk-purged@example.test', 'firstName' => 'Chk']);
        Elements::saveElement($donor);
        DB::table(Tables::DONORS)->where('id', $donor->id)->update(['erasureRequestedAt' => Sql::now(), 'userId' => null]);

        expect($this->plugin()->donors->collectGarbage())->toBe(1)
            ->and(Donor::find()->id($donor->id)->one()->anonymizedAt)->not->toBeNull();
    });

    it('just unlinks with "detach"', function () {
        $this->plugin()->getSettings()->onUserDelete = Settings::ON_USER_DELETE_DETACH;
        Elements::deleteElement($this->user, true);
        $after = Donor::find()->id($this->donor->id)->one();

        expect($after->userId)->toBeNull()
            ->and($after->anonymizedAt)->toBeNull()
            ->and($after->email)->toBe('chk-account@example.test');
    });

    it('is idempotent', function () {
        $donors = $this->plugin()->donors;
        $donors->anonymize($this->donor);
        $donors->anonymize(Donor::find()->id($this->donor->id)->one());

        expect(Donor::find()->id($this->donor->id)->one()->anonymizedAt)->not->toBeNull();
    });
});
