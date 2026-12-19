<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Middleware\PreventRequestForgery;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\site_url;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->admin = User::find()->admin()->status(null)->one();
    $this->userWith = function (array $permissions): User {
        $user = new User(['username' => 'chk-staff', 'email' => 'chk-staff@example.test', 'active' => true]);
        Elements::saveElement($user);
        expect(Edition::get())->toBe(Edition::Team);
        UserPermissions::saveGroupPermissions(UserGroups::getTeamGroup()->id, ['accessCp', ...$permissions]);

        return User::find()->id($user->id)->status(null)->one();
    };
});

describe('the public donation flow', function () {
    it('renders the campaign page with the form, then takes an offline gift to its signed thank-you page', function () {
        $page = $this->get($this->campaign->getUrl());
        $page->assertOk()->assertSee('chk Clean Water')->assertSee('name="sc-ts"', false);

        $response = $this->post(site_url('actions/spare-change/donate/start'), $this->input($this->campaign, ['gateway' => 'offline', 'amount' => '50']));
        $donation = Donation::find()->email('chk-donor1@example.test')->one();

        expect($donation?->paymentStatus)->toBe('pending')->and($donation->totalAmount)->toBe(5000);
        $response->assertRedirectContains('donation/'.$donation->reference);

        $key = $this->plugin()->receipts->accessKey($donation->reference);
        $this->get(site_url('donation/'.$donation->reference, ['access' => $key]))
            ->assertOk()
            ->assertHeader('Cache-Control')
            ->assertSee($donation->reference);
        $this->get(site_url('donation/'.$donation->reference, ['access' => 'nope']))->assertNotFound();

        $this->get(site_url('actions/spare-change/front/status', ['reference' => $donation->reference, 'access' => $key]))
            ->assertOk()
            ->assertJson(['status' => 'pending', 'paid' => false]);
        $this->get(site_url('actions/spare-change/front/status', ['reference' => $donation->reference, 'access' => 'x']))->assertNotFound();
    });

    it('answers JSON for a script, and a refused gift with errors', function () {
        $ok = $this->postJson(site_url('actions/spare-change/donate/start'), $this->input($this->campaign, ['gateway' => 'offline']));
        $ok->assertOk()->assertJson(['success' => true]);

        $bad = $this->postJson(site_url('actions/spare-change/donate/start'), $this->input($this->campaign, ['gateway' => 'offline', 'email' => 'nope']));
        $bad->assertStatus(400)->assertJsonPath('success', false)->assertJsonStructure(['errors' => ['email']]);
    });

    it('redirects back with the errors and values after a refused form post', function () {
        $this->from($this->campaign->getUrl())
            ->post(site_url('actions/spare-change/donate/start'), $this->input($this->campaign, ['gateway' => 'offline', 'email' => 'nope']))
            ->assertRedirect($this->campaign->getUrl())
            ->assertSessionHas('spareChangeErrors')
            ->assertSessionHas('spareChangeValues');

        // …and the form shows them.
        $this->get($this->campaign->getUrl())->assertOk()->assertSee('value="nope"', false);
    });

    it('requires CSRF on the form but not on the webhook endpoint', function () {
        // Laravel skips CSRF under unit tests; check the real middleware.
        app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->post(site_url('actions/spare-change/donate/start'), $this->input($this->campaign, ['gateway' => 'offline']))->assertStatus(419);

        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent('payment_intent.succeeded', ['id' => 'pi_x', 'metadata' => []], true, 'evt_chk_http'), 'whsec_live_chk');
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $headers['stripe-signature']];
        $this->call('POST', site_url('actions/spare-change/webhooks/receive', ['gateway' => 'stripe']), [], [], [], $server, $body)->assertOk();

        $server['HTTP_STRIPE_SIGNATURE'] = 't=1,v1=00';
        $this->call('POST', site_url('actions/spare-change/webhooks/receive', ['gateway' => 'stripe']), [], [], [], $server, $body)->assertStatus(400);
    });

    it('serves the portal on Pro and 404s it on Lite, and 404s fundraising where a campaign doesn’t allow it', function () {
        $this->get(site_url('donor-portal'))->assertOk();
        $this->get(site_url('fundraise/start/'.$this->campaign->slug))->assertOk();

        $closed = $this->makeCampaign(['title' => 'chk Closed', 'slug' => 'chk-closed', 'allowFundraisers' => false]);
        $this->get(site_url('fundraise/start/'.$closed->slug))->assertNotFound();

        $this->switchEdition(Plugin::EDITION_LITE);
        $this->get(site_url('donor-portal'))->assertNotFound();
    });
});

describe('the control panel', function () {
    it('opens every screen for an admin', function (string $path) {
        $this->actingAs($this->admin)->get(cp_url($path))->assertOk();
    })->with([
        'spare-change', 'spare-change/donations', 'spare-change/donations/new', 'spare-change/donors',
        'spare-change/campaigns', 'spare-change/subscriptions', 'spare-change/reports', 'spare-change/settings',
        'spare-change/settings/forms', 'spare-change/settings/forms/new', 'spare-change/settings/funds',
        'spare-change/settings/funds/new', 'spare-change/settings/campaign-fields', 'spare-change/settings/webhooks',
        'settings/plugins/spare-change',
    ]);

    it('opens a donation, a donor and a campaign in its editor', function () {
        $this->fakeStripeCheckout();
        $d = $this->start($this->input($this->campaign));
        $this->pay($d);
        $d = $this->fresh($d);

        $this->actingAs($this->admin)->get(cp_url('spare-change/donations/'.$d->id))->assertOk()->assertSee($d->reference);
        $this->actingAs($this->admin)->get(cp_url('spare-change/donors/'.$d->donorId))->assertOk();
        $this->actingAs($this->admin)->get(cp_url('spare-change/campaigns/'.$this->campaign->id))->assertRedirect(cp_url('edit/'.$this->campaign->id));
        $this->actingAs($this->admin)->get($this->campaign->getCpEditUrl())->assertOk();
    });

    it('records staff actions as JSON for cp.js', function () {
        $d = $this->start($this->input($this->campaign, ['gateway' => 'offline']));

        $this->actingAs($this->admin)->postJson(cp_url('spare-change/donations/'.$d->id.'/mark-received'), ['note' => 'Cheque'])->assertOk();
        expect($this->fresh($d)->paymentStatus)->toBe('paid');

        $this->actingAs($this->admin)->postJson(cp_url('spare-change/donations/'.$d->id.'/mark-received'))->assertStatus(400);
    });

    it('forbids users without the permission each screen and action needs', function () {
        $d = $this->start($this->input($this->campaign, ['gateway' => 'offline']));
        $viewer = ($this->userWith)(['accessPlugin-spare-change', Plugin::PERMISSION_VIEW_DONATIONS]);

        $this->actingAs($viewer)->get(cp_url('spare-change/donations'))->assertOk();
        $this->actingAs($viewer)->get(cp_url('spare-change/donors'))->assertForbidden();
        $this->actingAs($viewer)->get(cp_url('spare-change/settings'))->assertForbidden();
        $this->actingAs($viewer)->postJson(cp_url('spare-change/donations/'.$d->id.'/mark-received'))->assertForbidden();
        $this->actingAs($viewer)->postJson(cp_url('spare-change/donations/'.$d->id.'/refund'))->assertForbidden();

        expect($this->fresh($d)->paymentStatus)->toBe('pending');
    });

    it('forbids a user without access to the plugin', function () {
        $nobody = ($this->userWith)([]);
        $this->actingAs($nobody)->get(cp_url('spare-change'))->assertForbidden();
    });

    it('404s the Pro screens on Lite', function () {
        $this->switchEdition(Plugin::EDITION_LITE);

        $this->actingAs($this->admin)->get(cp_url('spare-change/reports'))->assertNotFound();
        $this->actingAs($this->admin)->get(cp_url('spare-change/settings/funds'))->assertNotFound();
    });

    it('saves a donation form and a fund through their Ui screens', function () {
        $this->actingAs($this->admin)->post(cp_url('spare-change/settings/forms'), [
            'name' => 'chk Http', 'handle' => 'chkHttp', 'currency' => 'USD',
            'levels' => [['amount' => '10', 'label' => ''], ['amount' => '', 'label' => '']],
            'allowCustomAmount' => '1', 'minAmount' => '5', 'frequencies' => ['once'], 'defaultFrequency' => 'once',
        ])->assertRedirect();

        $form = $this->plugin()->forms->getFormByHandle('chkHttp');
        expect($form?->levels)->toBe([['amount' => 1000, 'label' => '']])->and($form->minAmount)->toBe(500);

        $this->actingAs($this->admin)->post(cp_url('spare-change/settings/funds'), ['name' => 'chk Fund', 'handle' => 'chkFund', 'enabled' => '1'])->assertRedirect();
        expect($this->plugin()->funds->getFundByHandle('chkFund'))->not->toBeNull();
    });

    it('saves the plugin settings screen, rows and all, and refuses a bad URI format', function () {
        $this->actingAs($this->admin)->post(cp_url('settings/plugins/spare-change'), ['settings' => [
            'baseCurrency' => 'USD', 'organizationName' => 'chk Charity', 'campaignUriFormat' => 'give/{slug}',
            'exchangeRates' => [['currency' => 'eur', 'rate' => '1.2']],
        ]])->assertRedirect();

        $saved = $this->plugin()->getSettings();
        expect($saved->organizationName)->toBe('chk Charity')
            ->and($saved->exchangeRates)->toBe(['EUR' => '1.2']);

        $this->actingAs($this->admin)->get(cp_url('settings/plugins/spare-change'))->assertOk();

        $this->actingAs($this->admin)->post(cp_url('settings/plugins/spare-change'), ['settings' => ['campaignUriFormat' => 'give/campaign']])
            ->assertSessionHasErrors();
    });
});
