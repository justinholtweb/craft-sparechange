<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\RespondsWithFlash;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/** Recurring gifts (Pro), mirrored from the gateways. */
class SubscriptionsController
{
    use BuildsScreens;
    use RespondsWithFlash;

    public function index(Request $request): CpScreenResponse
    {
        $plugin = Plugin::getInstance();
        $status = $request->query('status');
        $where = is_string($status) && $status !== '' ? ['status' => $status] : [];
        $page = max(1, (int) $request->query('page', '1'));

        return $this->screen(t('Recurring gifts', category: 'spare-change'), 'subscriptions')
            ->contentTemplate('spare-change/subscriptions/_index', [
                'subscriptions' => $plugin->subscriptions->find($where, 50, ($page - 1) * 50),
                'total' => $plugin->subscriptions->count($where),
                'page' => $page,
                'status' => $where['status'] ?? null,
                'mrr' => $plugin->subscriptions->getMonthlyRecurring(),
                'currency' => $plugin->getSettings()->getBaseCurrency(),
            ]);
    }

    public function show(int $subscriptionId): CpScreenResponse
    {
        $subscription = Plugin::getInstance()->subscriptions->getById($subscriptionId) ?? abort(404);
        $variables = [
            'subscription' => $subscription,
            'canCancel' => $this->can(Plugin::PERMISSION_MANAGE_SUBSCRIPTIONS) && $subscription->getIsLive(),
        ];

        return $this->screen($subscription->getSummary(), 'subscriptions', [t('Recurring gifts', category: 'spare-change') => 'spare-change/subscriptions'])
            ->additionalButtonsTemplate('spare-change/subscriptions/_buttons', $variables)
            ->contentTemplate('spare-change/subscriptions/_view', $variables);
    }

    public function cancel(int $subscriptionId): Response
    {
        $plugin = Plugin::getInstance();
        $subscription = $plugin->subscriptions->getById($subscriptionId) ?? abort(404);

        try {
            $plugin->subscriptions->cancel($subscription);
        } catch (Throwable $e) {
            return $this->asFailure(t('The gateway refused: {message}', ['message' => $e->getMessage()], category: 'spare-change'));
        }

        return $this->asSuccess(t('Recurring gift cancelled.', category: 'spare-change'));
    }
}
