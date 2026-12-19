<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Portal;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\site_url;
use function CraftCms\Cms\t;

/**
 * The donor portal (Pro): giving history, recurring gifts, statements and contact details, for a
 * signed-in user linked to a donor or a donor holding a one-time emailed link. Every page is
 * private to that donor, so none is cached.
 */
class PortalController
{
    use RespondsWithFlash;

    /**
     * The edition and setting gate. Checked per action, not in a constructor: the router keeps a
     * controller instance, so a constructor check would go stale in a long-running worker.
     */
    private function guard(): void
    {
        $plugin = Plugin::getInstance();

        if (! $plugin->allows('portal') || ! $plugin->getSettings()->portalEnabled) {
            abort(404);
        }
    }

    public function index(Request $request): Response
    {
        $this->guard();

        $plugin = Plugin::getInstance();
        $key = $request->query(Portal::LINK_PARAM);

        if (is_string($key) && $key !== '') {
            $plugin->portal->redeem($key);

            // Drop the spent key from the address bar (and from any Referer header).
            return redirect(site_url(trim($plugin->getSettings()->portalPath, '/')));
        }

        $donor = $plugin->portal->getCurrentDonor();
        $variables = ['donor' => $donor, 'settings' => $plugin->getSettings()];

        if ($donor !== null) {
            $variables['donations'] = Donation::find()
                ->donorId($donor->id)
                ->testMode(false)
                ->paymentStatus(['not', 'pending', 'abandoned', 'failed'])
                ->orderBy(Tables::DONATIONS.'.paidAt', 'desc')
                ->all();
            $variables['subscriptions'] = $plugin->subscriptions->getByDonor((int) $donor->id);
            $variables['years'] = $plugin->statements->yearsFor($donor);
        }

        return $this->page('portal', $variables);
    }

    /** Emails a one-time sign-in link. The answer is the same whether or not the address gives. */
    public function requestLink(Request $request): Response
    {
        $this->guard();

        $plugin = Plugin::getInstance();
        $email = trim((string) $request->input('email'));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $plugin->spam->hit('portal:'.$plugin->spam->ipHash((string) $request->ip()), 10)
        ) {
            $plugin->portal->requestLink($email);
        }

        return $this->asSuccess(t('If that address has given to us, a sign-in link is on its way.', category: 'spare-change'));
    }

    public function signOut(): Response
    {
        $this->guard();

        Plugin::getInstance()->portal->signOut();

        return redirect(site_url(trim(Plugin::getInstance()->getSettings()->portalPath, '/')));
    }

    /** A year's statement: for the signed-in donor, or by the signed link in the email. */
    public function statement(Request $request, int $year): Response
    {
        $this->guard();

        $plugin = Plugin::getInstance();
        $donor = $plugin->portal->getCurrentDonor();
        $donorId = $request->query('donor');

        if (is_string($donorId) && ctype_digit($donorId) && $plugin->statements->verifyAccess((int) $donorId, $year, $request->query('access'))) {
            $donor = $plugin->donors->getDonorById((int) $donorId);
        }

        if (! $donor instanceof Donor || $donor->getIsAnonymized() || ! $plugin->allows('statements')) {
            abort(404);
        }

        return $this->page('statement', [
            'donor' => $donor,
            'statement' => $plugin->statements->forDonor($donor, $year),
            'organization' => $plugin->notifications->organization(),
            'settings' => $plugin->getSettings(),
        ]);
    }

    /** Cancels one of the signed-in donor's own recurring gifts. */
    public function cancelSubscription(Request $request): Response
    {
        $this->guard();

        $plugin = Plugin::getInstance();
        $donor = $plugin->portal->getCurrentDonor();
        $subscription = $plugin->subscriptions->getByReference((string) $request->input('subscription', ''));

        if ($donor === null || $subscription === null || $subscription->donorId !== $donor->id) {
            abort(404);
        }

        try {
            $plugin->subscriptions->cancel($subscription);
        } catch (Throwable $e) {
            Log::error("Spare Change portal cancel failed for {$subscription->reference}: {$e->getMessage()}");

            return $this->asFailure(t('We couldn’t cancel that just now. Please try again or contact us.', category: 'spare-change'));
        }

        return $this->asSuccess(t('Your recurring gift has been cancelled.', category: 'spare-change'));
    }

    /** Updates the signed-in donor's own name, phone and address. Email is their identity; it stays. */
    public function saveDetails(Request $request): Response
    {
        $this->guard();

        $donor = Plugin::getInstance()->portal->getCurrentDonor() ?? abort(404);
        $clip = static fn (mixed $value, int $length) => mb_substr(trim((string) $value), 0, $length);

        $donor->firstName = $clip($request->input('firstName', $donor->firstName), 255) ?: $donor->firstName;
        $donor->lastName = $clip($request->input('lastName', $donor->lastName), 255);
        $donor->phone = $clip($request->input('phone', $donor->phone), 64) ?: null;
        $address = $request->input('address');

        if (is_array($address)) {
            $donor->setAddress(array_intersect_key(
                array_map(static fn ($v) => $clip($v, 255), array_filter($address, 'is_scalar')),
                array_flip(['line1', 'line2', 'city', 'region', 'postalCode', 'country']),
            ));
        }

        if (! Elements::saveElement($donor)) {
            return $this->asFailure(t('Couldn’t save your details.', category: 'spare-change'), [
                'errors' => $donor->errors()->getMessages(),
            ]);
        }

        return $this->asSuccess(t('Your details are saved.', category: 'spare-change'));
    }

    /** @param array<string, mixed> $variables */
    private function page(string $template, array $variables): Response
    {
        Plugin::getInstance()->registerFrontendAssets();

        return response(Templates::page($template, $variables))->header('Cache-Control', 'private, no-store');
    }
}
