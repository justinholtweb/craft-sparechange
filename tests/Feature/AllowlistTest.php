<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;

/*
 | Craft 6's element editor passes every posted attribute to setAttributesFromRequest(). Craft 5's
 | `safe` rules kept these out; the elements' allowlists must now.
 */

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->fakeStripeCheckout();
});

it('lets a campaign post set its editable fields but never totals, parent or owner', function () {
    $c = Campaign::find()->id($this->campaign->id)->one();
    $c->setAttributesFromRequest([
        'title' => 'chk Renamed', 'goalAmountDecimal' => '2000.50', 'goalCount' => '7',
        'raisedAmount' => 999999, 'donationCount' => 5, 'donorCount' => 5, 'parentId' => 1, 'ownerId' => 1,
    ]);

    expect($c->title)->toBe('chk Renamed')
        ->and($c->goalAmount)->toBe(200050)
        ->and($c->goalCount)->toBe(7)
        ->and($c->raisedAmount)->toBe(0)
        ->and($c->donationCount)->toBe(0)
        ->and($c->parentId)->toBeNull()
        ->and($c->ownerId)->toBeNull();
});

it('lets a donation post set contact details but never payment state, amounts or references', function () {
    $d = $this->start($this->input($this->campaign));
    $d->setAttributesFromRequest([
        'firstName' => 'Edited', 'paymentStatus' => 'paid', 'totalAmount' => 1, 'amount' => 1,
        'receiptNumber' => 'X-1', 'transactionRef' => 'pi_forged', 'gateway' => 'offline', 'testMode' => true, 'donorId' => 1,
    ]);
    Elements::saveElement($d);
    $after = $this->fresh($d);

    expect($after->firstName)->toBe('Edited')
        ->and($after->paymentStatus)->toBe('pending')
        ->and($after->totalAmount)->toBe(2500)
        ->and($after->receiptNumber)->toBeNull()
        ->and($after->transactionRef)->toBeNull()
        ->and($after->gateway)->toBe('stripe')
        ->and($after->testMode)->toBeFalse();
});

it('saves ledger columns on insert only, so a stale element save can’t revert a payment', function () {
    $d = $this->start($this->input($this->campaign));
    $stale = $this->fresh($d);
    $this->pay($d);

    $stale->comment = 'saved from an old copy';
    Elements::saveElement($stale);
    $after = $this->fresh($d);

    expect($after->paymentStatus)->toBe('paid')
        ->and($after->receiptNumber)->not->toBeNull()
        ->and($after->comment)->toBe('saved from an old copy');
});

it('lets a donor post set contact details only, and nothing at all once anonymized', function () {
    $donor = new Donor(['email' => 'chk-allow@example.test']);
    Elements::saveElement($donor);

    $donor->setAttributesFromRequest(['firstName' => 'Ok', 'userId' => 1, 'lifetimeAmount' => 9999, 'anonymizedAt' => null]);
    expect($donor->firstName)->toBe('Ok')->and($donor->userId)->toBeNull()->and($donor->lifetimeAmount)->toBe(0);

    $this->plugin()->donors->anonymize($donor);
    $gone = Donor::find()->id($donor->id)->one();
    $gone->setAttributesFromRequest(['email' => 'chk-back@example.test', 'firstName' => 'Back']);

    expect($gone->email)->toBeNull()->and($gone->firstName)->toBeNull();
});

it('a donation can only be deleted by staff when it’s a test donation', function () {
    $admin = User::find()->admin()->status(null)->one();
    $live = $this->start($this->input($this->campaign));

    expect($live->canDelete($admin))->toBeFalse()
        ->and($live->canDuplicate($admin))->toBeFalse();

    $live->testMode = true;
    expect($live->canDelete($admin))->toBeTrue();
});

it('loads donation queries without recursion through the policy (canView/canSave)', function () {
    $admin = User::find()->admin()->status(null)->one();
    $c = Campaign::find()->id($this->campaign->id)->one();

    expect($c->canView($admin))->toBeTrue()
        ->and($c->canSave($admin))->toBeTrue()
        ->and(Donation::find()->count())->toBe(0);
});
